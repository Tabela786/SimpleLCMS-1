<?php

namespace App\Http\Controllers;

use App\Models\LetterTemplate;
use App\Support\Letters\LetterCatalogue;
use App\Support\Letters\LetterDocx;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LetterTemplateController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $invoiceUpload = $request->input('kind') === 'invoice';
        if ($invoiceUpload) {
            $this->authorizeInvoiceManage($request);
        } else {
            $this->authorizeManage($request);
        }

        $validated = $request->validate([
            'kind' => ['required', Rule::in([...array_keys(LetterCatalogue::KINDS), 'invoice'])],
            'matter_type' => ['required', Rule::in($invoiceUpload ? ['default'] : array_keys(LetterCatalogue::MATTER_TYPES))],
            'file' => ['required', 'file', 'max:10240'],
        ]);

        LetterDocx::assertValidUpload($request->file('file'));

        $user = $request->user();
        $firmId = $user->firm_id;
        $file = $request->file('file');
        $relative = 'letter-templates/'.$firmId.'/'.Str::uuid().'.docx';
        Storage::disk('local')->put($relative, file_get_contents($file->getRealPath()) ?: '');

        $existing = LetterTemplate::where('firm_id', $firmId)
            ->where('kind', $validated['kind'])
            ->where('matter_type', $validated['matter_type'])
            ->first();

        $previousPath = $existing?->storage_path;

        $template = LetterTemplate::updateOrCreate(
            [
                'firm_id' => $firmId,
                'kind' => $validated['kind'],
                'matter_type' => $validated['matter_type'],
            ],
            [
                'original_name' => LetterDocx::safeDownloadName($file->getClientOriginalName() ?: 'template.docx'),
                'storage_path' => $relative,
                'mime_type' => LetterDocx::MIME,
                'size_bytes' => $file->getSize(),
                'uploaded_by_id' => $user->id,
            ],
        );

        if ($previousPath && $previousPath !== $relative) {
            Storage::disk('local')->delete($previousPath);
        }

        activity()
            ->causedBy($user)
            ->performedOn($template)
            ->withProperties([
                'kind' => $template->kind,
                'matter_type' => $template->matter_type,
            ])
            ->log($existing ? 'letter_template_replaced' : 'letter_template_uploaded');

        return back()->with('success', $invoiceUpload
            ? 'Invoice template saved. Download Word on an invoice will use this file. The PDF invoice is unchanged.'
            : 'Template saved. New matters will use this file. Letters already prepared are left as they are.');
    }

    public function destroy(Request $request, LetterTemplate $template): RedirectResponse
    {
        $this->authorizeTemplate($request, $template);
        abort_unless($template->firm_id === $request->user()->firm_id, 404);

        $path = $template->storage_path;
        activity()
            ->causedBy($request->user())
            ->performedOn($template)
            ->withProperties([
                'kind' => $template->kind,
                'matter_type' => $template->matter_type,
            ])
            ->log('letter_template_removed');

        $template->delete();

        if ($path) {
            Storage::disk('local')->delete($path);
        }

        return back()->with('success', $template->kind === 'invoice'
            ? 'Invoice template removed. Invoices still download as PDF.'
            : 'Template removed. Until you upload another, new matters of this type will use the sample.');
    }

    public function download(Request $request, LetterTemplate $template): StreamedResponse
    {
        $this->authorizeTemplate($request, $template);
        abort_unless($template->firm_id === $request->user()->firm_id, 404);
        abort_unless(Storage::disk('local')->exists($template->storage_path), 404);

        return Storage::disk('local')->download($template->storage_path, $template->original_name, [
            'Content-Type' => LetterDocx::MIME,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function updateFromEmail(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);

        $validated = $request->validate([
            'letter_from_email' => ['nullable', 'email:filter', 'max:255'],
        ]);

        $firm = $request->user()->firm;
        abort_unless($firm, 404);

        $firm->update([
            'letter_from_email' => $validated['letter_from_email'] ?: null,
        ]);

        activity()->causedBy($request->user())->performedOn($firm)->log('letter_from_email_updated');

        return back()->with('success', 'Sending address saved.');
    }

    private function authorizeManage(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && $user->firm_id, 403);
        abort_unless(
            $user->isFirmAdmin() || $user->hasPermissionTo('manage_letter_templates'),
            403,
        );
    }

    private function authorizeInvoiceManage(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && $user->firm_id, 403);
        abort_unless(
            $user->isFirmAdmin()
                || $user->hasRole('partner')
                || $user->hasRole('cofa')
                || $user->hasPermissionTo('manage_letter_templates'),
            403,
        );
    }

    private function authorizeTemplate(Request $request, LetterTemplate $template): void
    {
        if ($template->kind === 'invoice') {
            $this->authorizeInvoiceManage($request);

            return;
        }

        $this->authorizeManage($request);
    }
}
