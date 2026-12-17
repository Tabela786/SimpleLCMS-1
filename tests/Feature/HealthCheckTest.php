<?php

namespace Tests\Feature;

use App\Jobs\SendHealthCheckEmail;
use App\Mail\HealthCheckMail;
use App\Models\BankReconciliation;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\Firm;
use App\Models\HealthAlert;
use App\Models\HealthReport;
use App\Models\Invoice;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\Note;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Services\Compliance\HealthCheckCatalogue;
use App\Services\Compliance\HealthCheckScanner;
use App\Services\Compliance\HealthCheckSettings;
use App\Services\Compliance\ReconciliationSignOff;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_overdrawn_client_ledger_is_serious_and_hidden_without_finance_access(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $clerk = $this->lawyer($firm);
        $this->grantFinances($clerk);
        $matter = $this->matter($firm, $lawyer);
        $this->assignToMatter($clerk, $matter);
        $this->reconcile($firm, $admin);
        $this->posting($firm, $admin, $matter, 'debit', '80.00');

        app(HealthCheckScanner::class)->scan($firm);

        $alert = HealthAlert::where('check_key', 'client_ledger_debit')->first();
        $this->assertNotNull($alert);
        $this->assertSame('serious', $alert->severity);
        $this->assertStringContainsString('in debit', $alert->reason);
        $this->assertStringContainsString('shortfall', $alert->suggested_fix);
        $this->assertStringNotContainsString('80.00', $alert->reason);
        $this->assertDatabaseHas('activity_log', ['description' => 'health_alert_opened', 'subject_id' => $alert->id]);

        $this->actingAsUser($lawyer)->get('/compliance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Compliance/Index')
                ->where('alerts', fn ($rows) => collect($rows)->pluck('check_key')->doesntContain('client_ledger_debit')));

        $this->actingAsUser($clerk)->get('/compliance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) {
                $row = collect($rows)->firstWhere('check_key', 'client_ledger_debit');

                return $row && $row['amount_label'] === 'Overdrawn by £80.00' && str_contains($row['reason'], 'in debit');
            }));
    }

    public function test_reconciliation_older_than_five_weeks_names_the_date(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->matter($firm, $admin);
        $when = now()->subDays(36)->startOfDay();
        $this->reconcile($firm, $admin, $when);

        app(HealthCheckScanner::class)->scan($firm);

        $alert = HealthAlert::where('check_key', 'reconciliation_overdue')->first();
        $this->assertNotNull($alert);
        $this->assertSame('serious', $alert->severity);
        $this->assertStringContainsString($when->format('d.m.Y'), $alert->reason);
        $this->assertStringContainsString('more than five weeks ago', $alert->reason);
        $this->assertStringContainsString('sign it off', $alert->suggested_fix);
    }

    public function test_reconciliation_inside_five_weeks_does_not_alert_and_a_firm_with_no_matters_is_quiet(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->matter($firm, $admin);
        $this->reconcile($firm, $admin, now()->subDays(35)->startOfDay());

        app(HealthCheckScanner::class)->scan($firm);
        $this->assertSame(0, HealthAlert::where('check_key', 'reconciliation_overdue')->count());

        [$empty] = $this->createFirmAndAdmin();
        app(HealthCheckScanner::class)->scan($empty);
        $this->assertSame(0, HealthAlert::where('firm_id', $empty->id)->count());
    }

    public function test_sign_off_column_is_what_the_check_will_use_when_it_exists(): void
    {
        $signOff = new ReconciliationSignOff;
        $today = Carbon::parse('2026-12-16');
        $old = Carbon::parse('2026-11-02');

        $this->assertTrue($signOff->isOverdue(null, $today));
        $this->assertTrue($signOff->isOverdue($old, $today));
        $this->assertFalse($signOff->isOverdue($today->copy()->subDays(35), $today));
        $this->assertTrue($signOff->isOverdue($today->copy()->subDays(36), $today));

        $this->mock(ReconciliationSignOff::class, function ($mock) use ($old) {
            $mock->shouldReceive('dates')->andReturn([
                'uses_sign_off' => true,
                'signed_off_at' => null,
                'recorded_at' => $old,
            ]);
            $mock->shouldReceive('isOverdue')->andReturn(true);
        });

        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->matter($firm, $admin);
        app(HealthCheckScanner::class)->scan($firm);

        $reason = (string) HealthAlert::where('check_key', 'reconciliation_overdue')->value('reason');
        $this->assertSame(
            'No client account reconciliation has been signed off. The last one was recorded on 02.11.2026, which is not a sign-off, and the SRA requires a sign-off at least every five weeks.',
            $reason,
        );
        $this->assertStringContainsString('02.11.2026', $reason);
        $this->assertStringContainsString('not a sign-off', $reason);
    }

    public function test_quiet_and_closed_matters_holding_client_money_are_serious(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $quiet = $this->matter($firm, $admin);
        $active = $this->matter($firm, $admin);
        $closed = $this->matter($firm, $admin);
        $closed->update(['status' => 'closed', 'closed_at' => now()]);

        $this->posting($firm, $admin, $quiet, 'credit', '40.00', now()->subDays(120)->toDateString());
        $this->posting($firm, $admin, $active, 'credit', '40.00');
        $this->posting($firm, $admin, $closed, 'credit', '15.00');
        $this->backdate($quiet, 120);

        Note::create([
            'firm_id' => $firm->id,
            'matter_id' => $active->id,
            'user_id' => $admin->id,
            'body' => 'Spoke to the client.',
            'type' => 'note',
            'logged_at' => now(),
        ]);

        app(HealthCheckScanner::class)->scan($firm);

        $flags = HealthAlert::where('check_key', 'dormant_client_money')->pluck('matter_id')->all();
        $this->assertContains($quiet->id, $flags);
        $this->assertContains($closed->id, $flags);
        $this->assertNotContains($active->id, $flags);

        $closedAlert = HealthAlert::where('matter_id', $closed->id)->where('check_key', 'dormant_client_money')->first();
        $this->assertSame('serious', $closedAlert->severity);
        $this->assertStringContainsString('closed', $closedAlert->reason);
        $this->assertStringNotContainsString('15.00', $closedAlert->reason);
    }

    public function test_key_dates_near_or_missed_alert_and_distant_ones_do_not(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        $soon = now()->addDays(5);
        $far = now()->addDays(40);
        $missed = now()->subDay();

        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Limitation date',
            'due_date' => $soon,
            'status' => 'todo',
        ]);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Limitation date far away',
            'due_date' => $far,
            'status' => 'todo',
        ]);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Deadline — witness statement',
            'due_date' => $missed,
            'status' => 'todo',
        ]);
        CalendarEvent::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Hearing',
            'type' => 'court_date',
            'is_court_date' => true,
            'start_at' => now()->addDays(3),
            'end_at' => now()->addDays(3)->addHour(),
        ]);
        CalendarEvent::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Old hearing',
            'type' => 'court_date',
            'is_court_date' => true,
            'start_at' => now()->subDays(40),
            'end_at' => now()->subDays(40)->addHour(),
        ]);

        app(HealthCheckScanner::class)->scan($firm);

        $reasons = HealthAlert::where('check_key', 'key_date')->pluck('reason');
        $this->assertCount(3, $reasons);
        $this->assertTrue($reasons->contains(fn ($reason) => str_contains($reason, $soon->format('d.m.Y')) && str_contains($reason, 'Suggested') === false));
        $this->assertTrue($reasons->contains(fn ($reason) => str_contains($reason, 'has been missed') && str_contains($reason, $missed->format('d.m.Y'))));
        $this->assertTrue($reasons->contains(fn ($reason) => str_contains($reason, 'Hearing')));
        $this->assertFalse($reasons->contains(fn ($reason) => str_contains($reason, $far->format('d.m.Y'))));
        $this->assertSame('serious', HealthAlert::where('check_key', 'key_date')->value('severity'));
        $this->assertStringContainsString('diary', HealthAlert::where('check_key', 'key_date')->value('suggested_fix'));
    }

    public function test_client_transfer_without_a_given_bill_is_serious_and_a_matching_bill_is_not(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $blocked = $this->matter($firm, $admin);
        $allowed = $this->matter($firm, $admin);
        $over = $this->matter($firm, $admin);
        $svc = new LedgerService($firm->id, $admin->id);

        $this->receive($svc, $blocked, '200.00');
        $svc->recordTransfer($this->transfer($blocked, '100.00', 'NO-BILL'));

        Invoice::factory()->forFirm($firm)->sent()->create([
            'matter_id' => $allowed->id,
            'invoice_number' => 'INV-OK-1',
            'total' => 150,
        ]);
        $this->receive($svc, $allowed, '200.00');
        $svc->recordTransfer($this->transfer($allowed, '100.00', 'INV-OK-1'));

        Invoice::factory()->forFirm($firm)->sent()->create([
            'matter_id' => $over->id,
            'invoice_number' => 'INV-SMALL-1',
            'total' => 40,
        ]);
        $this->receive($svc, $over, '200.00');
        // The ledger now refuses a transfer larger than the bill. The health
        // check still has to notice one that was recorded before that guard,
        // so this row is written directly.
        $overTransfer = FinancialTransaction::create([
            'firm_id' => $firm->id,
            'matter_id' => $over->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Costs over the bill',
            'reference' => 'INV-SMALL-1',
            'transaction_type' => 'client_to_office_transfer',
            'created_by' => $admin->id,
        ]);
        LedgerPosting::create([
            'firm_id' => $firm->id,
            'transaction_id' => $overTransfer->id,
            'matter_id' => $over->id,
            'account_type' => 'matter_client',
            'entry_type' => 'debit',
            'amount' => '100.00',
            'value_date' => now()->toDateString(),
        ]);

        app(HealthCheckScanner::class)->scan($firm);

        $this->assertTrue(HealthAlert::where('matter_id', $blocked->id)->where('check_key', 'unbilled_client_transfer')->exists());
        $this->assertStringContainsString('given to the client', HealthAlert::where('matter_id', $blocked->id)->value('reason'));
        $this->assertFalse(HealthAlert::where('matter_id', $allowed->id)->where('check_key', 'unbilled_client_transfer')->exists());
        $overAlert = HealthAlert::where('matter_id', $over->id)->where('check_key', 'unbilled_client_transfer')->first();
        $this->assertNotNull($overAlert);
        $this->assertSame('serious', $overAlert->severity);
        $this->assertStringContainsString('more than the bill', $overAlert->reason);
    }

    public function test_optional_checks_can_be_switched_off_and_serious_ones_cannot(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        $this->posting($firm, $admin, $matter, 'debit', '10.00');
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Chase the other side',
            'due_date' => now()->subDays(3),
            'status' => 'todo',
        ]);
        TimeEntry::factory()->create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'date' => now()->subDays(61)->toDateString(),
            'billable' => true,
            'billed' => false,
            'amount' => 125.50,
        ]);

        $firm->update(['settings' => ['health_check' => ['checks' => [
            'client_ledger_debit' => false,
            'overdue_tasks' => false,
            'unbilled_time' => false,
        ]]]]);

        app(HealthCheckScanner::class)->scan($firm);

        $this->assertTrue(HealthAlert::where('check_key', 'client_ledger_debit')->where('status', 'open')->exists());
        $this->assertFalse(HealthAlert::where('check_key', 'overdue_tasks')->where('status', '!=', 'resolved')->exists());
        $this->assertFalse(HealthAlert::where('check_key', 'unbilled_time')->where('status', '!=', 'resolved')->exists());
        $this->assertFalse(HealthAlert::whereIn('check_key', ['missing_aml', 'client_care_unsent'])->exists());
    }

    public function test_old_unbilled_time_alerts_and_shows_the_figure_only_with_finance_access(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $lawyer);
        TimeEntry::factory()->create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $lawyer->id,
            'date' => now()->subDays(61)->toDateString(),
            'billable' => true,
            'billed' => false,
            'amount' => 125.50,
        ]);
        TimeEntry::factory()->create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $lawyer->id,
            'date' => now()->subDays(10)->toDateString(),
            'billable' => true,
            'billed' => false,
            'amount' => 50,
        ]);

        $this->actingAsUser($lawyer)->get('/compliance?period=month')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) {
                $row = collect($rows)->firstWhere('check_key', 'unbilled_time');

                return $row
                    && $row['amount_label'] === null
                    && str_contains($row['reason'], 'older than 60 days')
                    && str_contains($row['suggested_fix'], 'raise a bill')
                    && ! str_contains(json_encode($row), '125.50');
            }));

        $this->actingAsUser($admin)->get('/compliance?period=month')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) {
                $row = collect($rows)->firstWhere('check_key', 'unbilled_time');

                return $row && $row['amount_label'] === '£125.50';
            }));
    }

    public function test_a_fee_earner_sees_only_their_own_matters_and_a_partner_sees_the_firm(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $owner = $this->lawyer($firm);
        $other = $this->lawyer($firm);
        $mine = $this->matter($firm, $owner);
        $theirs = $this->matter($firm, $other);
        foreach ([$mine, $theirs] as $matter) {
            Task::factory()->forFirm($firm, $admin)->create([
                'matter_id' => $matter->id,
                'title' => 'Chase '.$matter->matter_number,
                'due_date' => now()->subDays(2),
                'status' => 'todo',
            ]);
        }

        $this->actingAsUser($owner)->get('/compliance?period=week')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) use ($mine, $theirs) {
                $ids = collect($rows)->pluck('matter.id')->filter();

                return $ids->contains($mine->id) && ! $ids->contains($theirs->id);
            }));

        $this->actingAsUser($admin)->get('/compliance?period=week')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) use ($mine, $theirs) {
                $ids = collect($rows)->pluck('matter.id');

                return $ids->contains($mine->id) && $ids->contains($theirs->id);
            }));
    }

    public function test_periods_separate_today_this_week_and_this_month(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->matter($firm, $admin);
        $this->posting($firm, $admin, $matter, 'debit', '5.00');
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Old chase',
            'due_date' => now()->subDays(10),
            'status' => 'todo',
        ]);

        app(HealthCheckScanner::class)->scan($firm);
        HealthAlert::where('check_key', 'overdue_tasks')->update(['detected_at' => now()->subDays(10)]);
        HealthAlert::where('check_key', 'client_ledger_debit')->update(['detected_at' => now()->subMonths(2)]);

        $this->actingAsUser($admin)->get('/compliance?period=today')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', fn ($rows) => collect($rows)->pluck('check_key')->all() === ['client_ledger_debit']
                || (collect($rows)->pluck('check_key')->contains('client_ledger_debit')
                    && ! collect($rows)->pluck('check_key')->contains('overdue_tasks'))));

        $this->actingAsUser($admin)->get('/compliance?period=week')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', fn ($rows) => collect($rows)->isEmpty()
                || ! collect($rows)->pluck('check_key')->contains('overdue_tasks')));

        $this->actingAsUser($admin)->get('/compliance?period=month')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', fn ($rows) => collect($rows)->pluck('check_key')->contains('overdue_tasks')
                && ! collect($rows)->pluck('check_key')->contains('client_ledger_debit')));
    }

    public function test_marking_reviewed_is_audited_and_another_firm_cannot_see_the_alert(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'File the bundle',
            'due_date' => now()->subDay(),
            'status' => 'todo',
        ]);
        app(HealthCheckScanner::class)->scan($firm);
        $alert = HealthAlert::where('firm_id', $firm->id)->where('check_key', 'overdue_tasks')->first();

        $this->actingAsUser($otherAdmin)->post("/compliance/{$alert->id}/review", ['note' => 'Not our file'])
            ->assertNotFound();

        $this->actingAsUser($admin)->post("/compliance/{$alert->id}/review", ['note' => 'Chased today'])
            ->assertRedirect();

        $alert->refresh();
        $this->assertSame('reviewed', $alert->status);
        $this->assertSame('Chased today', $alert->review_note);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'health_alert_reviewed',
            'subject_id' => $alert->id,
            'causer_id' => $admin->id,
        ]);

        app(HealthCheckScanner::class)->scan($firm);
        $this->assertSame('reviewed', $alert->fresh()->status);

        $this->actingAsUser($otherAdmin)->get('/compliance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', fn ($rows) => collect($rows)->pluck('id')->doesntContain($alert->id)));

        $this->assertNotSame($otherFirm->id, $alert->firm_id);
    }

    public function test_serious_email_goes_to_staff_only_and_not_twice(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $matter = $this->matter($firm, $lawyer);
        $this->posting($firm, $admin, $matter, 'debit', '25.00');
        Task::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'assignee_id' => $lawyer->id,
            'title' => 'Limitation date',
            'due_date' => now()->addDay(),
            'status' => 'todo',
        ]);
        $client = Contact::factory()->forFirm($firm)->create(['email' => 'client.person@example.test']);
        $matter->contacts()->attach($client->id, ['role' => 'client']);

        $this->assertContains(ShouldQueue::class, class_implements(SendHealthCheckEmail::class));

        Artisan::call('app:health-check-scan');

        Mail::assertSent(HealthCheckMail::class, function (HealthCheckMail $mail) use ($admin, $lawyer, $client) {
            $to = collect($mail->to)->pluck('address');
            $this->assertFalse($to->contains($client->email));
            $html = $mail->render();
            $this->assertStringNotContainsString($client->email, $html);
            $this->assertStringContainsString(now()->format('d.m.Y'), $html);

            if ($to->contains($lawyer->email)) {
                $keys = collect($mail->rows)->pluck('check_key');
                $this->assertTrue($keys->contains('key_date'));
                $this->assertFalse($keys->contains('client_ledger_debit'));
                $this->assertTrue(collect($mail->rows)->every(fn ($row) => $row['amount_label'] === null));
            }
            if ($to->contains($admin->email)) {
                $this->assertTrue(collect($mail->rows)->pluck('check_key')->contains('client_ledger_debit'));
            }

            return $to->contains($admin->email) || $to->contains($lawyer->email);
        });

        $sent = Mail::sent(HealthCheckMail::class)->count();
        $this->assertGreaterThan(0, $sent);
        Artisan::call('app:health-check-scan');
        $this->assertCount($sent, Mail::sent(HealthCheckMail::class));
    }

    public function test_weekly_summary_is_monday_mail_to_chosen_staff_only(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $matter = $this->matter($firm, $lawyer);
        $this->posting($firm, $admin, $matter, 'debit', '10.00');
        $client = Contact::factory()->forFirm($firm)->create(['email' => 'weekly.client@example.test']);

        $firm->update(['settings' => ['health_check' => [
            'weekly_recipient_ids' => [$lawyer->id],
        ]]]);

        Artisan::call('app:health-check-weekly');

        Mail::assertSent(HealthCheckMail::class, function (HealthCheckMail $mail) use ($lawyer, $admin, $client) {
            $to = collect($mail->to)->pluck('address');

            return $mail->kind === 'weekly'
                && $to->contains($lawyer->email)
                && ! $to->contains($admin->email)
                && ! $to->contains($client->email)
                && ! str_contains($mail->render(), $client->email);
        });

        Artisan::call('app:health-check-weekly');
        $this->assertCount(1, Mail::sent(HealthCheckMail::class, fn (HealthCheckMail $mail) => $mail->kind === 'weekly'));
    }

    public function test_monthly_report_has_scores_top_fixes_and_a_pdf_for_partners_only(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        foreach (range(1, 4) as $n) {
            Task::factory()->forFirm($firm, $admin)->create([
                'matter_id' => $matter->id,
                'title' => 'Chase number '.$n,
                'due_date' => now()->subDays($n),
                'status' => 'todo',
            ]);
        }
        HealthReport::create([
            'firm_id' => $firm->id,
            'period_start' => now()->subMonth()->startOfMonth()->toDateString(),
            'period_end' => now()->subMonth()->endOfMonth()->toDateString(),
            'scores' => collect(array_keys(HealthCheckCatalogue::AREAS))
                ->mapWithKeys(fn ($area) => [$area => ['score' => 10, 'label' => $area]])
                ->all(),
            'top_fixes' => [],
            'open_count' => 0,
            'serious_count' => 0,
            'generated_at' => now()->subMonth(),
        ]);

        Artisan::call('app:health-check-monthly');

        $report = HealthReport::where('firm_id', $firm->id)->whereDate('period_start', now()->startOfMonth()->toDateString())->first();
        $this->assertNotNull($report);
        $this->assertSame('better', $report->scores['deadlines']['direction']);
        $this->assertCount(3, $report->top_fixes);
        $this->assertStringContainsString('Complete the task', $report->top_fixes[0]['suggested_fix']);
        $this->assertDatabaseHas('activity_log', ['description' => 'health_report_generated', 'subject_id' => $report->id]);

        Mail::assertSent(HealthCheckMail::class, fn (HealthCheckMail $mail) => $mail->kind === 'monthly'
            && collect($mail->to)->pluck('address')->contains($admin->email)
            && count($mail->attachments()) === 1);

        Artisan::call('app:health-check-monthly');
        $this->assertCount(1, Mail::sent(HealthCheckMail::class, fn (HealthCheckMail $mail) => $mail->kind === 'monthly'));

        $this->actingAsUser($lawyer)->get('/compliance/report')->assertForbidden();

        $this->grantFinances($lawyer);
        $firm->update(['settings' => ['health_check' => ['monthly_recipient_ids' => [$lawyer->id]]]]);
        $lawyer->unsetRelation('firm');

        $this->actingAsUser($lawyer->fresh())->get('/compliance/report')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Compliance/Report')
                ->where('live.scores.deadlines.direction', 'better')
                ->has('live.top_fixes', 3));

        $pdf = $this->actingAsUser($admin)->get('/compliance/report/'.$report->id.'/pdf');
        $pdf->assertOk();
        $this->assertStringContainsString('pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_settings_reject_anyone_outside_the_firm_and_keep_serious_checks_on(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        $this->posting($firm, $admin, $matter, 'debit', '9.00');

        $this->actingAsUser($lawyer)->put('/settings/health-check', $this->settingsPayload($lawyer->id))
            ->assertForbidden();

        $this->actingAsUser($admin)->put('/settings/health-check', $this->settingsPayload($otherAdmin->id))
            ->assertSessionHasErrors('weekly_recipient_ids.0');
        $this->assertNull($firm->fresh()->settings['health_check'] ?? null);

        $this->actingAsUser($admin)->put('/settings/health-check', array_merge($this->settingsPayload($lawyer->id), [
            'checks' => [
                'overdue_tasks' => false,
                'unbilled_time' => true,
                'client_ledger_debit' => false,
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $saved = $firm->fresh()->settings['health_check'];
        $this->assertSame([$lawyer->id], $saved['weekly_recipient_ids']);
        $this->assertArrayNotHasKey('client_ledger_debit', $saved['checks']);
        $this->assertFalse($saved['checks']['overdue_tasks']);
        $this->assertDatabaseHas('activity_log', ['description' => 'health_check_settings_updated']);

        app(HealthCheckScanner::class)->scan($firm->fresh());
        $this->assertTrue(HealthAlert::where('firm_id', $firm->id)->where('check_key', 'client_ledger_debit')->exists());
        $this->assertNotSame($otherFirm->id, $firm->id);
    }

    public function test_dashboard_shows_a_count_and_no_money_figures(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->matter($firm, $admin);
        $this->posting($firm, $admin, $matter, 'debit', '80.00');
        app(HealthCheckScanner::class)->scan($firm);

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('healthAttention', 2)
                ->where('stats', fn ($stats) => ! str_contains((string) json_encode($stats), '80.00'))
                ->missing('alerts'));
    }

    public function test_dashboard_attention_matches_todays_health_check(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $partner = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($partner, 'partner');
        $this->reconcile($firm, $admin);
        $matter = $this->matter($firm, $admin);
        TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'date' => now()->subDays(90)->toDateString(),
            'billable' => true,
            'billed' => false,
        ]);

        app(HealthCheckScanner::class)->scan($firm);
        $alert = HealthAlert::where('firm_id', $firm->id)->where('check_key', 'unbilled_time')->first();
        $this->assertNotNull($alert);
        $this->assertSame(HealthAlert::SEVERITY_ATTENTION, $alert->severity);
        $alert->forceFill(['detected_at' => now()->subDays(10)])->save();

        $this->actingAsUser($partner)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('healthAttention', 0));

        $this->actingAsUser($partner)->get('/compliance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('period', 'today')
                ->where('counts.today', 0)
                ->where('counts.month', fn ($count) => $count >= 1)
                ->where('alerts', []));
    }

    public function test_schedule_is_hourly_serious_monday_weekly_and_monthly(): void
    {
        $events = collect(app(Schedule::class)->events());
        $command = fn (string $name) => $events->first(fn ($event) => str_contains((string) $event->command, $name));

        $this->assertNotNull($command('app:health-check-scan'));
        $this->assertSame('20 * * * *', $command('app:health-check-scan')->expression);
        $this->assertSame('30 7 * * 1', $command('app:health-check-weekly')->expression);
        $this->assertSame('45 7 1 * *', $command('app:health-check-monthly')->expression);
        $this->assertSame(35, HealthCheckSettings::RECONCILIATION_DAYS);
    }

    private function lawyer(Firm $firm): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($user, 'lawyer');

        return $user;
    }

    private function matter(Firm $firm, User $user): Matter
    {
        $matter = Matter::factory()->forFirm($firm, $user)->create([
            'opened_at' => now()->subDays(10),
        ]);
        $this->assignToMatter($user, $matter);

        return $matter;
    }

    private function reconcile(Firm $firm, User $user, ?Carbon $when = null): void
    {
        $when ??= now();
        BankReconciliation::create([
            'firm_id' => $firm->id,
            'as_at_date' => $when->toDateString(),
            'reconciliation_date' => $when->toDateString(),
            'paper_statement_balance' => 0,
            'system_cash_sheet_balance' => 0,
            'aggregate_client_ledger_balance' => 0,
            'discrepancy' => 0,
            'status' => 'balanced',
            'workflow_status' => 'signed_off',
            'signed_off_at' => $when,
            'signed_off_by' => $user->id,
            'performed_by' => $user->id,
        ]);
    }

    private function posting(Firm $firm, User $user, Matter $matter, string $entry, string $amount, ?string $date = null): void
    {
        $date ??= now()->toDateString();
        $tx = FinancialTransaction::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'transaction_date' => $date,
            'narrative' => 'Test posting',
            'reference' => 'TEST',
            'transaction_type' => $entry === 'credit' ? 'client_receipt' : 'client_payment',
            'created_by' => $user->id,
        ]);
        LedgerPosting::create([
            'firm_id' => $firm->id,
            'transaction_id' => $tx->id,
            'matter_id' => $matter->id,
            'account_type' => 'matter_client',
            'entry_type' => $entry,
            'amount' => $amount,
            'value_date' => $date,
        ]);
    }

    private function backdate(Matter $matter, int $days): void
    {
        $when = now()->subDays($days);
        $matter->forceFill([
            'opened_at' => $when,
            'created_at' => $when,
            'updated_at' => $when,
        ])->saveQuietly();
        FinancialTransaction::where('matter_id', $matter->id)->update([
            'created_at' => $when,
            'updated_at' => $when,
        ]);
    }

    /** @return array<string, mixed> */
    private function transfer(Matter $matter, string $amount, string $reference): array
    {
        return [
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Transfer to office',
            'reference' => $reference,
            'amount' => $amount,
        ];
    }

    private function receive(LedgerService $svc, Matter $matter, string $amount): void
    {
        $svc->recordClientReceipt([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Receipt on account',
            'reference' => 'BACS',
            'amount' => $amount,
        ]);
    }

    /** @return array<string, mixed> */
    private function settingsPayload(string $userId): array
    {
        return [
            'weekly_recipient_ids' => [$userId],
            'monthly_recipient_ids' => [$userId],
            'serious_extra_recipient_ids' => [],
            'dormant_days' => 90,
            'deadline_warning_days' => 14,
            'unbilled_time_days' => 60,
            'checks' => [
                'overdue_tasks' => true,
                'unbilled_time' => true,
            ],
        ];
    }
}
