<?php

namespace App\Http\Controllers;

use App\Import\Schema;
use App\Import\Spreadsheet;
use App\Import\UndoImport;
use App\Jobs\ProcessImportBatch;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Spreadsheet import for a firm admin. Every batch is confined to the
 * signed-in user's firm. Uploaded files stay on the private disk.
 */
class DataImportController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->page($request, null);
    }

    public function show(Request $request, ImportBatch $batch): Response
    {
        return $this->page($request, $batch);
    }

    public function guide(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user && ($user->canImportData() || $user->canManageFirmApiKeys()), 403);

        $tokens = $user->tokens()
            ->latest('id')
            ->get()
            ->filter(fn ($token) => in_array('import', $token->abilities ?? [], true))
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'created_at_display' => $token->created_at?->timezone('Europe/London')->format('d.m.Y H:i'),
                'last_used_at_display' => $token->last_used_at?->timezone('Europe/London')->format('d.m.Y H:i'),
            ])
            ->values();

        $apiKeys = \App\Models\FirmApiKey::where('firm_id', $user->firm_id)
            ->latest('created_at')
            ->get()
            ->map(fn ($key) => [
                'id' => $key->id,
                'name' => $key->name,
                'prefix' => $key->key_prefix,
                'created_at_display' => $key->created_at?->timezone('Europe/London')->format('d.m.Y H:i'),
                'last_used_at_display' => $key->last_used_at?->timezone('Europe/London')->format('d.m.Y H:i'),
                'revoked' => $key->revoked_at !== null,
                'revoked_at_display' => $key->revoked_at?->timezone('Europe/London')->format('d.m.Y H:i'),
            ]);

        return Inertia::render('Settings/ImportGuide', [
            'tokens' => $tokens,
            'newToken' => session('import_token'),
            'apiKeys' => $apiKeys,
            'newApiKey' => session('firm_api_key'),
            'canManageApiKeys' => $user->canManageFirmApiKeys(),
            'canImportTokens' => $user->canImportData(),
            'baseUrl' => rtrim(config('app.url'), '/'),
            'canOpeningBalances' => $user->hasPermissionTo('manage_finances'),
        ]);
    }

    public function template(Request $request, string $type): BinaryFileResponse
    {
        abort_unless(Schema::isType($type), 404);
        $this->authorise($request, $type === 'opening_balances');
        $format = $request->query('format', 'xlsx');
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 404);

        $path = Spreadsheet::writeTemplate($type, $format);
        $name = match ($type) {
            'contacts' => 'clients',
            'time_entries' => 'time-entries',
            'opening_balances' => 'opening-balances',
            default => $type,
        };

        return response()->download($path, $name.'-template.'.$format)->deleteFileAfterSend(true);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->authorise($request);
        $validated = $request->validate([
            'type' => ['required', Rule::in(Schema::TYPES)],
            'duplicate_mode' => ['required', Rule::in(['skip', 'update'])],
            'file' => ['required', 'file', 'max:32768'],
        ]);
        if ($validated['type'] === 'opening_balances') {
            $this->authorise($request, true);
        }

        $extension = strtolower($request->file('file')->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            return back()->withErrors(['file' => 'Upload an Excel file (.xlsx) or a CSV file.']);
        }

        $batch = new ImportBatch([
            'firm_id' => $user->firm_id,
            'user_id' => $user->id,
            'type' => $validated['type'],
            'source' => 'spreadsheet',
            'original_filename' => basename(str_replace('\\', '/', $request->file('file')->getClientOriginalName())),
            'status' => 'uploaded',
            'duplicate_mode' => $validated['duplicate_mode'],
            'file_delete_after' => now()->addDays((int) config('import.retention_days')),
        ]);
        $batch->save();

        $path = $request->file('file')->storeAs(
            'imports/'.$user->firm_id.'/'.$batch->id,
            'source.'.$extension,
            'local',
        );

        try {
            $headers = Spreadsheet::headers(Storage::disk('local')->path($path));
        } catch (Throwable $e) {
            report($e);
            Storage::disk('local')->delete($path);
            $batch->delete();

            return back()->withErrors(['file' => 'That file could not be read. Check that it is an Excel workbook or a CSV file.']);
        }

        if ($headers === []) {
            Storage::disk('local')->delete($path);
            $batch->delete();

            return back()->withErrors(['file' => 'The file needs a header row.']);
        }

        $batch->forceFill([
            'stored_path' => $path,
            'headers' => $headers,
            'column_map' => Schema::suggestMap($validated['type'], $headers),
        ])->save();

        activity('import')
            ->causedBy($user)
            ->performedOn($batch)
            ->withProperties(['file' => $batch->original_filename, 'type' => $batch->type])
            ->log('Uploaded a data import file');

        return redirect()->route('settings.import.show', $batch);
    }

    public function updateMap(Request $request, ImportBatch $batch): RedirectResponse
    {
        $this->authorise($request, $batch->type === 'opening_balances');
        $this->owns($request, $batch);
        abort_if($batch->isRunning(), 409, 'This import is already running.');

        $fields = array_keys(Schema::fields($batch->type));
        $validated = $request->validate([
            'duplicate_mode' => ['required', Rule::in(['skip', 'update'])],
            'column_map' => ['required', 'array'],
            'column_map.*' => ['nullable', 'string', Rule::in([...$fields, 'ignore'])],
        ]);

        $batch->forceFill([
            'duplicate_mode' => $validated['duplicate_mode'],
            'column_map' => $validated['column_map'],
            'status' => 'uploaded',
        ])->save();

        return back();
    }

    public function check(Request $request, ImportBatch $batch): RedirectResponse
    {
        $this->authorise($request, $batch->type === 'opening_balances');
        $this->owns($request, $batch);
        abort_if($batch->isRunning(), 409, 'This import is already running.');

        ProcessImportBatch::dispatch($batch->id, 'validate');

        return redirect()->route('settings.import.show', $batch);
    }

    public function run(Request $request, ImportBatch $batch): RedirectResponse
    {
        $this->authorise($request, $batch->type === 'opening_balances');
        $this->owns($request, $batch);
        abort_if($batch->isRunning(), 409, 'This import is already running.');

        $dryRun = $request->boolean('dry_run');
        if (! $dryRun) {
            $request->validate(['confirm' => ['accepted']]);
            if ($batch->status === 'completed' && ! $batch->dry_run && $batch->undone_at === null) {
                return back()->with('error', 'This file has already been imported. Undo it first if you need to bring it in again.');
            }
        }

        ProcessImportBatch::dispatch($batch->id, $dryRun ? 'dry_run' : 'import');

        return redirect()
            ->route('settings.import.show', $batch)
            ->with('success', $dryRun
                ? 'Test run finished. Nothing was saved.'
                : 'Import finished.');
    }

    public function undo(Request $request, ImportBatch $batch, UndoImport $undo): RedirectResponse
    {
        $this->authorise($request, $batch->type === 'opening_balances');
        $this->owns($request, $batch);

        try {
            $result = $undo->undo($batch, $request->user());
        } catch (\RuntimeException) {
            return back()->with('error', 'This import cannot be undone.');
        }

        $message = $result['removed'].' '.($result['removed'] === 1 ? 'record was' : 'records were').' removed.';
        if ($result['kept'] !== []) {
            $message .= ' '.count($result['kept']).' could not be removed because they have been changed or used since.';
        }

        return back()->with('success', $message);
    }

    public function status(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorise($request);
        $this->owns($request, $batch);

        return response()->json($this->present($batch, true));
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $user = $this->authorise($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $issued = $user->createToken($validated['name'], ['import']);

        activity('import')
            ->causedBy($user)
            ->withProperties(['name' => $validated['name']])
            ->log('Created an import API token');

        return redirect()
            ->route('settings.import.guide')
            ->with('import_token', $issued->plainTextToken);
    }

    public function destroyToken(Request $request, int $token): RedirectResponse
    {
        $user = $this->authorise($request);
        $accessToken = $user->tokens()->whereKey($token)->firstOrFail();
        abort_unless(in_array('import', $accessToken->abilities ?? [], true), 404);
        $accessToken->delete();

        activity('import')
            ->causedBy($user)
            ->withProperties(['name' => $accessToken->name])
            ->log('Revoked an import API token');

        return redirect()
            ->route('settings.import.guide')
            ->with('success', 'The token has been revoked. It can no longer be used.');
    }

    public function storeApiKey(Request $request, \App\Services\FirmApiKeyService $keys): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->canManageFirmApiKeys(), 403);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $issued = $keys->issue($user, $validated['name']);

        return redirect()
            ->route('settings.import.guide')
            ->with('firm_api_key', $issued['plain']);
    }

    public function destroyApiKey(Request $request, \App\Models\FirmApiKey $firmApiKey, \App\Services\FirmApiKeyService $keys): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->canManageFirmApiKeys(), 403);
        abort_unless($firmApiKey->firm_id === $user->firm_id, 404);
        $keys->revoke($firmApiKey, $user);

        return redirect()
            ->route('settings.import.guide')
            ->with('success', 'The API key has been revoked. It can no longer be used.');
    }

    private function page(Request $request, ?ImportBatch $batch): Response
    {
        $user = $request->user();
        abort_unless($user && $user->canOpenImportData(), 403);
        if ($batch) {
            abort_unless($user->canImportData(), 403);
            $this->owns($request, $batch);
        }

        $types = [];
        foreach (Schema::TYPES as $type) {
            $types[] = [
                'key' => $type,
                'label' => Schema::label($type),
                'summary' => Schema::summary($type),
                'opening_balance' => $type === 'opening_balances',
            ];
        }

        $batches = ImportBatch::where('firm_id', $user->firm_id)
            ->with('user:id,full_name')
            ->latest('created_at')
            ->limit(30)
            ->get()
            ->map(fn (ImportBatch $item) => $this->present($item, false));

        return Inertia::render('Settings/Import', [
            'types' => $types,
            'batch' => $batch ? $this->present($batch, true) : null,
            'batches' => $batches,
            'canOpeningBalances' => $user->hasPermissionTo('manage_finances'),
            'zipPreview' => session('zip_preview'),
            'canSpreadsheetImport' => $user->canImportData(),
            'cloudImport' => $this->cloudImportProps($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ImportBatch $batch, bool $detail): array
    {
        $batch->loadMissing('user:id,full_name');
        $fields = [];
        if (Schema::isType($batch->type)) {
            foreach (Schema::fields($batch->type) as $key => $field) {
                $fields[] = [
                    'key' => $key,
                    'label' => $field['label'],
                    'hint' => $field['hint'],
                    'required' => $this->fieldIsRequired($batch->type, $key),
                ];
            }
        }

        $payload = [
            'id' => $batch->id,
            'type' => $batch->type,
            'type_label' => Schema::label($batch->type),
            'source' => $batch->source,
            'status' => $batch->status,
            'status_label' => $this->statusLabel($batch),
            'duplicate_mode' => $batch->duplicate_mode,
            'dry_run' => (bool) $batch->dry_run,
            'original_filename' => $batch->original_filename,
            'total_rows' => $batch->total_rows,
            'processed_rows' => $batch->processed_rows,
            'created_count' => $batch->created_count,
            'updated_count' => $batch->updated_count,
            'skipped_count' => $batch->skipped_count,
            'failed_count' => $batch->failed_count,
            'failure_reason' => $batch->failure_reason,
            'headers' => $batch->headers ?? [],
            'column_map' => $batch->column_map ?? [],
            'fields' => $fields,
            'created_at_display' => $batch->created_at?->timezone('Europe/London')->format('d.m.Y H:i'),
            'user_name' => $batch->user?->full_name,
            'undone_at_display' => $batch->undone_at?->timezone('Europe/London')->format('d.m.Y H:i'),
            'undo_notes' => $batch->undo_notes ?? [],
            'file_delete_after_display' => $batch->file_delete_after?->timezone('Europe/London')->format('d.m.Y'),
            'can_undo' => $batch->status === 'completed' && ! $batch->dry_run && $batch->undone_at === null && $batch->created_count > 0,
            'saved' => $batch->status === 'completed' && ! $batch->dry_run,
        ];

        if (! $detail) {
            return $payload;
        }

        $limit = (int) config('import.error_list_limit');
        $errors = $batch->rowResults()->where('status', 'failed')->orderBy('row_number')->limit($limit)->get(['row_number', 'message']);
        $skipped = $batch->rowResults()->where('status', 'skipped')->orderBy('row_number')->limit($limit)->get(['row_number', 'message']);
        $preview = $batch->rowResults()->whereIn('status', ['preview', 'created', 'updated'])->orderBy('row_number')->limit((int) config('import.preview_rows'))->get(['row_number', 'status', 'message']);

        $payload['errors'] = $errors;
        $payload['errors_truncated'] = $batch->failed_count > $errors->count();
        $payload['skipped'] = $skipped;
        $payload['skipped_truncated'] = $batch->skipped_count > $skipped->count();
        $payload['preview'] = $preview;

        return $payload;
    }

    private function fieldIsRequired(string $type, string $key): bool
    {
        foreach (Schema::requirements($type) as $group) {
            if ($group === [$key]) {
                return true;
            }
        }

        return false;
    }

    private function statusLabel(ImportBatch $batch): string
    {
        return match ($batch->status) {
            'uploaded' => 'Waiting for the columns to be matched',
            'validating' => 'Checking the file',
            'validated' => 'Checked',
            'importing' => 'Importing',
            'completed' => $batch->undone_at
                ? 'Undone'
                : ($batch->dry_run ? 'Test run finished — nothing was saved' : 'Imported'),
            'failed' => 'Could not continue',
            default => $batch->status,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cloudImportProps(User $user): array
    {
        $graph = app(\App\Services\CloudImport\MicrosoftCloudGraphService::class);
        $connection = app(\App\Services\CloudImport\CloudImportService::class)->connectionFor($user);

        return [
            'enabled' => (bool) $user->firm?->cloud_import_enabled,
            'configured' => $graph->configured() || $graph->demoEnabled(),
            'demo' => $graph->demoEnabled(),
            'callback_url' => $graph->callbackUrl(),
            'scopes' => ['Files.Read', 'Sites.Read.All'],
            'connection' => $connection?->present(),
            'can_use' => $user->canUseCloudImport(),
        ];
    }

    private function authorise(Request $request, bool $opening = false): User
    {
        $user = $request->user();
        abort_unless($user && $user->canImportData(), 403);
        if ($opening) {
            abort_unless($user->hasPermissionTo('manage_finances'), 403);
        }

        return $user;
    }

    private function owns(Request $request, ImportBatch $batch): void
    {
        abort_unless($batch->firm_id === $request->user()->firm_id, 404);
    }
}
