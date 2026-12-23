<?php

namespace App\Services;

use App\Jobs\SendInvoiceEmail;
use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Mail\PaymentReceiptMail;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Database-backed outbox for invoice and reminder emails.
 *
 * Every send creates an invoice_emails row first, then a queued job performs
 * the delivery and records the outcome. That gives the UI an honest delivery
 * status, a retry path, and a permanent "last emailed to" history without
 * trusting a mail driver's return value.
 */
class InvoiceEmailService
{
    public const MAX_ATTEMPTS = 3;

    public function queue(
        Invoice $invoice,
        string $type,
        string $email,
        ?string $name = null,
        ?User $user = null,
        ?string $message = null,
        ?Payment $payment = null,
        ?string $status = null,
    ): InvoiceEmail {
        return InvoiceEmail::create([
            'firm_id' => $invoice->firm_id,
            'invoice_id' => $invoice->id,
            'payment_id' => $payment?->id,
            'user_id' => $user?->id,
            'type' => $type,
            'recipient_email' => trim($email),
            'recipient_name' => $name,
            'subject' => $this->subjectFor($type, $invoice),
            'message' => $message,
            'status' => $status ?? InvoiceEmail::STATUS_QUEUED,
            'attempts' => 0,
        ]);
    }

    /**
     * Save a receipt for staff to check. Does not dispatch a job.
     */
    public function prepare(
        Invoice $invoice,
        string $type,
        string $email,
        ?string $name = null,
        ?User $user = null,
        ?Payment $payment = null,
    ): InvoiceEmail {
        return $this->queue(
            $invoice,
            $type,
            $email,
            $name,
            $user,
            null,
            $payment,
            InvoiceEmail::STATUS_READY_TO_SEND,
        );
    }

    public function dispatch(InvoiceEmail $email): void
    {
        SendInvoiceEmail::dispatch($email->id);
    }

    /**
     * Attempt delivery once. Returns true when the mailer accepted the
     * message; failures are recorded on the row instead of thrown so the
     * controller can show a useful message.
     */
    public function attempt(InvoiceEmail $email): bool
    {
        $email->refresh();

        if ($email->status === InvoiceEmail::STATUS_SENT) {
            return true;
        }

        // Ready-to-send and "do not send" receipts are not in the outbox.
        // Refuse them here as well as in the job, so a stray dispatch cannot
        // email a client.
        if (! $email->mayDeliver()) {
            return false;
        }

        $email->increment('attempts');
        $email->refresh();

        try {
            $invoice = $email->invoice()
                ->with(['matter.contacts', 'matter.responsibleUser', 'lineItems', 'firm'])
                ->firstOrFail();

            $firm = $invoice->firm;
            Mail::to($email->recipient_email)->send($this->mailableFor($email, $invoice, $firm));

            $email->update([
                'status' => InvoiceEmail::STATUS_SENT,
                'sent_at' => now(),
                'last_error' => null,
            ]);

            $invoice->increment('emails_sent_count');
            $promote = $email->type === InvoiceEmail::TYPE_INVOICE && $invoice->status === 'approved';
            $invoice->forceFill([
                'last_emailed_at' => now(),
                'last_emailed_to' => $email->recipient_email,
                'sent_at' => $invoice->sent_at ?? now(),
                'sent_by' => $promote ? ($email->user_id ?? $invoice->sent_by) : $invoice->sent_by,
                'status' => $promote ? 'sent' : $invoice->status,
            ])->save();

            activity()->performedOn($invoice)->withProperties([
                'email_id' => $email->id,
                'type' => $email->type,
                'sent_to' => $email->recipient_email,
            ])->log('invoice_emailed');

            if ($promote) {
                $sent = activity()->performedOn($invoice)->withProperties([
                    'email_id' => $email->id,
                    'sent_to' => $email->recipient_email,
                ]);
                if ($email->user) {
                    $sent->causedBy($email->user);
                }
                $sent->log('invoice_sent');
            }

            return true;
        } catch (Throwable $e) {
            $final = $email->attempts >= self::MAX_ATTEMPTS;

            $email->update([
                'status' => $final ? InvoiceEmail::STATUS_FAILED : InvoiceEmail::STATUS_QUEUED,
                'last_error' => Str::limit($e->getMessage(), 1000),
            ]);

            Log::warning('Invoice email delivery failed', [
                'invoice_email_id' => $email->id,
                'invoice_id' => $email->invoice_id,
                'recipient' => $email->recipient_email,
                'attempt' => $email->attempts,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function mailableFor(InvoiceEmail $email, Invoice $invoice, Firm $firm): Mailable
    {
        $name = $email->recipient_name ?: 'Valued Client';

        if ($email->type === InvoiceEmail::TYPE_INVOICE) {
            return new InvoiceMail($invoice, $firm, $name, $email->recipient_email, $email->message);
        }

        if ($email->type === InvoiceEmail::TYPE_PAYMENT_RECEIPT) {
            $payment = $email->payment
                ?: $invoice->payments()->latest('paid_at')->first();

            if (! $payment) {
                throw new \RuntimeException('Payment receipt has no recorded payment to acknowledge.');
            }

            return new PaymentReceiptMail($invoice, $firm, $name, $email->recipient_email, $payment);
        }

        return new InvoiceReminderMail($invoice, $firm, $name, $email->recipient_email, $email->type, $email->message);
    }

    public function subjectFor(string $type, Invoice $invoice): string
    {
        $firmName = $invoice->firm?->name ?? config('app.name');

        return match ($type) {
            InvoiceEmail::TYPE_INVOICE => "Invoice {$invoice->invoice_number} from {$firmName}",
            InvoiceEmail::TYPE_REMINDER_DUE_SOON => "Payment reminder: invoice {$invoice->invoice_number} is due soon",
            InvoiceEmail::TYPE_REMINDER_DUE_TODAY => "Invoice {$invoice->invoice_number} is due today",
            InvoiceEmail::TYPE_REMINDER_OVERDUE_7,
            InvoiceEmail::TYPE_REMINDER_OVERDUE_14,
            InvoiceEmail::TYPE_REMINDER_OVERDUE_30 => "Overdue invoice {$invoice->invoice_number} — payment required",
            InvoiceEmail::TYPE_CHASER_1,
            InvoiceEmail::TYPE_CHASER_2 => "Chaser: invoice {$invoice->invoice_number} is overdue",
            InvoiceEmail::TYPE_PAYMENT_RECEIPT => "Payment received for invoice {$invoice->invoice_number} — thank you",
            default => "Payment reminder: invoice {$invoice->invoice_number}",
        };
    }
}
