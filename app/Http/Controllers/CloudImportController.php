<?php

namespace App\Http\Controllers;

use App\Exceptions\MicrosoftGraphException;
use App\Models\UserCloudConnection;
use App\Services\CloudImport\CloudImportAccess;
use App\Services\CloudImport\CloudImportService;
use App\Services\CloudImport\MicrosoftCloudGraphService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CloudImportController extends Controller
{
    public function __construct(
        private MicrosoftCloudGraphService $graph,
        private CloudImportService $imports,
        private CloudImportAccess $access,
    ) {}

    public function connect(Request $request): RedirectResponse
    {
        $this->access->abortUnlessCanBrowse($request->user());

        if ($this->graph->demoEnabled()) {
            $connection = $this->graph->connectDemo($request->user());
            activity()->causedBy($request->user())->performedOn($connection)->log('cloud_import_connected');

            return redirect()->route('settings.import.index', ['tab' => 'cloud'])
                ->with('success', 'Dummy Microsoft 365 is connected for local testing.');
        }

        if (! $this->graph->configured()) {
            return redirect()->route('settings.import.index', ['tab' => 'cloud'])
                ->with('error', 'Microsoft 365 credentials are not configured on this server yet.');
        }

        $state = $this->graph->newState();
        $request->session()->put('cloud_import_oauth_state', $state);

        return redirect()->away($this->graph->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->access->abortUnlessCanBrowse($request->user());

        $expected = $request->session()->pull('cloud_import_oauth_state');
        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->route('settings.import.index', ['tab' => 'cloud'])
                ->with('error', 'The Microsoft sign-in could not be verified. Please try connecting again.');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('settings.import.index', ['tab' => 'cloud'])
                ->with('error', 'Microsoft sign-in was cancelled.');
        }

        try {
            $connection = $this->graph->connect($request->user(), (string) $request->query('code'));
        } catch (MicrosoftGraphException $e) {
            return redirect()->route('settings.import.index', ['tab' => 'cloud'])->with('error', $e->getMessage());
        }

        activity()->causedBy($request->user())->performedOn($connection)->log('cloud_import_connected');

        return redirect()->route('settings.import.index', ['tab' => 'cloud'])
            ->with('success', 'Microsoft 365 is connected for OneDrive and SharePoint import.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canUseCloudImport(), 403);

        $connection = UserCloudConnection::query()
            ->where('user_id', $request->user()->id)
            ->where('firm_id', $request->user()->firm_id)
            ->where('provider', 'microsoft')
            ->first();

        if ($connection) {
            activity()->causedBy($request->user())->performedOn($connection)->log('cloud_import_disconnected');
            $connection->delete();
        }

        return redirect()->route('settings.import.index', ['tab' => 'cloud'])
            ->with('success', 'OneDrive / SharePoint has been disconnected.');
    }

    public function browse(Request $request): JsonResponse
    {
        $this->access->abortUnlessCanBrowse($request->user());

        try {
            return response()->json($this->imports->browse($request->user(), $request->all()));
        } catch (MicrosoftGraphException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        $this->access->abortUnlessCanBrowse($request->user());

        $validated = $request->validate([
            'source' => ['nullable', 'in:onedrive,sharepoint'],
            'drive_id' => ['nullable', 'string', 'max:512'],
            'folder_id' => ['nullable', 'string', 'max:512'],
            'item_ids' => ['nullable', 'array', 'max:200'],
            'item_ids.*' => ['string', 'max:512'],
        ]);

        try {
            return response()->json($this->imports->preview($request->user(), $validated));
        } catch (MicrosoftGraphException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function import(Request $request): JsonResponse
    {
        $this->access->abortUnlessCanBrowse($request->user());

        $validated = $request->validate([
            'source' => ['nullable', 'in:onedrive,sharepoint'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'string', 'max:512'],
            'items.*.drive_id' => ['nullable', 'string', 'max:512'],
            'items.*.matter_id' => ['nullable', 'uuid'],
            'items.*.skip' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->imports->import($request->user(), $validated);
        } catch (MicrosoftGraphException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }
}
