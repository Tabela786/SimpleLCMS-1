<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\ZipFolderImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ZipImportController extends Controller
{
    public function preview(Request $request, ZipFolderImporter $importer): RedirectResponse
    {
        $user = $this->authorise($request);
        $request->validate([
            'file' => ['required', 'file', 'max:51200'],
        ]);

        try {
            $preview = $importer->preview($user, $request->file('file'));
        } catch (\RuntimeException $e) {
            return back()->withErrors(['zip' => $e->getMessage()]);
        }

        return redirect()
            ->route('settings.import.index')
            ->with('zip_preview', $preview)
            ->with('success', 'ZIP preview ready. Nothing has been imported yet.');
    }

    public function confirm(Request $request, ImportBatch $batch, ZipFolderImporter $importer): RedirectResponse
    {
        $user = $this->authorise($request);
        abort_unless($batch->firm_id === $user->firm_id, 404);
        $request->validate(['confirm' => ['accepted']]);

        try {
            $result = $importer->commit($user, $batch);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['zip' => $e->getMessage()]);
        }

        $created = $result['created'];

        return redirect()
            ->route('settings.import.index')
            ->with('success', 'Imported '.$created['clients'].' clients, '.$created['matters'].' matters and '.$created['documents'].' documents from the ZIP. Nothing was emailed.');
    }

    private function authorise(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->canImportData(), 403);

        return $user;
    }
}
