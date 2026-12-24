<?php

namespace App\Http\Controllers;

use App\Exceptions\LetterActionException;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Services\MatterLetterService;
use App\Support\Letters\LetterDocx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MatterLetterController extends Controller
{
    public function __construct(private MatterLetterService $letters) {}

    public function download(Request $request, Matter $matter, MatterLetter $letter): StreamedResponse
    {
        $this->authorizeLetter($request, $matter, $letter, false);
        $document = $letter->document;
        abort_unless($document && Storage::disk('local')->exists($document->s3_key), 404);

        return $this->downloadDocument($document->s3_key, $document->original_name ?: 'letter.docx');
    }

    public function preview(Request $request, Matter $matter, MatterLetter $letter): JsonResponse
    {
        $this->authorizeLetter($request, $matter, $letter, false);
        $document = $letter->document;
        abort_unless($document && Storage::disk('local')->exists($document->s3_key), 404);

        $text = LetterDocx::plainText($this->letters->absolutePath($document));

        return response()->json([
            'text' => mb_substr($text, 0, 20000),
            'party_details' => \App\Support\DocumentPartyDetails::forMatter($matter),
        ]);
    }

    public function destroy(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);

        return $this->attempt(fn () => $this->letters->discardDraft($letter, $request->user()), 'Draft letter discarded.');
    }

    public function replace(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        return $this->attempt(fn () => $this->letters->replaceDraft($letter, $request->user(), $request->file('file')), 'Corrected letter uploaded.');
    }

    public function send(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);
        $request->validate([
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->attempt(fn () => $this->letters->send($letter, $request->user()), 'The letter has been emailed to the client.');
    }

    public function posted(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);

        return $this->attempt(fn () => $this->letters->markPosted($letter, $request->user()), 'Letter marked as posted. No email was sent.');
    }

    public function signed(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);
        $request->validate([
            'file' => ['required', 'file', 'max:20480', 'extensions:pdf,jpg,jpeg,png,tif,tiff,doc,docx'],
        ]);

        return $this->attempt(fn () => $this->letters->markSigned($letter, $request->user(), $request->file('file')), 'Signed copy saved.');
    }

    public function downloadSigned(Request $request, Matter $matter, MatterLetter $letter): StreamedResponse
    {
        $this->authorizeLetter($request, $matter, $letter, false);
        $document = $letter->signedDocument;
        abort_unless($document && $document->firm_id === $matter->firm_id && Storage::disk('local')->exists($document->s3_key), 404);

        return $this->downloadDocument($document->s3_key, $document->original_name ?: 'signed-copy');
    }

    public function downloadChaser(Request $request, Matter $matter, MatterLetter $letter): StreamedResponse
    {
        $this->authorizeLetter($request, $matter, $letter, false);
        $document = $letter->chaserDocument;
        abort_unless($document && $document->firm_id === $matter->firm_id && Storage::disk('local')->exists($document->s3_key), 404);

        return $this->downloadDocument($document->s3_key, $document->original_name ?: 'chaser.docx');
    }

    public function replaceChaser(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        return $this->attempt(fn () => $this->letters->replaceChaser($letter, $request->user(), $request->file('file')), 'Corrected chaser uploaded.');
    }

    public function sendChaser(Request $request, Matter $matter, MatterLetter $letter): RedirectResponse
    {
        $this->authorizeLetter($request, $matter, $letter, true);
        $request->validate([
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->attempt(fn () => $this->letters->sendChaser($letter, $request->user()), 'The chaser has been emailed to the client.');
    }

    private function authorizeLetter(Request $request, Matter $matter, MatterLetter $letter, bool $forAction): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active, 403);

        if ($letter->matter_id !== $matter->id || $letter->firm_id !== $user->firm_id || $matter->firm_id !== $user->firm_id) {
            abort(404);
        }

        $this->authorize('view', $matter);

        if ($forAction) {
            abort_unless($this->letters->userCanAct($user, $matter), 403);
        }
    }

    private function attempt(callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (LetterActionException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }

    private function downloadDocument(string $path, string $name): StreamedResponse
    {
        return Storage::disk('local')->download($path, $name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
