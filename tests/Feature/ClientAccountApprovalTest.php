<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Payments out of the client account wait for a second authorised person
 * before they are posted. Receipts still post straight away. Nothing here
 * moves money at a bank.
 */
class ClientAccountApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function receipt(User $admin, Matter $matter, string $amount = '100.00'): void
    {
        $this->actingAsUser($admin)->post('/ledger/entries', [
            'matter_id' => $matter->id,
            'transaction_type' => 'client_receipt',
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Client money in',
            'reference' => 'BACS-1',
            'amount' => $amount,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function queue(User $user, Matter $matter, string $type = 'client_payment', string $amount = '40.00', string $payee = 'client'): FinancialTransaction
    {
        $this->actingAsUser($user)->post('/ledger/entries', [
            'matter_id' => $matter->id,
            'transaction_type' => $type,
            'payee_kind' => $type === 'client_payment' ? $payee : null,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Money out',
            'reference' => 'INV-1001',
            'amount' => $amount,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return FinancialTransaction::where('matter_id', $matter->id)
            ->where('transaction_type', $type)
            ->latest('created_at')
            ->firstOrFail();
    }

    private function approver(mixed $firm): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($user, 'lawyer');
        $user->givePermissionTo(['view_finances', 'approve_client_account_payments']);

        return $user;
    }

    public function test_a_receipt_posts_immediately_and_a_payment_out_does_not(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);

        $receipt = FinancialTransaction::where('transaction_type', 'client_receipt')->firstOrFail();
        $this->assertSame('posted', $receipt->approval_status);
        $this->assertSame(2, $receipt->postings()->count());

        $payment = $this->queue($admin, $matter, 'client_payment', '25.00', 'refund');
        $this->assertSame('awaiting_approval', $payment->approval_status);
        $this->assertSame('refund', $payment->payee_kind);
        $this->assertSame(0, $payment->postings()->count());
        $this->assertSame(0, LedgerPosting::where('transaction_id', $payment->id)->count());
        $this->assertSame('100.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('awaitingClientPayments', 1));
    }

    public function test_the_person_who_entered_a_payment_cannot_approve_it(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);
        $payment = $this->queue($admin, $matter);

        $this->actingAsUser($admin)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve")
            ->assertSessionHasErrors('self_approval_reason');

        $this->assertSame('awaiting_approval', $payment->fresh()->approval_status);
        $this->assertSame(0, $payment->postings()->count());
    }

    public function test_a_second_authorised_person_approves_and_both_are_logged(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter, '80.00');
        $payment = $this->queue($admin, $matter, 'client_payment', '30.00', 'third_party');
        $approver = $this->approver($firm);

        $this->actingAsUser($approver)->get('/ledger/awaiting-approval')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Ledger/AwaitingApproval')
                ->has('awaiting', 1)
                ->where('awaiting.0.label', 'Payment to third party')
                ->where('awaiting.0.can_approve', true));

        $this->actingAsUser($approver)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame('posted', $payment->approval_status);
        $this->assertSame($approver->id, $payment->approved_by);
        $this->assertNotNull($payment->approved_at);
        $this->assertFalse($payment->self_approved);
        $this->assertSame(2, $payment->postings()->count());
        $this->assertDatabaseHas('trust_entries', [
            'matter_id' => $matter->id,
            'type' => 'disbursement',
            'amount' => '30.00',
        ]);
        $this->assertSame('50.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));

        $log = Activity::where('subject_id', $payment->id)
            ->where('description', 'Approved a client account payment')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->properties['submitted_by']);
        $this->assertSame($approver->id, $log->properties['approved_by']);
        $this->assertNotEmpty($log->properties['submitted_at']);
        $this->assertNotEmpty($log->properties['approved_at']);
        $this->assertFalse($log->properties['flagged']);
        $this->assertSame($approver->id, $log->causer_id);
    }

    public function test_a_transfer_to_office_posts_both_sides_only_after_approval(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter, '200.00');
        $transfer = $this->queue($admin, $matter, 'client_to_office_transfer', '75.00');
        $this->assertSame(0, $transfer->postings()->count());

        $this->actingAsUser($this->approver($firm))
            ->post("/ledger/awaiting-approval/{$transfer->id}/approve")
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(4, $transfer->fresh()->postings()->count());
        $svc = new LedgerService($firm->id, $admin->id);
        $this->assertSame('125.00', $svc->clientBalance($matter->id));
        // Office balance is a credit (negative) once the transfer is posted.
        $this->assertSame('-75.00', $svc->officeBalance($matter->id));
    }

    public function test_rejection_keeps_the_money_on_the_client_account_and_stores_the_reason(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);
        $payment = $this->queue($admin, $matter);
        $approver = $this->approver($firm);

        $this->actingAsUser($approver)
            ->post("/ledger/awaiting-approval/{$payment->id}/reject", [])
            ->assertSessionHasErrors('rejection_reason');

        $this->actingAsUser($approver)
            ->post("/ledger/awaiting-approval/{$payment->id}/reject", [
                'rejection_reason' => 'Wrong matter — please enter it again.',
            ])
            ->assertRedirect()->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame('rejected', $payment->approval_status);
        $this->assertSame($approver->id, $payment->rejected_by);
        $this->assertSame('Wrong matter — please enter it again.', $payment->rejection_reason);
        $this->assertSame(0, $payment->postings()->count());
        $this->assertSame('100.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));

        $log = Activity::where('subject_id', $payment->id)
            ->where('description', 'Rejected a client account payment')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->properties['submitted_by']);
        $this->assertSame($approver->id, $log->properties['rejected_by']);
        $this->assertSame('Wrong matter — please enter it again.', $log->properties['rejection_reason']);
        $this->assertNotEmpty($log->properties['rejected_at']);
    }

    public function test_someone_without_the_permission_cannot_approve_or_open_another_firms_payment(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);
        $payment = $this->queue($admin, $matter);

        $colleague = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($colleague, 'lawyer');
        $this->grantFinances($colleague, true);

        $this->actingAsUser($colleague)->get('/ledger/awaiting-approval')->assertOk();
        $this->actingAsUser($colleague)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve")
            ->assertForbidden();

        $stranger = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($stranger, 'lawyer');
        $this->actingAsUser($stranger)->get('/ledger/awaiting-approval')->assertForbidden();

        $this->actingAsUser($otherAdmin)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve")
            ->assertNotFound();
        $this->assertSame('awaiting_approval', $payment->fresh()->approval_status);

        $this->assertFalse($otherFirm->allowsClientPaymentSelfApproval());
    }

    public function test_self_approval_is_off_unless_the_only_authorised_person_turns_it_on_and_writes_a_reason(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->assertFalse($firm->allowsClientPaymentSelfApproval());
        $this->assertSame(1, $firm->clientPaymentApproverCount());

        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);
        $payment = $this->queue($admin, $matter, 'client_payment', '10.00', 'client');

        $this->actingAsUser($admin)->put('/admin/firm', [
            'allow_client_payment_self_approval' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($firm->fresh()->allowsClientPaymentSelfApproval());

        $this->actingAsUser($admin)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve", ['self_approval_reason' => 'short'])
            ->assertSessionHasErrors('self_approval_reason');

        $this->actingAsUser($admin)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve", [
                'self_approval_reason' => 'I am the only authorised person at this firm today.',
            ])
            ->assertRedirect()->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame('posted', $payment->approval_status);
        $this->assertTrue($payment->self_approved);
        $this->assertSame('I am the only authorised person at this firm today.', $payment->self_approval_reason);
        $this->assertSame('90.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));

        $log = Activity::where('subject_id', $payment->id)
            ->where('description', 'Self-approved a client account payment')
            ->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->properties['flagged']);
        $this->assertSame('I am the only authorised person at this firm today.', $log->properties['self_approval_reason']);
        $this->assertSame($admin->id, $log->properties['submitted_by']);
        $this->assertSame($admin->id, $log->properties['approved_by']);
    }

    public function test_self_approval_stays_blocked_when_a_second_authorised_person_exists(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->approver($firm);
        $this->assertSame(2, $firm->fresh()->clientPaymentApproverCount());

        $this->actingAsUser($admin)->put('/admin/firm', [
            'allow_client_payment_self_approval' => true,
        ])->assertRedirect();

        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter);
        $payment = $this->queue($admin, $matter);

        $this->actingAsUser($admin)
            ->post("/ledger/awaiting-approval/{$payment->id}/approve", [
                'self_approval_reason' => 'I should not be able to approve this myself.',
            ])
            ->assertSessionHasErrors('self_approval_reason');

        $this->assertSame('awaiting_approval', $payment->fresh()->approval_status);
    }

    public function test_two_waiting_payments_cannot_together_overdraw_the_client_account(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter, '100.00');
        $this->queue($admin, $matter, 'client_payment', '60.00');

        $this->actingAsUser($admin)->post('/ledger/entries', [
            'matter_id' => $matter->id,
            'transaction_type' => 'client_payment',
            'payee_kind' => 'client',
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Too much',
            'amount' => '50.00',
        ])->assertSessionHasErrors('amount');

        $this->assertSame(1, FinancialTransaction::where('approval_status', 'awaiting_approval')->count());
        $this->assertSame('100.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));
    }

    public function test_approval_is_blocked_when_the_client_account_no_longer_covers_it(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($admin, $matter, '100.00');
        $payment = $this->queue($admin, $matter, 'client_payment', '80.00');

        (new LedgerService($firm->id, $admin->id))->recordClientPayment([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Already paid out',
            'amount' => '50.00',
        ]);

        $this->actingAsUser($this->approver($firm))
            ->post("/ledger/awaiting-approval/{$payment->id}/approve")
            ->assertSessionHasErrors('amount');

        $this->assertSame('awaiting_approval', $payment->fresh()->approval_status);
        $this->assertSame('50.00', (new LedgerService($firm->id, $admin->id))->clientBalance($matter->id));
    }
}
