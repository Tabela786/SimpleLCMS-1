<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterClosure;
use App\Models\MatterHandover;
use App\Models\Note;
use App\Models\Task;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Handover notes, holiday cover, file closure, supervision reviews
 * and the one-page matter summary.
 */
class FileCareTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_fee_earner_prepares_a_handover_the_new_earner_can_edit_and_read(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $from = User::factory()->forFirm($firm)->create(['full_name' => 'Alex Earner']);
        $to = User::factory()->forFirm($firm)->create(['full_name' => 'Blake Earner']);
        $this->assignFirmRole($from, 'lawyer');
        $this->assignFirmRole($to, 'lawyer');

        $matter = Matter::factory()->forFirm($firm, $from)->create([
            'name' => 'Boundary dispute',
            'status' => 'open',
            'description' => 'Fence and right of way.',
        ]);
        $this->assignToMatter($from, $matter);
        Note::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $from->id,
            'body' => 'Counsel advised we chase the witness.',
            'type' => 'note',
            'logged_at' => now(),
        ]);
        Task::factory()->forFirm($firm, $from)->create([
            'matter_id' => $matter->id,
            'title' => 'Chase the witness statement',
            'status' => 'todo',
            'due_date' => now()->addDays(4),
        ]);

        $this->actingAsUser($admin)
            ->put("/matters/{$matter->id}/responsible", ['responsible_user_id' => $to->id])
            ->assertRedirect();

        $handover = MatterHandover::where('matter_id', $matter->id)->first();
        $this->assertNotNull($handover);
        $this->assertSame('pending', $handover->status);
        $this->assertSame($to->id, $handover->to_user_id);
        $this->assertStringContainsString('Chase the witness statement', $handover->body);
        $this->assertStringContainsString('Counsel advised we chase the witness.', $handover->body);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'handover_prepared',
            'subject_id' => $matter->id,
            'causer_id' => $admin->id,
        ]);

        $this->actingAsUser($admin)
            ->put("/matters/{$matter->id}/responsible", ['responsible_user_id' => $to->id])
            ->assertRedirect();
        $this->assertSame(1, MatterHandover::where('matter_id', $matter->id)->count());

        $this->actingAsUser($to)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('handovers.0.id', $handover->id));

        $this->actingAsUser($from)
            ->put("/matters/{$matter->id}/handovers/{$handover->id}", ['body' => 'Should not stick'])
            ->assertForbidden();
        $this->actingAsUser($from)
            ->post("/matters/{$matter->id}/handovers/{$handover->id}/read")
            ->assertForbidden();

        $this->actingAsUser($to)
            ->put("/matters/{$matter->id}/handovers/{$handover->id}", ['body' => "Updated handover.\nStill about the witness."])
            ->assertRedirect();
        $this->actingAsUser($to)
            ->post("/matters/{$matter->id}/handovers/{$handover->id}/read", [
                'body' => "Updated handover.\nStill about the witness.",
            ])
            ->assertRedirect();

        $handover->refresh();
        $this->assertSame('read', $handover->status);
        $this->assertNotNull($handover->read_at);
        $this->assertStringContainsString('Updated handover.', $handover->body);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'handover_marked_read',
            'causer_id' => $to->id,
        ]);

        $this->actingAsUser($adminB)
            ->put("/matters/{$matter->id}/handovers/{$handover->id}", ['body' => 'Cross firm'])
            ->assertNotFound();
    }

    public function test_holiday_cover_lists_the_period_and_names_a_colleague(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['full_name' => 'Casey Fee']);
        $colleague = User::factory()->forFirm($firm)->create(['full_name' => 'Drew Cover']);
        $other = User::factory()->forFirm($firm)->create(['full_name' => 'Eden Other']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $this->assignFirmRole($colleague, 'lawyer');
        $this->assignFirmRole($other, 'lawyer');

        $matter = Matter::factory()->forFirm($firm, $lawyer)->create(['name' => 'Casey file', 'status' => 'open']);
        $this->assignToMatter($lawyer, $matter);
        $inRange = Task::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'title' => 'In range task',
            'status' => 'todo',
            'due_date' => now()->addDays(4),
        ]);
        Task::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'title' => 'Far task',
            'status' => 'todo',
            'due_date' => now()->addDays(40),
        ]);
        CalendarEvent::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'title' => 'CMC hearing',
            'type' => 'court_date',
            'is_court_date' => true,
            'start_at' => now()->addDays(5),
            'end_at' => now()->addDays(5)->addHour(),
        ]);
        CalendarEvent::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'title' => 'Limitation key date',
            'type' => 'other',
            'is_court_date' => false,
            'start_at' => now()->addDays(6),
            'end_at' => now()->addDays(6)->addHour(),
        ]);

        $otherMatter = Matter::factory()->forFirm($firm, $other)->create(['status' => 'open']);
        Task::factory()->forFirm($firm, $other)->create([
            'matter_id' => $otherMatter->id,
            'title' => 'Not my file',
            'status' => 'todo',
            'due_date' => now()->addDays(4),
        ]);

        $from = now()->addDay()->toDateString();
        $to = now()->addDays(12)->toDateString();

        $this->actingAsUser($lawyer)
            ->get("/holiday-cover?from={$from}&to={$to}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('items', function ($items) {
                $titles = collect($items)->pluck('title');
                $kinds = collect($items)->pluck('kind');

                return $titles->contains('In range task')
                    && $titles->contains('CMC hearing')
                    && $titles->contains('Limitation key date')
                    && ! $titles->contains('Far task')
                    && ! $titles->contains('Not my file')
                    && $kinds->contains('Hearing')
                    && $kinds->contains('Key date')
                    && $kinds->contains('Open task');
            }));

        $this->actingAsUser($lawyer)
            ->get("/holiday-cover?user_id={$other->id}&from={$from}&to={$to}")
            ->assertForbidden();
        $this->actingAsUser($lawyer)
            ->get("/holiday-cover?user_id={$adminB->id}&from={$from}&to={$to}")
            ->assertForbidden();

        $this->actingAsUser($admin)
            ->get("/holiday-cover?user_id={$lawyer->id}&from={$from}&to={$to}")
            ->assertOk();
        $this->actingAsUser($admin)
            ->get("/holiday-cover?user_id={$adminB->id}&from={$from}&to={$to}")
            ->assertNotFound();

        $this->actingAsUser($lawyer)->post('/holiday-cover/assign', [
            'user_id' => $lawyer->id,
            'from' => $from,
            'to' => $to,
            'item_type' => 'task',
            'item_id' => $inRange->id,
            'cover_user_id' => $colleague->id,
        ])->assertRedirect();

        $this->assertDatabaseHas('cover_assignments', [
            'fee_earner_id' => $lawyer->id,
            'item_id' => $inRange->id,
            'cover_user_id' => $colleague->id,
        ]);
        $this->assertDatabaseMissing('matter_user', [
            'matter_id' => $matter->id,
            'user_id' => $colleague->id,
        ]);
        $this->assertDatabaseHas('activity_log', ['description' => 'cover_assigned']);

        $this->actingAsUser($admin)->post('/holiday-cover/assign-all', [
            'user_id' => $lawyer->id,
            'from' => $from,
            'to' => $to,
            'cover_user_id' => $colleague->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('matter_user', [
            'matter_id' => $matter->id,
            'user_id' => $colleague->id,
        ]);

        $this->actingAsUser($lawyer)
            ->get("/holiday-cover/print?from={$from}&to={$to}")
            ->assertOk()
            ->assertSee('In range task')
            ->assertSee('Drew Cover');

        $pdf = $this->actingAsUser($lawyer)->get("/holiday-cover/pdf?from={$from}&to={$to}");
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_file_cannot_close_until_the_checklist_passes_and_records_who_closed_it(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create();
        $this->assignFirmRole($lawyer, 'lawyer');
        $matter = Matter::factory()->forFirm($firm, $lawyer)->create(['status' => 'open']);
        $this->assignToMatter($lawyer, $matter);

        $this->actingAsUser($lawyer)
            ->put("/matters/{$matter->id}/status", ['status' => 'closed'])
            ->assertSessionHasErrors(['final_bill_settled', 'documents_filed']);
        $this->assertSame('open', $matter->fresh()->status);

        (new LedgerService($firm->id, $admin->id))->recordClientReceipt([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Client money on account',
            'reference' => 'BACS-9',
            'amount' => '25.00',
        ]);

        $blocked = $this->actingAsUser($lawyer)->put("/matters/{$matter->id}/status", [
            'status' => 'closed',
            'final_bill_settled' => true,
            'documents_filed' => true,
        ]);
        $blocked->assertSessionHasErrors('client_money');
        $this->assertStringNotContainsString('£', session('errors')->get('client_money')[0]);
        $this->assertSame('open', $matter->fresh()->status);
        $this->assertSame(0, MatterClosure::where('matter_id', $matter->id)->count());

        (new LedgerService($firm->id, $admin->id))->recordClientPayment([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Returned to client',
            'reference' => 'CHQ-1',
            'amount' => '25.00',
        ]);

        $this->actingAsUser($admin)->put('/admin/firm', ['file_retention_years' => 15])->assertRedirect();
        $this->assertSame(15, $firm->fresh()->file_retention_years);

        $this->actingAsUser($lawyer)->put("/matters/{$matter->id}/status", [
            'status' => 'closed',
            'final_bill_settled' => true,
            'documents_filed' => true,
        ])->assertRedirect();

        $matter->refresh();
        $this->assertSame('closed', $matter->status);
        $this->assertNotNull($matter->closed_at);
        $closure = MatterClosure::where('matter_id', $matter->id)->first();
        $this->assertNotNull($closure);
        $this->assertSame($lawyer->id, $closure->closed_by_user_id);
        $this->assertTrue($closure->final_bill_settled);
        $this->assertTrue($closure->documents_filed);
        $this->assertSame('0.00', number_format((float) $closure->client_money_balance, 2, '.', ''));
        $this->assertSame(now()->addYears(15)->year, $closure->retention_until->year);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'matter_closed',
            'subject_id' => $matter->id,
            'causer_id' => $lawyer->id,
        ]);

        $already = Matter::factory()->forFirm($firm, $admin)->create([
            'status' => 'closed',
            'closed_at' => now()->subYear(),
        ]);
        $this->actingAsUser($admin)
            ->put("/matters/{$already->id}/status", ['status' => 'archived'])
            ->assertRedirect();
        $this->assertSame(0, MatterClosure::where('matter_id', $already->id)->count());
        $this->assertSame('archived', $already->fresh()->status);
    }

    public function test_supervisor_records_a_review_with_a_follow_up_task(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create();
        $this->assignFirmRole($lawyer, 'lawyer');
        $matter = Matter::factory()->forFirm($firm, $lawyer)->create(['name' => 'Reviewed file', 'status' => 'open']);
        $this->assignToMatter($lawyer, $matter);
        $unreviewed = Matter::factory()->forFirm($firm, $lawyer)->create(['name' => 'Never looked at', 'status' => 'open']);
        $foreign = Matter::factory()->forFirm($firmB, $adminB)->create(['status' => 'open']);

        $partner = User::factory()->forFirm($firm)->create(['full_name' => 'Pat Supervisor', 'role' => 'partner']);
        $this->assignFirmRole($partner, 'partner');
        $partner->givePermissionTo('view_all_matters');

        $this->actingAsUser($lawyer)->post("/matters/{$matter->id}/reviews", [
            'reviewed_on' => now()->toDateString(),
            'rating' => 'amber',
            'comments' => 'Disclosure is behind.',
        ])->assertForbidden();
        $this->actingAsUser($lawyer)->get('/file-reviews')->assertForbidden();

        $this->actingAsUser($partner)->post("/matters/{$matter->id}/reviews", [
            'reviewed_on' => now()->toDateString(),
            'rating' => 'amber',
            'comments' => 'Disclosure is behind.',
            'actions' => [['text' => 'Chase disclosure', 'make_task' => true]],
        ])->assertRedirect();

        $this->assertDatabaseHas('file_reviews', [
            'matter_id' => $matter->id,
            'reviewer_id' => $partner->id,
            'rating' => 'amber',
        ]);
        $this->assertDatabaseHas('tasks', [
            'matter_id' => $matter->id,
            'title' => 'Chase disclosure',
            'assignee_id' => $lawyer->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'file_review_recorded',
            'subject_id' => $matter->id,
            'causer_id' => $partner->id,
        ]);

        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fileReviews.0.comments', 'Disclosure is behind.')
                ->where('fileReviews.0.rating', 'amber'));

        $this->actingAsUser($partner)->get('/file-reviews')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('reviews', 1)
                ->where('neverReviewed', fn ($rows) => collect($rows)->pluck('id')->contains($unreviewed->id)
                    && ! collect($rows)->pluck('id')->contains($matter->id)));

        $this->actingAsUser($admin)->get('/file-reviews')->assertOk();

        $this->actingAsUser($partner)
            ->post("/matters/{$foreign->id}/reviews", [
                'reviewed_on' => now()->toDateString(),
                'rating' => 'red',
                'comments' => 'Not our file.',
            ])
            ->assertNotFound();
    }

    public function test_one_page_summary_hides_money_without_finance_permission(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['full_name' => 'Casey Fee']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $matter = Matter::factory()->forFirm($firm, $lawyer)->create([
            'name' => 'Boundary dispute',
            'status' => 'open',
            'description' => 'Fence and right of way.',
        ]);
        $this->assignToMatter($lawyer, $matter);
        $client = Contact::factory()->forFirm($firm)->create(['name' => 'Ada Client']);
        $other = Contact::factory()->forFirm($firm)->create(['name' => 'Other Party Ltd']);
        $matter->contacts()->attach($client->id, ['role' => 'client']);
        $matter->contacts()->attach($other->id, ['role' => 'opposing_party']);
        Task::factory()->forFirm($firm, $lawyer)->create([
            'matter_id' => $matter->id,
            'title' => 'Send the draft letter',
            'status' => 'todo',
            'due_date' => now()->addDays(2),
        ]);

        $page = $this->actingAsUser($lawyer)->get("/matters/{$matter->id}/summary");
        $page->assertOk();
        $page->assertSee('Boundary dispute');
        $page->assertSee('Ada Client');
        $page->assertSee('Other Party Ltd');
        $page->assertSee('Casey Fee');
        $page->assertSee('Send the draft letter');
        $page->assertSee('Client ledger');
        $outsider = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($outsider, 'lawyer');
        $outsider->givePermissionTo('view_all_matters');
        $this->actingAsUser($outsider)->get("/matters/{$matter->id}/summary")
            ->assertOk()
            ->assertDontSee('Client ledger');
        $this->assertDatabaseHas('activity_log', [
            'description' => 'matter_summary_opened',
            'subject_id' => $matter->id,
            'causer_id' => $lawyer->id,
        ]);

        $this->grantFinances($lawyer);
        $this->actingAsUser($lawyer->fresh())->get("/matters/{$matter->id}/summary")
            ->assertOk()
            ->assertSee('Client ledger');

        $pdf = $this->actingAsUser($lawyer->fresh())->get("/matters/{$matter->id}/summary/pdf");
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAsUser($adminB)->get("/matters/{$matter->id}/summary")->assertNotFound();
    }
}
