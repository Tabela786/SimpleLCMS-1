<?php

namespace Tests\Feature;

use App\Jobs\SendInvoiceEmail;
use App\Mail\PaymentReceiptMail;
use App\Models\Contact;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\User;
use App\Services\InvoiceEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Firm, 1: User, 2: Invoice, 3: Matter}
     */
    private function world(bool $withEmailContact = true): array
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        if ($withEmailContact) {
            $contact = Contact::factory()->create([
                'firm_id' => $firm->id, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
            ]);
            $matter->contacts()->attach($contact->id, ['role' => 'client']);
        }

        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 200, 'vat_rate' => 0, 'vat_amount' => 0, 'total' => 200, 'discount_amount' => 0,
        ]);

        return [$firm, $admin, $invoice, $matter];
    }

    private function recordPayment(User $user, Invoice $invoice, float $amount = 200, string $method = 'bank_transfer')
    {
        return $this->actingAsUser($user)->post("/billing/{$invoice->id}/payments", [
            'amount' => $amount,
            'method' => $method,
            'paid_at' => now()->toDateString(),
        ]);
    }

    private function lawyerOn(Firm $firm, Matter $matter, bool $manage): User
    {
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $this->grantFinances($lawyer, $manage);
        $this->assignToMatter($lawyer, $matter);

        return $lawyer;
    }

    public function test_recording_a_payment_prepares_a_receipt_and_sends_nothing(): void
    {
        Mail::fake();
        Bus::fake();
        [$firm, $admin, $invoice] = $this->world();

        $this->recordPayment($admin, $invoice)
            ->assertRedirect()
            ->assertSessionHas('success', 'Payment recorded. The receipt is ready to check and send. Nothing has been sent to the client yet.');

        $this->assertSame('paid', $invoice->fresh()->status);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(InvoiceEmail::TYPE_PAYMENT_RECEIPT, $log->type);
        $this->assertSame($payment->id, $log->payment_id);
        $this->assertSame('ada@example.com', $log->recipient_email);
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->status);
        $this->assertSame('Ready to send', $log->statusLabel());
        $this->assertSame(0, $log->attempts);
        $this->assertNull($log->sent_at);
        $this->assertNull($log->sent_by_user_id);
        $this->assertStringContainsString('Payment received for invoice', $log->subject);

        Bus::assertNotDispatched(SendInvoiceEmail::class);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $prepared = Activity::query()->where('description', 'payment_receipt_prepared')->first();
        $this->assertNotNull($prepared);
        $this->assertSame($admin->id, $prepared->causer_id);
        $this->assertSame($invoice->id, $prepared->subject_id);
        $this->assertSame($log->id, $prepared->properties['email_id']);

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Show')
                ->where('invoice.emails.0.status', InvoiceEmail::STATUS_READY_TO_SEND)
                ->where('invoice.emails.0.type', InvoiceEmail::TYPE_PAYMENT_RECEIPT)
                ->where('invoice.emails.0.recipient_email', 'ada@example.com'));

        $html = (new PaymentReceiptMail($invoice->fresh(), $firm, 'Ada Lovelace', 'ada@example.com', $payment))->render();
        $this->assertStringContainsString('£200.00', $html);
        $this->assertStringContainsString('Bank Transfer', $html);
        $this->assertStringContainsString('This invoice is now paid in full.', $html);
        $this->assertStringContainsString('OUTSTANDING', $html);
        $this->assertStringNotContainsString('#006B64', $html);
    }

    public function test_queue_worker_does_not_send_a_receipt_that_is_ready_to_send(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();

        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        SendInvoiceEmail::dispatch($log->id);
        app(InvoiceEmailService::class)->attempt($log->fresh());

        Mail::assertNothingSent();
        $fresh = $log->fresh();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $fresh->status);
        $this->assertSame(0, $fresh->attempts);
    }

    public function test_clicking_send_dispatches_the_receipt_once(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send")
            ->assertRedirect()
            ->assertSessionHas('success', 'Payment receipt sent to ada@example.com.');

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send")
            ->assertRedirect()
            ->assertSessionHas('error', 'That receipt has already been sent.');

        Mail::assertSent(PaymentReceiptMail::class, 1);
        Mail::assertSent(PaymentReceiptMail::class, function (PaymentReceiptMail $mail) use ($payment) {
            return $mail->hasTo('ada@example.com') && $mail->payment->id === $payment->id;
        });

        $fresh = $log->fresh();
        $this->assertSame(InvoiceEmail::STATUS_SENT, $fresh->status);
        $this->assertSame($admin->id, $fresh->sent_by_user_id);
        $this->assertNotNull($fresh->sent_at);

        $sent = Activity::query()->where('description', 'payment_receipt_sent')->first();
        $this->assertNotNull($sent);
        $this->assertSame($admin->id, $sent->causer_id);
        $this->assertSame($invoice->id, $sent->subject_id);
        $this->assertSame($log->id, $sent->properties['email_id']);
        $this->assertSame('ada@example.com', $sent->properties['recipient_email']);
        $this->assertNotEmpty($sent->properties['clicked_at']);
    }

    public function test_user_from_another_firm_cannot_preview_or_send_the_receipt(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        [$firmB, $adminB] = $this->createFirmAndAdmin();

        $this->actingAsUser($adminB)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send")
            ->assertNotFound();

        $this->actingAsUser($adminB)
            ->get("/billing/{$invoice->id}/emails/{$log->id}/preview")
            ->assertNotFound();

        $this->actingAsUser($adminB)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/do-not-send")
            ->assertNotFound();

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->fresh()->status);
    }

    public function test_user_without_billing_permission_cannot_send_the_receipt(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice, $matter] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $viewer = $this->lawyerOn($firm, $matter, manage: false);

        $this->actingAsUser($viewer)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send")
            ->assertForbidden();

        $this->actingAsUser($viewer)
            ->get("/billing/{$invoice->id}/emails/{$log->id}/preview")
            ->assertForbidden();

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->fresh()->status);
    }

    public function test_assigned_user_with_billing_permission_can_send_the_receipt(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice, $matter] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $clerk = $this->lawyerOn($firm, $matter, manage: true);

        $this->actingAsUser($clerk)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send")
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(PaymentReceiptMail::class, 1);
        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->fresh()->status);
        $this->assertSame($clerk->id, $log->fresh()->sent_by_user_id);

        $sent = Activity::query()->where('description', 'payment_receipt_sent')->first();
        $this->assertSame($clerk->id, $sent?->causer_id);
    }

    public function test_send_refuses_a_recipient_who_is_not_a_contact_on_the_matter(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send", [
                'recipient_email' => 'stranger@example.com',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('recipient_email');

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->fresh()->status);
        $this->assertSame('ada@example.com', $log->fresh()->recipient_email);
    }

    public function test_send_can_use_another_contact_email_on_the_same_matter(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice, $matter] = $this->world();
        $other = Contact::factory()->create([
            'firm_id' => $firm->id, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'grace@example.com',
        ]);
        $matter->contacts()->attach($other->id, ['role' => 'client']);

        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/send", [
                'recipient_email' => 'grace@example.com',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Payment receipt sent to grace@example.com.');

        Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail) => $mail->hasTo('grace@example.com'));
        $this->assertSame('grace@example.com', $log->fresh()->recipient_email);
    }

    public function test_do_not_send_keeps_the_receipt_and_it_is_never_emailed(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/do-not-send")
            ->assertRedirect()
            ->assertSessionHas('success', 'Receipt kept on record. It will not be emailed to the client.');

        $fresh = $log->fresh();
        $this->assertSame(InvoiceEmail::STATUS_NOT_SENT, $fresh->status);
        $this->assertSame($admin->id, $fresh->declined_by_user_id);
        $this->assertNotNull($fresh->declined_at);

        $declined = Activity::query()->where('description', 'payment_receipt_not_sent')->first();
        $this->assertSame($admin->id, $declined?->causer_id);

        SendInvoiceEmail::dispatch($log->id);
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/emails/{$log->id}/send")->assertRedirect();
        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/emails/{$log->id}/retry")->assertRedirect();

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_NOT_SENT, $log->fresh()->status);
    }

    public function test_retry_cannot_send_a_receipt_staff_have_not_chosen_to_send(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/retry")
            ->assertRedirect()
            ->assertSessionHas('error', 'This receipt has not been sent yet. Check it and use Send.');

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->fresh()->status);
    }

    public function test_a_failed_receipt_that_staff_already_chose_to_send_can_still_be_retried(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $log->update([
            'status' => InvoiceEmail::STATUS_FAILED,
            'attempts' => 3,
            'sent_by_user_id' => $admin->id,
            'last_error' => 'Mailbox unavailable',
        ]);

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/retry")
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(PaymentReceiptMail::class, 1);
        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->fresh()->status);
    }

    public function test_receipts_already_queued_before_this_change_are_still_delivered(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice)->assertRedirect();

        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $log->update(['status' => InvoiceEmail::STATUS_QUEUED]);

        SendInvoiceEmail::dispatch($log->id);

        Mail::assertSent(PaymentReceiptMail::class, 1);
        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->fresh()->status);
    }

    public function test_partial_payment_receipt_shows_balance_outstanding(): void
    {
        Mail::fake();
        Bus::fake();
        [$firm, $admin, $invoice] = $this->world();

        $this->recordPayment($admin, $invoice, 50, 'cash')->assertRedirect();

        $this->assertSame('partial', $invoice->fresh()->status);
        Mail::assertNothingSent();
        Bus::assertNotDispatched(SendInvoiceEmail::class);

        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->status);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $html = (new PaymentReceiptMail($invoice->fresh(), $firm, 'Ada Lovelace', 'ada@example.com', $payment))->render();
        $this->assertStringContainsString('£50.00', $html);
        $this->assertStringContainsString('Cash', $html);
        $this->assertStringContainsString('£150.00', $html);
        $this->assertStringNotContainsString('now paid in full', $html);
    }

    public function test_payment_without_client_email_is_recorded_and_no_receipt_is_prepared(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world(withEmailContact: false);

        $this->recordPayment($admin, $invoice)
            ->assertRedirect()
            ->assertSessionHas('success', 'Payment recorded. No email address is on file for this client, so no receipt email was prepared. Download or print the invoice PDF on this page. It shows the payment.');

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
        $this->assertDatabaseCount('invoice_emails', 0);
        Mail::assertNothingSent();
        $this->assertSame(0, Activity::query()->where('description', 'payment_receipt_prepared')->count());
    }

    public function test_preview_shows_the_receipt_without_sending_it(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();
        $this->recordPayment($admin, $invoice, 50, 'cash')->assertRedirect();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAsUser($admin)
            ->get("/billing/{$invoice->id}/emails/{$log->id}/preview")
            ->assertOk()
            ->assertSee('£50.00', false)
            ->assertSee('Ada Lovelace', false);

        Mail::assertNothingSent();
        $this->assertSame(InvoiceEmail::STATUS_READY_TO_SEND, $log->fresh()->status);
    }
}
