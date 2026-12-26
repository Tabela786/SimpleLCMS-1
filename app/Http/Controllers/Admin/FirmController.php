<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateFirmRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FirmController extends Controller
{
    public function logo(Request $request): StreamedResponse
    {
        $firm = $request->user()?->firm;
        abort_unless($firm && filled($firm->logo_path), 404);
        abort_unless(Str::startsWith($firm->logo_path, 'firm-logos/'.$firm->id.'/'), 404);
        abort_unless(Storage::disk('public')->exists($firm->logo_path), 404);

        return Storage::disk('public')->response($firm->logo_path);
    }

    public function setup(Request $request): Response
    {
        return Inertia::render('Admin/FirmSetup', [
            'firm' => $request->user()->firm,
            'isSuperAdmin' => $request->user()->hasRole('super_admin'),
            'matterReferenceFormats' => \App\Services\MatterReferenceGenerator::options($request->user()->firm),
        ]);
    }

    public function update(UpdateFirmRequest $request): RedirectResponse
    {
        $firm = $request->user()->firm;

        $this->authorize('update', $firm);

        $validated = $request->validated();
        $logo = $validated['logo'] ?? null;
        $removeLogo = (bool) ($validated['remove_logo'] ?? false);
        unset($validated['logo'], $validated['remove_logo']);

        if (array_key_exists('allow_client_payment_self_approval', $validated)) {
            $settings = $firm->settings ?? [];
            $settings['allow_client_payment_self_approval'] = $request->boolean('allow_client_payment_self_approval');
            $validated['settings'] = $settings;
            unset($validated['allow_client_payment_self_approval']);
        }

        if ($logo instanceof UploadedFile) {
            $path = $logo->store("firm-logos/{$firm->id}", 'public');
            $this->deleteFirmLogoFile($firm->logo_path);
            $validated['logo_path'] = $path;
        } elseif ($removeLogo) {
            $this->deleteFirmLogoFile($firm->logo_path);
            $validated['logo_path'] = null;
        }

        $firm->update($validated);

        activity()->causedBy($request->user())->performedOn($firm)->log('firm_updated');

        return back()->with('success', 'Firm settings updated successfully.');
    }

    /**
     * Only files this controller stored (firm-logos/…) are ever deleted;
     * legacy absolute/http paths are left untouched on disk.
     */
    private function deleteFirmLogoFile(?string $path): void
    {
        if ($path && Str::startsWith($path, 'firm-logos/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
