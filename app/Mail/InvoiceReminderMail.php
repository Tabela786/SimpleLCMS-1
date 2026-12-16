<?php

namespace App\Mail;

use App\Models\Firm;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Support\InvoicePdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Payment reminder email. One class covers the manual "Send reminder" action
 * and every scheduled milestone so the wording, bank details and attached
 * PDF stay consistent.
 */
class InvoiceReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public Firm $firm,
        public string $clientName,
        public string $clientEmail,
        public string $kind = InvoiceEmail::TYPE_REMINDER_MANUAL,
        public ?string $clientMessage = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = filled($this->firm->email)
            ? [new Address($this->firm->email, $this->firm->name)]
            : [];

        $subject = match ($this->kind) {
            InvoiceEmail::TYPE_REMINDER_DUE_SOON => "Payment reminder: invoice {$this->invoice->invoice_number} is due soon",
            InvoiceEmail::TYPE_REMINDER_DUE_TODAY => "Invoice {$this->invoice->invoice_number} is due today",
            InvoiceEmail::TYPE_REMINDER_OVERDUE_7,
            InvoiceEmail::TYPE_REMINDER_OVERDUE_14,
            InvoiceEmail::TYPE_REMINDER_OVERDUE_30 => "Overdue invoice {$this->invoice->invoice_number} — payment required",
            InvoiceEmail::TYPE_CHASER_1,
            InvoiceEmail::TYPE_CHASER_2 => "Chaser: invoice {$this->invoice->invoice_number} is overdue",
            default => "Payment reminder: invoice {$this->invoice->invoice_number}",
        };

        return new Envelope(
            from: new Address(
                $this->firm->invoiceSendingAddress(),
                $this->firm->name,
            ),
            replyTo: $replyTo,
            subject: $subject,
        );
    }

    public function content(): Content
    {
        $bankDetails = [
            'bank_name' => $this->firm->bank_name,
            'bank_account_name' => $this->firm->bank_account_name,
            'bank_sort_code' => $this->firm->bank_sort_code,
            'bank_account_number' => $this->firm->bank_account_number,
            'bank_iban' => $this->firm->bank_iban,
            'bank_swift_code' => $this->firm->bank_swift_code,
            'payment_instructions' => $this->firm->payment_instructions,
        ];

        $dueDate = $this->invoice->due_date;
        $daysOverdue = $dueDate && $dueDate->isBefore(today())
            ? (int) $dueDate->diffInDays(today())
            : 0;

        return new Content(
            view: 'emails.invoice-reminder',
            with: [
                'invoice' => $this->invoice,
                'firm' => $this->firm,
                'clientName' => $this->clientName,
                'bankDetails' => $bankDetails,
                'customMessage' => $this->clientMessage,
                'kind' => $this->kind,
                'amountPaid' => (float) $this->invoice->amount_paid,
                'amountOutstanding' => (float) $this->invoice->amount_outstanding,
                'daysOverdue' => $daysOverdue,
                'isOverdue' => $daysOverdue > 0,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(
                fn () => InvoicePdf::output($this->invoice, $this->firm, $this->clientMessage),
                "invoice-{$this->invoice->invoice_number}.pdf",
            )->withMime('application/pdf'),
        ];
    }
}
