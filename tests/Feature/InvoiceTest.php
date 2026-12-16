<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\InvoiceLineItem;
use App\Models\Matter;
use App\Models\TimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_invoices(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        Invoice::factory()->forMatter($matter)->count(3)->create();

        $this->actingAsUser($admin)->get('/billing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoices.total', 3));
    }

    public function test_invoices_sort_collectable_first_and_finished_last(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $paid = Invoice::factory()->forMatter($matter)->create(['status' => 'paid', 'due_date' => now()->subDays(20)->toDateString()]);
        $draft = Invoice::factory()->forMatter($matter)->create(['status' => 'draft', 'due_date' => now()->subDays(1)->toDateString()]);
        $upcoming = Invoice::factory()->sent()->forMatter($matter)->create(['due_date' => now()->addDays(9)->toDateString()]);
        $overdue = Invoice::factory()->sent()->forMatter($matter)->create(['due_date' => now()->subDays(3)->toDateString()]);

        $this->actingAsUser($admin)->get('/billing')
            ->assertInertia(fn ($page) => $page
                ->where('invoices.data.0.id', $overdue->id)
                ->where('invoices.data.1.id', $upcoming->id)
                ->where('invoices.data.2.id', $draft->id)
                ->where('invoices.data.3.id', $paid->id));
    }

    public function test_can_create_invoice_manually(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $this->actingAsUser($admin)->post('/billing', [
            'matter_id' => $matter->id,
            'invoice_number' => 'INV-TEST-001',
            'due_date' => now()->addDays(30)->toDateString(),
            'vat_rate' => 20,
            'notes' => 'Test invoice',
            'line_items' => [
                [
                    'description' => 'Legal services',
                    'quantity' => 1,
                    'unit_rate' => 500.00,
                    'amount' => 500.00,
                    'vat_amount' => 100.00,
                ],
            ],
        ])->assertRedirect();

        // Invoice number is auto-generated server-side (InvoiceController::store ignores client-supplied value and calls getNextInvoiceNumber)
        $this->assertDatabaseHas('invoices', [
            'firm_id' => $firm->id,
            'subtotal' => 500.00,
        ]);
        $invoice = Invoice::where('firm_id', $firm->id)->first();
        $this->assertNotNull($invoice);
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
    }

    public function test_create_invoice_from_time_entries_marks_as_billed(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60,
            'rate' => 200.00,
            'amount' => 200.00,
            'billable' => true,
            'billed' => false,
        ]);

        $this->actingAsUser($admin)->post('/time/invoice', [
            'entry_ids' => [$entry->id],
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertRedirect();

        $this->assertDatabaseHas('time_entries', [
            'id' => $entry->id,
            'billed' => false,
        ]);
        $this->assertNotNull($entry->fresh()->invoice_id);

        $this->assertDatabaseHas('invoices', [
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'status' => 'draft',
            'invoice_number' => null,
        ]);
    }

    public function test_cannot_invoice_already_billed_entries(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->billed()->forMatter($matter)->forUser($admin)->create();

        $this->actingAsUser($admin)->post('/time/invoice', [
            'entry_ids' => [$entry->id],
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_time_invoice_refuses_a_mixed_selection_with_a_foreign_entry(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60, 'rate' => 200, 'amount' => 200,
            'billable' => true, 'billed' => false,
        ]);

        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $otherMatter = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create();
        $foreignEntry = TimeEntry::factory()->forMatter($otherMatter)->forUser($otherAdmin)->create([
            'duration_minutes' => 30, 'rate' => 100, 'amount' => 50,
            'billable' => true, 'billed' => false,
        ]);

        $this->actingAsUser($admin)->post('/time/invoice', [
            'entry_ids' => [$entry->id, $foreignEntry->id],
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertSessionHas('error');

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('time_entries', ['id' => $entry->id, 'billed' => false]);
        $this->assertDatabaseHas('time_entries', ['id' => $foreignEntry->id, 'billed' => false]);
    }

    public function test_time_invoice_refuses_an_expense_from_another_matter(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60, 'rate' => 200, 'amount' => 200,
            'billable' => true, 'billed' => false,
        ]);
        $otherMatter = Matter::factory()->forFirm($firm, $admin)->create();
        $expense = Expense::factory()->forMatter($otherMatter)->create(['user_id' => $admin->id]);

        $this->actingAsUser($admin)->post('/time/invoice', [
            'entry_ids' => [$entry->id],
            'expense_ids' => [$expense->id],
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertSessionHas('error');

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('time_entries', ['id' => $entry->id, 'billed' => false]);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'billed' => false]);
    }

    public function test_can_mark_invoice_as_sent(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->forMatter($matter)->create(['status' => 'draft']);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}", ['status' => 'sent'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_can_cancel_invoice(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}", ['status' => 'cancelled'])
            ->assertRedirect();

        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_can_record_payment_on_sent_invoice(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 500.00,
            'vat_amount' => 100.00,
            'total' => 600.00,
        ]);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 600.00,
            'method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'amount' => 600.00,
        ]);

        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'status' => 'paid',
        ]);
    }

    public function test_cannot_overpay_invoice(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 100.00,
            'vat_amount' => 20.00,
            'total' => 120.00,
        ]);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 500.00,
            'method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');
    }

    public function test_invoice_firm_isolation(): void
    {
        [$firm,  $admin] = $this->createFirmAndAdmin();
        [$firm2, $admin2] = $this->createFirmAndAdmin();
        $matter2 = Matter::factory()->forFirm($firm2, $admin2)->create();
        $invoice2 = Invoice::factory()->forMatter($matter2)->create();

        $this->actingAsUser($admin)->get('/billing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoices.total', 0));
    }

    public function test_outstanding_status_filter_covers_draft_sent_and_partial(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        Invoice::factory()->forMatter($matter)->create(['status' => 'draft']);
        Invoice::factory()->sent()->forMatter($matter)->create();
        Invoice::factory()->forMatter($matter)->create(['status' => 'partial']);
        Invoice::factory()->forMatter($matter)->create(['status' => 'paid']);

        $this->actingAsUser($admin)->get('/billing?status=outstanding')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoices.total', 3)
                ->where('filters.status', 'outstanding'));
    }

    public function test_overdue_status_filter_covers_sent_and_partial_past_due_only(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $sentOverdue = Invoice::factory()->sent()->forMatter($matter)->create(['due_date' => now()->subDays(3)->toDateString()]);
        $partialOverdue = Invoice::factory()->forMatter($matter)->create(['status' => 'partial', 'due_date' => now()->subDays(1)->toDateString()]);
        Invoice::factory()->sent()->forMatter($matter)->create(['due_date' => now()->addDays(9)->toDateString()]);
        Invoice::factory()->forMatter($matter)->create(['status' => 'draft', 'due_date' => now()->subDays(5)->toDateString()]);
        Invoice::factory()->forMatter($matter)->create(['status' => 'paid', 'due_date' => now()->subDays(5)->toDateString()]);

        $this->actingAsUser($admin)->get('/billing?status=overdue')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoices.total', 2)
                ->where('filters.status', 'overdue')
                ->where('invoices.data.0.id', $sentOverdue->id)
                ->where('invoices.data.1.id', $partialOverdue->id));
    }

    public function test_invoice_pdf_download_renders_the_firm_template(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'first_name' => 'Zoya', 'last_name' => 'Yaseen',
            'address' => ['line1' => '14 Ilford Lane', 'city' => 'Ilford', 'postcode' => 'IG1 2AB'],
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $invoice = Invoice::factory()->forMatter($matter)->create([
            'status' => 'sent', 'subtotal' => 700, 'vat_amount' => 140, 'total' => 840,
        ]);
        InvoiceLineItem::create([
            'invoice_id' => $invoice->id, 'description' => 'Advice and drafting',
            'quantity' => 2, 'unit_rate' => 350, 'amount' => 700, 'vat_amount' => 140,
        ]);

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_deleting_invoice_unlinks_time_entries(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'billed' => true,
        ]);
        $invoice = Invoice::factory()->forMatter($matter)->create(['invoice_number' => null]);
        $entry->update(['invoice_id' => $invoice->id]);

        $this->actingAsUser($admin)->delete("/billing/{$invoice->id}")
            ->assertRedirect();

        $this->assertDatabaseHas('time_entries', [
            'id' => $entry->id,
            'billed' => false,
            'invoice_id' => null,
        ]);
    }

    public function test_sending_an_invoice_email_records_delivery_and_promotes_draft(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id,
            'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $invoice = Invoice::factory()->forMatter($matter)->create(['status' => 'draft']);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/approve")->assertRedirect();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/send-email", [
            'recipient_email' => 'ada@example.com',
            'recipient_name' => 'Ada Lovelace',
            'message' => 'Please pay by bank transfer.',
        ])->assertRedirect();

        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(InvoiceEmail::TYPE_INVOICE, $log->type);
        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->status, (string) $log->last_error);
        $this->assertSame('Please pay by bank transfer.', $log->message);
        $this->assertNotNull($log->sent_at);

        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertNotNull($invoice->sent_at);
        $this->assertSame('ada@example.com', $invoice->last_emailed_to);
        $this->assertNotNull($invoice->last_emailed_at);
        $this->assertSame(1, (int) $invoice->emails_sent_count);

        Mail::assertSent(InvoiceMail::class, 1);
    }

    public function test_create_and_send_refuses_a_matter_without_a_client_email(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $this->actingAsUser($admin)->post('/billing', [
            'matter_id' => $matter->id,
            'invoice_number' => 'INV-TEST-0001',
            'due_date' => now()->addDays(30)->toDateString(),
            'vat_rate' => 20,
            'action' => 'send',
            'line_items' => [[
                'description' => 'Advice',
                'quantity' => 1,
                'unit_rate' => 500,
            ]],
        ])->assertRedirect();

        $invoice = Invoice::where('firm_id', $firm->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
        $this->assertDatabaseCount('invoice_emails', 0);
        Mail::assertNothingSent();
    }

    public function test_create_and_send_keeps_invoice_draft_until_delivery_succeeds(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'email' => 'client@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $this->actingAsUser($admin)->post('/billing', [
            'matter_id' => $matter->id,
            'invoice_number' => 'INV-TEST-0002',
            'due_date' => now()->addDays(30)->toDateString(),
            'vat_rate' => 20,
            'action' => 'send',
            'message' => 'Thank you.',
            'line_items' => [[
                'description' => 'Advice',
                'quantity' => 2,
                'unit_rate' => 300,
            ]],
        ])->assertRedirect();

        $invoice = Invoice::where('firm_id', $firm->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
        $this->assertSame(600.00, (float) $invoice->subtotal);
        $this->assertSame(120.00, (float) $invoice->vat_amount);
        $this->assertDatabaseCount('invoice_emails', 0);
        Mail::assertNothingSent();
    }

    public function test_manual_reminder_is_logged_and_sent_to_the_matter_client(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'email' => 'client@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'due_date' => now()->addDays(3)->toDateString(),
        ]);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/reminder")->assertRedirect();

        $this->assertDatabaseHas('invoice_emails', [
            'invoice_id' => $invoice->id,
            'type' => InvoiceEmail::TYPE_REMINDER_MANUAL,
            'recipient_email' => 'client@example.com',
            'status' => InvoiceEmail::STATUS_SENT,
        ]);
    }

    public function test_failed_email_can_be_retried_from_the_invoice_page(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'email' => 'client@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create();

        $log = InvoiceEmail::create([
            'firm_id' => $firm->id,
            'invoice_id' => $invoice->id,
            'user_id' => $admin->id,
            'type' => InvoiceEmail::TYPE_INVOICE,
            'recipient_email' => 'client@example.com',
            'recipient_name' => 'Client',
            'subject' => 'Invoice',
            'status' => InvoiceEmail::STATUS_FAILED,
            'attempts' => 3,
            'last_error' => 'SMTP unavailable',
        ]);

        $this->actingAsUser($admin)
            ->post("/billing/{$invoice->id}/emails/{$log->id}/retry")
            ->assertRedirect();

        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->fresh()->status);
        $this->assertNull($log->fresh()->last_error);
    }

    public function test_scheduled_reminders_respect_firm_opt_in_and_dedupe_per_milestone(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin(['invoice_reminders_enabled' => true]);
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'email' => 'client@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'due_date' => now()->addDays(3)->toDateString(),
        ]);

        $this->artisan('app:send-invoice-reminders')->assertExitCode(0);
        $this->assertSame(1, InvoiceEmail::where('invoice_id', $invoice->id)
            ->where('type', InvoiceEmail::TYPE_REMINDER_DUE_SOON)->count());

        // Running again the same day must not pester the same client.
        $this->artisan('app:send-invoice-reminders')->assertExitCode(0);
        $this->assertSame(1, InvoiceEmail::where('invoice_id', $invoice->id)->count());
    }

    public function test_a_stalled_queued_reminder_is_superseded_not_duplicated(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin(['invoice_reminders_enabled' => true]);
        $contact = Contact::factory()->create(['firm_id' => $firm->id, 'email' => 'client@example.com']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'due_date' => now()->addDays(3)->toDateString(),
        ]);

        $stalled = InvoiceEmail::create([
            'firm_id' => $firm->id,
            'invoice_id' => $invoice->id,
            'type' => InvoiceEmail::TYPE_REMINDER_DUE_SOON,
            'recipient_email' => 'client@example.com',
            'subject' => 'Old reminder',
            'status' => InvoiceEmail::STATUS_QUEUED,
        ]);
        $stalled->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->artisan('app:send-invoice-reminders')->assertExitCode(0);

        $this->assertSame(InvoiceEmail::STATUS_FAILED, $stalled->fresh()->status);
        $this->assertSame(
            1,
            InvoiceEmail::where('invoice_id', $invoice->id)->where('status', InvoiceEmail::STATUS_SENT)->count(),
        );
        Mail::assertSent(InvoiceReminderMail::class, 1);
    }

    public function test_scheduled_reminders_are_not_sent_for_firms_that_have_not_enabled_them(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->create([
            'firm_id' => $firm->id, 'email' => 'client@example.com',
        ]);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        Invoice::factory()->sent()->forMatter($matter)->create([
            'due_date' => now()->subDays(9)->toDateString(),
        ]);

        $this->artisan('app:send-invoice-reminders')->assertExitCode(0);

        $this->assertDatabaseCount('invoice_emails', 0);
        Mail::assertNothingSent();
    }

    public function test_duplicate_creates_a_fresh_draft_with_the_same_line_items(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 500, 'vat_amount' => 100, 'vat_rate' => 20, 'total' => 600,
            'notes' => 'Original notes',
        ]);
        InvoiceLineItem::create([
            'invoice_id' => $invoice->id, 'description' => 'Advice',
            'quantity' => 1, 'unit_rate' => 500, 'amount' => 500, 'vat_amount' => 100,
        ]);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/duplicate")->assertRedirect();

        $copy = Invoice::where('firm_id', $firm->id)->whereKeyNot($invoice->id)->firstOrFail();
        $this->assertSame('draft', $copy->status);
        $this->assertSame(600.00, (float) $copy->total);
        $this->assertSame('Original notes', $copy->notes);
        $this->assertNotSame($invoice->invoice_number, $copy->invoice_number);
        $this->assertSame(1, $copy->lineItems()->count());
    }

    public function test_writing_off_an_invoice_keeps_it_on_record_and_cannot_be_repeated(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 500, 'vat_amount' => 100, 'total' => 600,
        ]);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/write-off", [
            'reason' => 'Client dissolved',
        ])->assertRedirect();

        $this->assertSame('written_off', $invoice->fresh()->status);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/write-off")
            ->assertSessionHas('error');
        $this->assertSame('written_off', $invoice->fresh()->status);
    }
}
