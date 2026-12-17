<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\Payment;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Hands-on findings from 17.12.2026: firm-wide files, money only for the
 * assigned team or finance roles, office receipt on an invoice payment,
 * and a sensible matter reference.
 */
class HandsOnFollowUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_any_colleague_can_open_every_matter_in_the_firm_and_not_another_firm(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $lawyer = $this->lawyer($firm);
        $own = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Colleague file']);
        $foreign = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create();

        $this->actingAsUser($lawyer)->get("/matters/{$own->id}")->assertOk();
        $this->actingAsUser($lawyer)->put("/matters/{$own->id}/status", ['status' => 'on_hold'])->assertRedirect();
        $this->assertSame('on_hold', $own->fresh()->status);

        $this->actingAsUser($lawyer)->get("/matters/{$foreign->id}")->assertNotFound();
        $this->actingAsUser($lawyer)->get("/ledger/matters/{$foreign->id}")->assertNotFound();
    }

    public function test_unassigned_staff_see_no_money_and_finance_roles_see_every_ledger(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->assignToMatter($admin, $matter);
        $lawyer = $this->lawyer($firm);
        $accounts = $this->roleUser($firm, 'accounts');

        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('viewFinancial', false)
                ->where('ledgerBalances', null));
        $this->actingAsUser($lawyer)->get("/ledger/matters/{$matter->id}")->assertForbidden();
        $this->actingAsUser($lawyer)->post('/ledger/entries', [
            'matter_id' => $matter->id,
            'transaction_type' => 'client_receipt',
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Should not post',
            'amount' => '10.00',
        ])->assertForbidden();
        $this->actingAsUser($lawyer)->post("/matters/{$matter->id}/invoices/draft")->assertForbidden();

        $this->actingAsUser($accounts)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('viewFinancial', true));
        $this->actingAsUser($accounts)->get("/ledger/matters/{$matter->id}")->assertOk();
        $this->actingAsUser($accounts)->get('/ledger/cash-sheet')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canPost', true));
        $this->actingAsUser($accounts)->post('/ledger/entries', [
            'matter_id' => $matter->id,
            'transaction_type' => 'client_receipt',
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Client money in',
            'amount' => '25.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('25.00', (new LedgerService($firm->id, $accounts->id))->clientBalance($matter->id));
    }

    public function test_an_invoice_payment_credits_the_office_ledger_once(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['vat_registered' => false, 'vat_rate' => 0]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->forMatter($matter)->create([
            'firm_id' => $firm->id,
            'status' => 'sent',
            'invoice_number' => 'GA-2026-0001',
            'subtotal' => 100,
            'vat_amount' => 0,
            'vat_rate' => 0,
            'total' => 100,
            'sent_at' => now(),
        ]);
        $svc = new LedgerService($firm->id, $admin->id);
        $svc->recordBill([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Bill GA-2026-0001',
            'reference' => 'GA-2026-0001',
            'amount' => '100.00',
        ]);
        $this->assertSame('100.00', $svc->officeBalance($matter->id));
        $this->assertSame('0.00', $svc->clientBalance($matter->id));

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 100,
            'method' => 'bacs',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('0.00', $svc->officeBalance($matter->id));
        $this->assertSame('0.00', $svc->clientBalance($matter->id));
        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertNotNull($payment->ledger_transaction_id);
        $this->assertSame(1, FinancialTransaction::where('transaction_type', 'invoice_payment')->count());
        $this->assertSame(0, LedgerPosting::where('transaction_id', $payment->ledger_transaction_id)->where('account_type', 'matter_client')->count());
        $this->assertNotNull(Activity::where('description', 'invoice_payment_posted_to_office_ledger')->where('subject_id', $invoice->id)->first());

        $svc->recordInvoiceOfficeReceipt($payment->fresh());
        $this->assertSame(1, FinancialTransaction::where('transaction_type', 'invoice_payment')->count());
        $this->assertSame('0.00', $svc->officeBalance($matter->id));
    }

    public function test_new_matter_numbers_are_prefix_year_and_sequence_and_old_numbers_stay(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['name' => 'Green Associates', 'matter_prefix' => 'GA']);
        $kept = Matter::factory()->forFirm($firm, $admin)->create([
            'matter_number' => '20261469-BT-01000',
        ]);
        $contact = \App\Models\Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'type' => 'individual',
            'first_name' => 'Ann',
            'last_name' => 'Example',
        ]);

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'First new file',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Second new file',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $year = now()->format('Y');
        $this->assertSame('20261469-BT-01000', $kept->fresh()->matter_number);
        $this->assertDatabaseHas('matters', ['name' => 'First new file', 'matter_number' => "GA-{$year}-0001"]);
        $this->assertDatabaseHas('matters', ['name' => 'Second new file', 'matter_number' => "GA-{$year}-0002"]);
    }

    public function test_a_blank_matter_prefix_uses_the_firm_name_not_the_invoice_prefix(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'name' => 'Godwin Austen Solicitors',
            'invoice_prefix' => 'INV',
            'matter_prefix' => null,
        ]);
        $contact = \App\Models\Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'type' => 'individual',
            'first_name' => 'Ann',
            'last_name' => 'Example',
        ]);

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Named from the firm',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $year = now()->format('Y');
        $this->assertDatabaseHas('matters', ['name' => 'Named from the firm', 'matter_number' => "GA-{$year}-0001"]);
        $this->assertSame('GA', $firm->fresh()->matter_prefix);
    }

    public function test_a_firm_name_with_no_main_words_uses_mat(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'name' => 'Law & Co',
            'invoice_prefix' => 'INV',
            'matter_prefix' => null,
        ]);
        $contact = \App\Models\Contact::factory()->forFirm($firm)->create([
            'name' => 'Ben Example',
            'type' => 'individual',
            'first_name' => 'Ben',
            'last_name' => 'Example',
        ]);

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Fallback file',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('matters', [
            'name' => 'Fallback file',
            'matter_number' => 'MAT-'.now()->format('Y').'-0001',
        ]);
    }

    public function test_a_sample_letter_can_still_be_sent(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['letter_from_email' => 'office@example.test']);
        $contact = \App\Models\Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'email' => 'ann@example.test',
            'type' => 'individual',
            'first_name' => 'Ann',
            'last_name' => 'Example',
        ]);
        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Letter file',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect();

        $matter = Matter::where('name', 'Letter file')->firstOrFail();
        $letter = MatterLetter::where('matter_id', $matter->id)->where('used_sample_template', true)->firstOrFail();

        \Illuminate\Support\Facades\Mail::fake();
        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('sent', $letter->fresh()->status);
    }

    public function test_sepa_is_not_a_choice_but_old_rows_remain(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->forMatter($matter)->create([
            'firm_id' => $firm->id,
            'status' => 'sent',
            'total' => 50,
            'subtotal' => 50,
            'vat_amount' => 0,
        ]);
        $old = Payment::create([
            'firm_id' => $firm->id,
            'invoice_id' => $invoice->id,
            'amount' => 10,
            'method' => 'stripe_sepa',
            'paid_at' => now(),
        ]);

        $this->assertSame('stripe_sepa', $old->fresh()->method);
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 5,
            'method' => 'stripe_sepa',
            'paid_at' => now()->toDateString(),
        ])->assertSessionHasErrors('method');
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 5,
            'method' => 'faster_payments',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function lawyer(mixed $firm): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($user, 'lawyer');

        return $user;
    }

    private function roleUser(mixed $firm, string $role): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => $role]);
        $this->assignFirmRole($user, $role);

        return $user;
    }
}
