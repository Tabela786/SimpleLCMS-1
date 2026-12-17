<?php

namespace App\Mail;

use App\Models\Firm;
use App\Models\Invoice;
use App\Support\InvoicePdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public Firm $firm,
        public string $clientName,
        public string $clientEmail,
        public ?string $clientMessage = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = filled($this->firm->email)
            ? [new Address($this->firm->email, $this->firm->name)]
            : [];

        return new Envelope(
            from: new Address(
                $this->firm->invoiceSendingAddress(),
                $this->firm->name,
            ),
            replyTo: $replyTo,
            subject: "Invoice {$this->invoice->invoice_number} from {$this->firm->name}",
        );
    }

    public function content(): Content
    {
        $lineItems = $this->invoice->lineItems;
        $bankDetails = [
            'bank_name' => $this->firm->bank_name,
            'bank_account_name' => $this->firm->bank_account_name,
            'bank_sort_code' => $this->firm->bank_sort_code,
            'bank_account_number' => $this->firm->bank_account_number,
            'bank_iban' => $this->firm->bank_iban,
            'bank_swift_code' => $this->firm->bank_swift_code,
            'payment_instructions' => $this->firm->payment_instructions,
        ];

        return new Content(
            view: 'emails.invoice',
            with: [
                'invoice' => $this->invoice,
                'firm' => $this->firm,
                'clientName' => $this->clientName,
                'lineItems' => $lineItems,
                'bankDetails' => $bankDetails,
                'customMessage' => $this->clientMessage,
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
                fn () => InvoicePdf::output($this->invoice, $this->firm, $this->clientMessage),
                "invoice-{$this->invoice->invoice_number}.pdf",
            )->withMime('application/pdf'),
        ];
    }
}
