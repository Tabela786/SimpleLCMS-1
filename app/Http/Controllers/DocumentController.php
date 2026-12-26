<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Matter;
use App\Models\User;
use App\Notifications\DocumentUploadedNotification;
use App\Support\DocumentMediaType;
use App\Support\DocumentName;
use App\Support\DocumentPreviewRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('view_documents')
                || $request->user()->hasPermissionTo('manage_documents'),
            403
        );

        $firmId = $request->user()->firm_id;

        $query = Document::where('firm_id', $firmId)->whereHas('matter', fn ($q) => $q->visibleTo($request->user()))
            ->with(['matter', 'uploadedBy'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('matter_id')) {
            $query->where('matter_id', $request->matter_id);
        }

        $matchingFolders = [];
        $status = $request->input('status', 'active');
        if (! in_array($status, ['active', 'closed', 'all'], true)) {
            $status = 'active';
        }
        $searching = $request->filled('search');

        // Closed files stay out of the default list. A search still looks
        // across every matter this person can see, including closed files.
        if (! $searching && ! $request->filled('matter_id') && $status !== 'all') {
            $query->whereHas('matter', function ($matterQuery) use ($status) {
                if ($status === 'closed') {
                    $matterQuery->whereIn('status', Matter::CLOSED_STATUSES);
                } else {
                    $matterQuery->whereNotIn('status', Matter::CLOSED_STATUSES);
                }
            });
        }

        if ($searching) {
            $search = trim((string) $request->search);
            $like = '%'.addcslashes($search, '%_\\').'%';
            // Filename, original name and version match the file itself.
            // A folder-name hit is returned separately as a folder, so the
            // files inside it are not listed again unless their own name matches.
            $query->where(function ($q) use ($search, $like) {
                $q->where('name', 'like', $like)
                    ->orWhere('original_name', 'like', $like);

                if (preg_match('/^v?(\d+)$/i', $search, $version)) {
                    $q->orWhere('version', (int) $version[1]);
                }
            });

            $folderQuery = Document::where('firm_id', $firmId)
                ->whereHas('matter', fn ($q) => $q->visibleTo($request->user()))
                ->whereNotNull('folder')
                ->where('folder', '!=', '')
                ->where('folder', 'like', $like)
                ->with('matter:id,name,matter_number');

            if ($request->filled('matter_id')) {
                $folderQuery->where('matter_id', $request->matter_id);
            }

            $matchingFolders = $folderQuery
                ->get(['id', 'folder', 'matter_id'])
                ->groupBy(fn (Document $document) => $document->matter_id.'|'.$document->folder)
                ->map(function ($documents) {
                    $first = $documents->first();

                    return [
                        'path' => $first->folder,
                        'name' => basename(str_replace('\\', '/', (string) $first->folder)),
                        'document_count' => $documents->count(),
                        'matter_id' => $first->matter_id,
                        'matter_name' => $first->matter?->name,
                        'matter_number' => $first->matter?->matter_number,
                    ];
                })
                ->sortBy('path')
                ->values()
                ->all();
        }

        $documents = $query->paginate(25)->withQueryString();

        $recentDocuments = [];
        if (! $searching && ! $request->filled('matter_id')) {
            $recentQuery = Document::where('firm_id', $firmId)
                ->whereHas('matter', fn ($q) => $q->visibleTo($request->user()));

            if ($status !== 'all') {
                $recentQuery->whereHas('matter', function ($matterQuery) use ($status) {
                    if ($status === 'closed') {
                        $matterQuery->whereIn('status', Matter::CLOSED_STATUSES);
                    } else {
                        $matterQuery->whereNotIn('status', Matter::CLOSED_STATUSES);
                    }
                });
            }

            $recentDocuments = $recentQuery
                ->with('matter:id,name,matter_number')
                ->orderByDesc('created_at')
                ->limit(6)
                ->get(['id', 'name', 'matter_id', 'created_at'])
                ->map(fn (Document $document) => [
                    'id' => $document->id,
                    'name' => $document->name,
                    'created_at' => $document->created_at?->toIso8601String(),
                    'matter_id' => $document->matter_id,
                    'matter_name' => $document->matter?->name,
                    'matter_number' => $document->matter?->matter_number,
                ])
                ->all();
        }

        return Inertia::render('Documents/Index', [
            'documents' => $documents,
            'matching_folders' => $matchingFolders,
            'recent_documents' => $recentDocuments,
            'matters' => Matter::where('firm_id', $firmId)->visibleTo($request->user())->orderBy('name')->get(['id', 'name', 'matter_number', 'status']),
            'filters' => [
                'matter_id' => $request->input('matter_id'),
                'search' => $request->input('search'),
                'status' => $status,
            ],
        ]);
    }

    public function store(Request $request): SymfonyResponse
    {
        abort_unless($request->user()->is_active, 403);

        $request->validate([
            // An extension allowlist keeps active content (html, svg, xhtml)
            // out of the library entirely; DocumentMediaType then decides how
            // whatever did get stored is allowed to leave again.
            'file' => [
                'required', 'file', 'max:102400',
                'extensions:'.implode(',', DocumentMediaType::ALLOWED_EXTENSIONS),
            ],
            'matter_id' => ['required', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $request->user()->firm_id))],
            'is_client_visible' => ['boolean'],
            'folder' => ['nullable', 'string', 'max:255'],
            // Display name chosen on the upload form. The file's own name
            // is always stored as original_name, whatever is sent here.
            'name' => ['nullable', 'string', 'max:255'],
            'document_type' => ['nullable', 'string', Rule::in(DocumentName::TYPES)],
            'use_original' => ['nullable', 'boolean'],
        ]);

        $matter = Matter::findOrFail($request->matter_id);
        if ($matter->firm_id !== $request->user()->firm_id) {
            abort(404);
        }
        // Filing needs the upload permission; staff may only file into
        // matters they can see, and never into a closed archive.
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('upload_documents')
                || $request->user()->hasPermissionTo('manage_documents'),
            403
        );
        if (! $request->user()->isFirmAdmin()) {
            abort_unless(
                Matter::where('id', $matter->id)->visibleTo($request->user())->exists(),
                403
            );
            $matter->ensureMutableBy($request->user());
        }

        $firmId = $request->user()->firm_id;
        $matterId = $request->matter_id;
        $file = $request->file('file');

        // Third layer: the extension passed the allowlist, but the bytes are
        // what the browser would actually act on. Refuse markup and scripts
        // whatever the file happens to be called.
        $sniffed = $file->getMimeType() ?: 'application/octet-stream';

        if (! DocumentMediaType::isStorable($sniffed)) {
            throw ValidationException::withMessages([
                'file' => 'That file appears to contain web page or script content and cannot be stored.',
            ]);
        }

        $path = $file->store("documents/{$firmId}/{$matterId}", 'local');

        // The stored bytes live under a random hash (s3_key), but the
        // human-readable name is echoed into headers, logs, notifications
        // and search results -- and a raw straight quote in the multipart
        // filename trips some hosting WAF rules before the request ever
        // reaches here. Fold straight quotes to typographic lookalikes so
        // "Adviser's Certificate.pdf" stays readable and transport-safe.
        // Mirrors sanitizeUploadFilename() in resources/js/lib/utils.ts; the
        // extension is never altered, so the allowlist above still rules.
        $originalName = self::sanitizeDocumentName($file->getClientOriginalName());
        $chosenName = $request->filled('name')
            ? self::sanitizeDocumentName((string) $request->input('name'))
            : null;
        $displayName = DocumentName::displayName(
            $originalName,
            $chosenName,
            $request->input('document_type'),
            $request->boolean('use_original'),
            (string) $matter->matter_number,
        );

        // Folders are named for the matter title; the tree matcher still
        // recognises legacy number-based folders so nothing ever hides.
        $defaultFolder = $matter->name ?: $matter->matter_number;
        $document = Document::create([
            'firm_id' => $firmId,
            'matter_id' => $request->input('matter_id'),
            'uploaded_by_id' => $request->user()->id,
            'name' => $displayName,
            'original_name' => $originalName,
            's3_key' => $path,
            'folder' => $request->input('folder', $defaultFolder) ?: $defaultFolder,
            'mime_type' => $sniffed,
            'size_bytes' => $file->getSize(),
            'is_client_visible' => $request->boolean('is_client_visible'),
            'version' => 1,
        ]);

        activity()->causedBy($request->user())->performedOn($document)->log('uploaded');

        // Tell the matter's own solicitor, unless they are the one who just
        // uploaded it -- you do not need telling about your own upload.
        if ($matter->responsible_user_id && $matter->responsible_user_id !== $request->user()->id) {
            $responsibleUser = User::where('id', $matter->responsible_user_id)->where('firm_id', $firmId)->first();
            $responsibleUser?->notify(new DocumentUploadedNotification($document, $request->user()));
        }

        $document->load(['matter', 'uploadedBy']);

        if ($request->expectsJson()) {
            return response()->json(['document' => $document]);
        }

        return back()->with('success', 'Document uploaded.');
    }

    /**
     * Fold transport-hostile characters out of a client-supplied filename
     * while keeping it human-readable: straight quotes become typographic
     * lookalikes, newlines become spaces, backslashes/controls are dropped.
     * Mirrors sanitizeUploadFilename() in resources/js/lib/utils.ts (both
     * are idempotent, so applying twice is harmless). Only the listed
     * characters change -- normal filenames pass through byte-identical and
     * the extension is never altered.
     */
    private static function sanitizeDocumentName(string $name): string
    {
        $safe = preg_replace('/[\r\n]+/', ' ', $name) ?? '';
        $safe = str_replace(["'", '"', '\\'], ['’', '”', ''], $safe);
        $safe = preg_replace('/[\x00-\x1F\x7F]/', '', $safe) ?? '';
        $safe = preg_replace('/[\s.]+$/u', '', trim($safe)) ?? '';

        return $safe !== '' ? $safe : 'upload';
    }

    /**
     * Firm admins open any firm document. Everyone else only documents on
     * matters they can see. Binding already 404s cross-firm rows.
     */
    /**
     * Reads need visibility only; writes additionally require an open
     * matter (closed files are a frozen archive for lawyers).
     */
    private function authorizeDocument(Request $request, Document $document, bool $forWrite = false): void
    {
        $user = $request->user();
        abort_unless($user->is_active, 403);
        if ($document->firm_id !== $user->firm_id) {
            abort(404);
        }
        // A removed document stays on file. Only a firm admin of this firm
        // may open it. Everyone else is told it is not there.
        if ($document->trashed() && ! $user->isFirmAdmin()) {
            abort(404);
        }
        if ($user->isFirmAdmin()) {
            return;
        }
        abort_unless(
            $document->matter && Matter::where('id', $document->matter_id)->visibleTo($user)->exists(),
            403
        );
        abort_unless(
            $user->hasPermissionTo($forWrite ? 'delete_documents' : 'view_documents')
                || $user->hasPermissionTo('manage_documents'),
            403
        );
        if ($forWrite) {
            $document->matter->ensureMutableBy($user);
        }
    }

    public function preview(Request $request, Document $document, DocumentPreviewRenderer $renderer): JsonResponse
    {
        $this->authorizeDocument($request, $document);

        return response()->json($renderer->render($document));
    }

    public function previewFile(Request $request, Document $document): StreamedResponse
    {
        $this->authorizeDocument($request, $document);
        $cache = storage_path('app/previews/'.$document->id.'-'.($document->updated_at?->timestamp ?? 0).'.pdf');
        abort_unless(is_file($cache), 404);

        return response()->stream(function () use ($cache) {
            readfile($cache);
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preview.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function view(Request $request, Document $document): StreamedResponse
    {
        $this->authorizeDocument($request, $document);

        $path = $document->s3_key;

        if (! Storage::disk('local')->exists($path)) {
            abort(404, 'File not found.');
        }

        $filename = $document->original_name ?? $document->name;

        // Only known-safe types render inline. Everything else downloads, so a
        // file that slipped through upload validation still cannot execute
        // against this origin.
        $disposition = DocumentMediaType::canDisplayInline($document->mime_type)
            ? HeaderUtils::DISPOSITION_INLINE
            : HeaderUtils::DISPOSITION_ATTACHMENT;

        return response()->stream(function () use ($path) {
            $stream = Storage::disk('local')->readStream($path);
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => DocumentMediaType::responseType($document->mime_type),
            // makeDisposition escapes and ASCII-folds the filename; string
            // concatenation would let a quote break the header.
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $filename, 'document'),
            ...DocumentMediaType::protectiveHeaders(),
        ]);
    }

    public function download(Request $request, Document $document): StreamedResponse
    {
        $this->authorizeDocument($request, $document);

        $path = $document->s3_key;

        if (! Storage::disk('local')->exists($path)) {
            abort(404, 'File not found.');
        }

        return Storage::disk('local')->download(
            $path,
            $document->original_name ?? $document->name,
            DocumentMediaType::protectiveHeaders() + ['Content-Type' => 'application/octet-stream'],
        );
    }

    public function destroy(Request $request, Document $document): SymfonyResponse
    {
        $this->authorizeDocument($request, $document, forWrite: true);

        activity()->causedBy($request->user())->performedOn($document)->log('deleted');

        // Hide the document. The row and the file both stay, so a firm
        // admin can put it back. Nothing is removed from storage.
        $document->delete();

        $message = 'Document removed. It is kept on record and can be restored by a firm admin.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Put a removed document back on the matter. Firm admins only, and
     * only within their own firm. The file was never deleted.
     */
    public function restore(Request $request, Document $document): SymfonyResponse
    {
        $user = $request->user();
        abort_unless($user->is_active, 403);
        if ($document->firm_id !== $user->firm_id) {
            abort(404);
        }
        abort_unless($user->isFirmAdmin(), 403);
        abort_unless($document->trashed(), 404);

        $document->restore();

        activity()->causedBy($user)->performedOn($document)->log('restored');

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Document restored.', 'document' => $document]);
        }

        return back()->with('success', 'Document restored.');
    }
}
