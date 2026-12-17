<?php

namespace App\Jobs;

use App\Import\Engine;
use App\Models\ImportBatch;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Throwable;

/**
 * Works through an uploaded file in the background. The batch id is enough:
 * the firm is read from the batch and set before any record is written.
 */
class ProcessImportBatch implements NotTenantAware, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public string $batchId,
        public string $mode,
    ) {}

    public function handle(Engine $engine): void
    {
        $batch = ImportBatch::acrossAllFirms()->find($this->batchId);
        if ($batch === null) {
            return;
        }

        app(TenantContext::class)->set($batch->firm_id);

        try {
            $engine->run($batch, $this->mode);
        } catch (Throwable $e) {
            report($e);
            $batch->refresh();
            if (! in_array($batch->status, ['completed', 'validated', 'failed'], true)) {
                $batch->forceFill([
                    'status' => 'failed',
                    'failure_reason' => 'The file could not be read. Check that it is an Excel workbook or a CSV file and try again.',
                    'completed_at' => now(),
                ])->save();
            }
        }
    }
}
