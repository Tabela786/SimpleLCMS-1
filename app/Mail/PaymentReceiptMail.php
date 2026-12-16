<?php

namespace App\Mail;

use App\Models\Firm;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\InvoicePdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Acknowledgement of a payment recorded against an invoice. Staff prepare
 * this when they record the payment and it is sent only after someone
 * checks it and clicks Send. States the amount received and the balance
 * now outstanding, and carries the current invoice PDF (showing the
 * payment) as an attachment. The wording is unchanged.
 */
class PaymentReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public Firm $firm,
        public string $clientName,
        public string $clientEmail,
        public Payment $payment,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = filled($this->firm->email)
            ? [new Address($this->firm->email, $this->firm->name)]
            : [];

        return new Envelope(
            from: new Address(
                config('mail.from.address'),
                $this->firm->name,
            ),
            replyTo: $replyTo,
            subject: "Payment received for invoice {$this->invoice->invoice_number} — thank you",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payment-receipt',
            with: [
                'invoice' => $this->invoice,
                'firm' => $this->firm,
                'clientName' => $this->clientName,
                'payment' => $this->payment,
                'amountPaid' => (float) $this->invoice->amount_paid,
                'amountOutstanding' => (float) $this->invoice->amount_outstanding,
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
                fn () => InvoicePdf::output($this->invoice, $this->firm),
                "invoice-{$this->invoice->invoice_number}.pdf",
            )->withMime('application/pdf'),
        ];
    }
}
