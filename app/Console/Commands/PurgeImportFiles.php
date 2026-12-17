<?php

namespace App\Console\Commands;

use App\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PurgeImportFiles extends Command
{
    protected $signature = 'app:purge-import-files';

    protected $description = 'Delete import files that have passed their retention date';

    public function handle(): int
    {
        ImportBatch::acrossAllFirms()
            ->whereNotNull('stored_path')
            ->whereNotNull('file_delete_after')
            ->where('file_delete_after', '<=', now())
            ->orderBy('id')
            ->each(function (ImportBatch $batch): void {
                $prefix = 'imports/'.$batch->firm_id.'/';
                if (is_string($batch->stored_path) && str_starts_with($batch->stored_path, $prefix)) {
                    Storage::disk('local')->delete($batch->stored_path);
                }
                $batch->forceFill(['stored_path' => null])->save();
            });

        return self::SUCCESS;
    }
}
