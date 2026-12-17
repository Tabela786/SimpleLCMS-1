<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AutomaticInvoiceGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_from_unbilled_time_is_billed_only_when_approved(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin([
            'vat_registered' => true,
            'vat_rate' => 20,
            'invoice_prefix' => 'INV',
            'invoice_from_email' => 'accounts@example.test',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60,
            'rate' => 200,
            'amount' => 200,
            'billable' => true,
            'billed' => false,
            'description' => 'Advice',
        ]);
        Expense::factory()->forMatter($matter)->create([
            'user_id' => $admin->id,
            'description' => 'Land registry',
            'amount' => 50,
            'vatable' => true,
            'billable' => true,
            'billed' => false,
        ]);
        Expense::factory()->forMatter($matter)->create([
            'user_id' => $admin->id,
            'description' => 'Court fee',
            'amount' => 30,
            'vatable' => false,
            'billable' => true,
            'billed' => false,
        ]);

        $this->actingAsUser($admin)
            ->post("/matters/{$matter->id}/invoices/draft")
            ->assertRedirect();

        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
        $this->assertSame('280.00', number_format((float) $invoice->subtotal, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $invoice->vat_amount, 2, '.', ''));
        $this->assertSame('330.00', number_format((float) $invoice->total, 2, '.', ''));
        $this->assertFalse((bool) $entry->fresh()->billed);
        $this->assertSame($invoice->id, $entry->fresh()->invoice_id);
        $this->assertSame(0, InvoiceEmail::count());
        Mail::assertNothingSent();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/approve")->assertRedirect();

        $invoice->refresh();
        $year = now()->year;
        $this->assertSame('approved', $invoice->status);
        $this->assertSame("INV-{$year}-0001", $invoice->invoice_number);
        $this->assertSame($admin->id, $invoice->approved_by);
        $this->assertNotNull($invoice->approved_at);
        $this->assertTrue((bool) $entry->fresh()->billed);
        $this->assertSame(0, InvoiceEmail::count());
        Mail::assertNothingSent();

        $this->assertDatabaseHas('financial_transactions', [
            'id' => $invoice->ledger_transaction_id,
            'transaction_type' => 'bill',
            'matter_id' => $matter->id,
        ]);
        $this->assertDatabaseHas('ledger_postings', [
            'transaction_id' => $invoice->ledger_transaction_id,
            'account_type' => 'matter_business',
            'entry_type' => 'debit',
            'amount' => '330.00',
        ]);
        $this->assertDatabaseMissing('ledger_postings', [
            'transaction_id' => $invoice->ledger_transaction_id,
            'account_type' => 'cash_sheet_client',
        ]);

        $bill = FinancialTransaction::findOrFail($invoice->ledger_transaction_id);
        $this->assertNotNull(Activity::where('description', 'invoice_approved')->where('subject_id', $invoice->id)->where('causer_id', $admin->id)->first());

        $contact = Contact::factory()->create(['firm_id' => $firm->id, 'email' => 'client@example.test']);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/send-email", [
            'recipient_email' => 'client@example.test',
            'recipient_name' => 'Client',
        ])->assertRedirect();

        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertSame($admin->id, $invoice->sent_by);
        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) {
            return $mail->envelope()->from->address === 'accounts@example.test';
        });
        $this->assertNotNull(Activity::where('description', 'invoice_sent')->where('subject_id', $invoice->id)->where('causer_id', $admin->id)->first());

        $svc = new LedgerService($firm->id, $admin->id);
        $this->assertSame('330.00', $svc->officeBalance($matter->id));
        $this->assertSame('bill', $bill->fresh()->transaction_type);
    }

    public function test_a_firm_that_is_not_vat_registered_adds_no_vat(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'vat_registered' => false,
            'vat_rate' => 20,
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60, 'rate' => 100, 'amount' => 100, 'billable' => true, 'billed' => false,
        ]);
        Expense::factory()->forMatter($matter)->create([
            'user_id' => $admin->id, 'amount' => 40, 'vatable' => true, 'billable' => true, 'billed' => false,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();

        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('0.00', number_format((float) $invoice->vat_amount, 2, '.', ''));
        $this->assertSame('140.00', number_format((float) $invoice->total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->vat_rate, 2, '.', ''));
    }

    public function test_numbers_are_sequential_per_firm_and_drafts_do_not_open_gaps(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['invoice_prefix' => 'INV', 'invoice_sequence' => 1]);
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin(['invoice_prefix' => 'INV', 'invoice_sequence' => 1]);
        $otherMatter = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create();
        $this->seedTime($otherMatter, $otherAdmin);
        $firstMatter = Matter::factory()->forFirm($firm, $admin)->create();
        $secondMatter = Matter::factory()->forFirm($firm, $admin)->create();
        $thirdMatter = Matter::factory()->forFirm($firm, $admin)->create();
        $spare = Matter::factory()->forFirm($firm, $admin)->create();

        $this->seedTime($firstMatter, $admin);
        $this->seedTime($secondMatter, $admin);
        $this->seedTime($thirdMatter, $admin);
        $this->seedTime($spare, $admin);

        $this->actingAsUser($admin)->post("/matters/{$spare->id}/invoices/draft")->assertRedirect();
        $draft = Invoice::where('matter_id', $spare->id)->firstOrFail();
        $this->assertNull($draft->invoice_number);
        $this->actingAsUser($admin)->delete("/billing/{$draft->id}")->assertRedirect();

        $first = $this->approveMatter($admin, $firstMatter);
        $second = $this->approveMatter($admin, $secondMatter);

        $year = now()->year;
        $this->assertSame("INV-{$year}-0001", $first->invoice_number);
        $this->assertSame("INV-{$year}-0002", $second->invoice_number);

        $this->actingAsUser($admin)->post("/billing/{$first->id}/credit-note")->assertRedirect();
        $first->refresh();
        $this->assertSame('credited', $first->status);
        $this->assertSame("INV-{$year}-0001", $first->invoice_number);
        $this->assertNotNull($first->credit_note_number);

        $third = $this->approveMatter($admin, $thirdMatter);
        $this->assertSame("INV-{$year}-0003", $third->invoice_number);

        $this->actingAsUser($admin)->delete("/billing/{$second->id}")
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertNotNull($second->fresh());

        $other = $this->approveMatter($otherAdmin, $otherMatter);
        $this->assertSame("INV-{$year}-0001", $other->invoice_number);

        $this->actingAsUser($otherAdmin)->get("/billing/{$second->id}")->assertNotFound();
    }

    public function test_only_someone_with_approval_permission_can_approve(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->seedTime($matter, $admin);
        $this->actingAsUser($admin)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();
        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();

        $clerk = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($clerk, 'lawyer');
        $this->grantFinances($clerk, true);
        $this->assignToMatter($clerk, $matter);

        $this->actingAsUser($clerk)->post("/billing/{$invoice->id}/approve")->assertForbidden();
        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->invoice_number);

        $approver = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($approver, 'lawyer');
        $this->grantFinances($approver);
        $approver->givePermissionTo('approve_invoices');
        $this->assignToMatter($approver, $matter);

        $this->actingAsUser($approver)->post("/billing/{$invoice->id}/approve")->assertRedirect();
        $this->assertSame('approved', $invoice->fresh()->status);
        $this->assertSame($approver->id, $invoice->fresh()->approved_by);
    }

    public function test_users_without_accounts_access_cannot_see_money(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['invoice_prefix' => 'INV']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->forMatter($matter)->create([
            'invoice_number' => 'INV-SECRET-0099',
            'status' => 'sent',
            'total' => 880,
        ]);

        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $this->assignToMatter($lawyer, $matter);

        $this->actingAsUser($lawyer)->get('/billing')->assertForbidden();
        $this->actingAsUser($lawyer)->get('/billing/month-end')->assertForbidden();
        $this->actingAsUser($lawyer)->get('/billing/chasers')->assertForbidden();
        // The lawyer works on this matter, so its invoice and balances are visible.
        // The firm-wide list above stays closed.
        $this->actingAsUser($lawyer)->get("/billing/{$invoice->id}")->assertOk();
        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('viewFinancial', true)
                ->has('ledgerBalances.client'))
            ->assertSee('INV-SECRET-0099');
    }

    public function test_credit_note_reverses_the_office_bill_and_releases_the_time(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['vat_registered' => true, 'vat_rate' => 20]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = $this->seedTime($matter, $admin, 100);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();
        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/approve")->assertRedirect();
        $invoice->refresh();

        $svc = new LedgerService($firm->id, $admin->id);
        $this->assertSame('120.00', $svc->officeBalance($matter->id));
        $this->assertSame('0.00', $svc->clientBalance($matter->id));

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/credit-note")->assertRedirect();

        $invoice->refresh();
        $this->assertSame('credited', $invoice->status);
        $this->assertNotNull($invoice->credit_note_number);
        $this->assertSame('0.00', $svc->officeBalance($matter->id));
        $this->assertFalse((bool) $entry->fresh()->billed);
        $this->assertNull($entry->fresh()->invoice_id);
        $this->assertSame('bill', FinancialTransaction::findOrFail($invoice->ledger_transaction_id)->transaction_type);
        $this->assertDatabaseHas('financial_transactions', [
            'matter_id' => $matter->id,
            'transaction_type' => 'reversal',
            'reference' => $invoice->invoice_number,
        ]);
        $this->assertNotNull(Activity::where('description', 'invoice_credit_note')->where('causer_id', $admin->id)->first());
    }

    public function test_client_money_cannot_move_until_the_bill_has_been_sent(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['vat_registered' => false, 'vat_rate' => 0]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->seedTime($matter, $admin, 100);

        $svc = new LedgerService($firm->id, $admin->id);
        $svc->recordClientReceipt([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'On account',
            'amount' => '500.00',
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();
        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/approve")->assertRedirect();
        $invoice->refresh();

        $payload = [
            'matter_id' => $matter->id,
            'transaction_type' => 'client_to_office_transfer',
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Costs',
            'reference' => $invoice->invoice_number,
            'amount' => '100.00',
        ];

        $this->actingAsUser($admin)->post('/ledger/entries', $payload)->assertSessionHasErrors('amount');
        $this->assertSame('500.00', $svc->clientBalance($matter->id));

        $contact = Contact::factory()->create(['firm_id' => $firm->id, 'email' => 'client@example.test']);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/send-email", [
            'recipient_email' => 'client@example.test',
        ])->assertRedirect();

        $tooMuch = $payload;
        $tooMuch['amount'] = '100.01';
        $this->actingAsUser($admin)->post('/ledger/entries', $tooMuch)->assertSessionHasErrors('amount');

        $this->actingAsUser($admin)->post('/ledger/entries', $payload)->assertRedirect()->assertSessionHasNoErrors();
        // The transfer waits for a second person. Nothing has moved yet.
        $this->assertSame('500.00', $svc->clientBalance($matter->id));
        $queued = \App\Models\FinancialTransaction::where('matter_id', $matter->id)
            ->where('transaction_type', 'client_to_office_transfer')
            ->where('approval_status', 'awaiting_approval')
            ->firstOrFail();
        $approver = User::factory()->forFirm($firm)->create(['role' => 'accounts']);
        $this->assignFirmRole($approver, 'accounts');
        $this->actingAsUser($approver)->post("/ledger/awaiting-approval/{$queued->id}/approve")->assertRedirect();
        $this->assertSame('400.00', $svc->clientBalance($matter->id));
    }

    public function test_chasers_are_listed_when_ready_and_are_not_sent_until_someone_clicks_send(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin(['invoice_reminders_enabled' => false]);
        $contact = Contact::factory()->create(['firm_id' => $firm->id, 'email' => 'client@example.test']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'due_date' => now()->subDays(8)->toDateString(),
            'subtotal' => 100,
            'vat_amount' => 0,
            'total' => 100,
        ]);

        $this->artisan('app:send-invoice-reminders')->assertExitCode(0);
        $this->assertSame(0, InvoiceEmail::count());
        Mail::assertNothingSent();

        $this->actingAsUser($admin)->get('/billing/chasers')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoices.0.id', $invoice->id));

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/chaser")->assertRedirect();
        $this->assertSame(1, (int) $invoice->fresh()->chasers_sent);
        $this->assertSame(1, InvoiceEmail::where('type', InvoiceEmail::TYPE_CHASER_1)->count());
        Mail::assertSent(InvoiceReminderMail::class, 1);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/chaser")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, (int) $invoice->fresh()->chasers_sent);

        $this->travel(7)->days();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/chaser")->assertRedirect();
        $this->assertSame(2, (int) $invoice->fresh()->chasers_sent);
        Mail::assertSent(InvoiceReminderMail::class, 2);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/chaser")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(2, (int) $invoice->fresh()->chasers_sent);
        $this->assertSame(2, InvoiceEmail::count());
    }

    public function test_month_end_prepares_drafts_for_selected_matters_only(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $included = Matter::factory()->forFirm($firm, $admin)->create();
        $leftOut = Matter::factory()->forFirm($firm, $admin)->create();
        $this->seedTime($included, $admin);
        $this->seedTime($leftOut, $admin);

        $this->actingAsUser($admin)->get('/billing/month-end')->assertOk();
        $this->actingAsUser($admin)->post('/billing/month-end', [
            'matter_ids' => [$included->id],
        ])->assertRedirect();

        $this->assertSame(1, Invoice::where('matter_id', $included->id)->where('status', 'draft')->count());
        $this->assertSame(0, Invoice::where('matter_id', $leftOut->id)->count());
        $this->assertNull(Invoice::where('matter_id', $included->id)->first()->invoice_number);
        Mail::assertNothingSent();
    }

    private function seedTime(Matter $matter, User $user, float $amount = 100): TimeEntry
    {
        return TimeEntry::factory()->forMatter($matter)->forUser($user)->create([
            'duration_minutes' => 60,
            'rate' => $amount,
            'amount' => $amount,
            'billable' => true,
            'billed' => false,
        ]);
    }

    private function approveMatter(User $user, Matter $matter): Invoice
    {
        $this->actingAsUser($user)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();
        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->actingAsUser($user)->post("/billing/{$invoice->id}/approve")->assertRedirect();

        return $invoice->fresh();
    }
}
