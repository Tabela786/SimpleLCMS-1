<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Import\Engine;
use App\Models\ImportBatch;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;

/**
 * The same import rules as the spreadsheet screen, for a program.
 * A token can only import, and only into the firm of the person who created it.
 */
class ImportController extends Controller
{
    public function store(Request $request, string $type, Engine $engine): JsonResponse
    {
        $internal = match ($type) {
            'contacts' => 'contacts',
            'matters' => 'matters',
            'tasks' => 'tasks',
            'time-entries' => 'time_entries',
            'opening-balances' => 'opening_balances',
            default => null,
        };
        abort_unless($internal !== null, 404);

        $user = $request->user();
        $accessToken = $user?->currentAccessToken();
        // A website login is not an import token. Only a real token, still
        // valid and limited to import, is accepted.
        if (! $user || ! $accessToken || $accessToken instanceof TransientToken || ! $user->tokenCan('import')) {
            abort(401, 'Unauthenticated.');
        }
        abort_unless($user->canImportData(), 403);
        if ($internal === 'opening_balances') {
            abort_unless($user->hasPermissionTo('manage_finances'), 403);
        }

        app(TenantContext::class)->set($user->firm_id);

        $max = (int) config('import.max_api_records');
        $data = $request->validate([
            'dry_run' => ['sometimes', 'boolean'],
            'duplicate_mode' => ['sometimes', 'in:skip,update'],
            'records' => ['required', 'array', 'max:'.$max],
            'records.*' => ['array'],
        ]);

        $dryRun = $request->boolean('dry_run');
        $batch = new ImportBatch([
            'firm_id' => $user->firm_id,
            'user_id' => $user->id,
            'type' => $internal,
            'source' => 'api',
            'status' => 'uploaded',
            'duplicate_mode' => $data['duplicate_mode'] ?? 'skip',
            'dry_run' => $dryRun,
        ]);
        $batch->save();

        $engine->run($batch, $dryRun ? 'dry_run' : 'import', array_values($data['records']));
        $batch->refresh();

        return response()->json([
            'batch_id' => $batch->id,
            'dry_run' => (bool) $batch->dry_run,
            'duplicate_mode' => $batch->duplicate_mode,
            'created' => $batch->created_count,
            'updated' => $batch->updated_count,
            'skipped' => $batch->skipped_count,
            'failed' => $batch->failed_count,
            'results' => $batch->rowResults()->orderBy('row_number')->get(['row_number', 'status', 'message'])
                ->map(fn ($row) => [
                    'row' => $row->row_number,
                    'status' => $row->status,
                    'message' => $row->message,
                ])
                ->all(),
        ]);
    }
}
