<?php

namespace App\Jobs;

use App\Models\InvoiceEmail;
use App\Services\InvoiceEmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Throwable;

/**
 * Delivers one invoice_emails row. The row id (not the model) is serialised
 * so a retry always re-reads the latest state, and the service records each
 * attempt on the row.
 *
 * Explicitly NOT tenant-aware: this app scopes tenants through TenantContext,
 * not Spatie's current-tenant model, and the row id is an unguessable UUID.
 * Without this marker the package's default "all jobs tenant aware" listener
 * throws before the job can run because no Spatie tenant id is in the payload.
 */
class SendInvoiceEmail implements NotTenantAware, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public string $invoiceEmailId) {}

    public function handle(InvoiceEmailService $service): void
    {
        $email = InvoiceEmail::find($this->invoiceEmailId);

        // Sent mail is finished. A receipt still waiting for a person to
        // click Send, or one they marked "do not send", must not be delivered
        // by this job or by the scheduled queue worker.
        if (! $email || $email->status === InvoiceEmail::STATUS_SENT || ! $email->mayDeliver()) {
            return;
        }

        $sent = $service->attempt($email);
        $email->refresh();

        // Throw so the queue applies the backoff and retries; the final
        // attempt has already been marked failed by the service.
        if (! $sent && $email->mayDeliver() && $email->attempts < $this->tries) {
            throw new RuntimeException('Invoice email delivery failed; retrying.');
        }
    }

    public function failed(?Throwable $e): void
    {
        $email = InvoiceEmail::find($this->invoiceEmailId);

        if (! $email || ! $email->mayDeliver()) {
            return;
        }

        $email->update([
            'status' => InvoiceEmail::STATUS_FAILED,
            'last_error' => Str::limit($e?->getMessage() ?? 'Delivery failed.', 1000),
        ]);
    }
}
