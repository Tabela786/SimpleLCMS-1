<?php

namespace App\Http\Controllers;

use App\Exceptions\MicrosoftGraphException;
use App\Models\Document;
use App\Models\Matter;
use App\Models\MatterEmail;
use App\Models\UserEmailConnection;
use App\Services\MicrosoftGraphService;
use App\Support\DocumentMediaType;
use App\Support\EmailHtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MatterEmailController extends Controller
{
    public function __construct(private MicrosoftGraphService $graph) {}

    public function send(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorizeMatter($request, $matter, true);
        $connection = $this->connection($request);
        if (! $connection) {
            return back()->with('error', 'Connect Microsoft 365 on your profile before sending email.');
        }

        $validated = $request->validate([
            'to' => ['required', 'string', 'max:2000'],
            'cc' => ['nullable', 'string', 'max:2000'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'document_ids' => ['nullable', 'array', 'max:10'],
            'document_ids.*' => ['uuid'],
        ]);

        $to = $this->addresses($validated['to']);
        $cc = $this->addresses($validated['cc'] ?? '');
        if ($to === []) {
            return back()->with('error', 'Add at least one email address.');
        }

        $subject = $validated['subject'];
        $tag = '[Ref: '.$matter->matter_number.']';
        if (! str_contains($subject, $tag)) {
            $subject = trim($subject.' '.$tag);
        }

        $attachments = [];
        $meta = [];
        foreach ($validated['document_ids'] ?? [] as $documentId) {
            $document = Document::where('firm_id', $matter->firm_id)->where('matter_id', $matter->id)->where('id', $documentId)->first();
            if (! $document || ! $document->s3_key || ! Storage::disk('local')->exists($document->s3_key)) {
                continue;
            }
            $attachments[] = [
                'name' => $document->original_name ?: $document->name,
                'content' => Storage::disk('local')->get($document->s3_key),
                'content_type' => $document->mime_type ?: 'application/octet-stream',
            ];
            $meta[] = ['name' => $document->original_name ?: $document->name, 'document_id' => $document->id];
        }

        try {
            $this->graph->sendMail($connection, [
                'to' => $to,
                'cc' => $cc,
                'subject' => $subject,
                'body' => nl2br(e($validated['body'])),
                'attachments' => $attachments,
            ]);
        } catch (MicrosoftGraphException $e) {
            return back()->with('error', $e->getMessage());
        }

        $email = MatterEmail::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'user_id' => $request->user()->id,
            'direction' => 'outbound',
            'provider' => 'microsoft',
            'from_name' => $connection->display_name,
            'from_email' => $connection->email_address,
            'to_recipients' => $to,
            'cc_recipients' => $cc,
            'subject' => $subject,
            'body_preview' => Str::limit(strip_tags($validated['body']), 240),
            'body_html' => EmailHtmlSanitizer::clean(nl2br(e($validated['body']))),
            'body_text' => $validated['body'],
            'has_attachments' => $meta !== [],
            'attachments_meta' => $meta,
            'sent_or_received_at' => now(),
            'filed_at' => now(),
        ]);

        activity()->causedBy($request->user())->performedOn($email)->log('matter_email_sent');

        return back()->with('success', 'Email sent from your Microsoft 365 mailbox.');
    }

    public function search(Request $request, Matter $matter): JsonResponse
    {
        $this->authorizeMatter($request, $matter, false);
        $connection = $this->connection($request);
        if (! $connection) {
            return response()->json(['message' => 'Connect Microsoft 365 on your profile first.', 'messages' => []], 422);
        }

        try {
            $messages = $this->graph->searchMessages($connection, $request->query('q'), 20);
        } catch (MicrosoftGraphException $e) {
            return response()->json(['message' => $e->getMessage(), 'messages' => []], 422);
        }

        $filed = MatterEmail::where('matter_id', $matter->id)->whereNotNull('external_message_id')->pluck('external_message_id')->all();

        return response()->json([
            'messages' => collect($messages)->map(function (array $message) use ($filed) {
                $when = $message['receivedDateTime'] ?? $message['sentDateTime'] ?? null;

                return [
                    'id' => $message['id'],
                    'subject' => $message['subject'] ?? '(No subject)',
                    'preview' => $message['bodyPreview'] ?? '',
                    'from' => $message['from']['emailAddress']['address'] ?? '',
                    'from_name' => $message['from']['emailAddress']['name'] ?? '',
                    'has_attachments' => (bool) ($message['hasAttachments'] ?? false),
                    'when' => $when ? \Carbon\Carbon::parse($when)->timezone('Europe/London')->format('d.m.Y H:i') : null,
                    'already_filed' => in_array($message['id'], $filed, true),
                ];
            })->values(),
        ]);
    }

    public function file(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorizeMatter($request, $matter, true);
        $connection = $this->connection($request);
        if (! $connection) {
            return back()->with('error', 'Connect Microsoft 365 on your profile before filing email.');
        }

        $validated = $request->validate([
            'message_id' => ['required', 'string', 'max:500'],
            'save_attachments' => ['nullable', 'boolean'],
        ]);

        if (MatterEmail::where('matter_id', $matter->id)->where('external_message_id', $validated['message_id'])->exists()) {
            return back()->with('error', 'That email is already filed on this matter.');
        }

        try {
            $message = $this->graph->getMessageWithAttachments($connection, $validated['message_id']);
        } catch (MicrosoftGraphException $e) {
            return back()->with('error', $e->getMessage());
        }

        $html = ($message['body']['contentType'] ?? '') === 'html' ? ($message['body']['content'] ?? null) : null;
        $text = ($message['body']['contentType'] ?? '') === 'text'
            ? ($message['body']['content'] ?? null)
            : strip_tags((string) ($message['body']['content'] ?? $message['bodyPreview'] ?? ''));

        $meta = [];
        $saved = 0;
        foreach ($message['attachments'] ?? [] as $attachment) {
            if (($attachment['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment' || empty($attachment['contentBytes'])) {
                continue;
            }
            $name = (string) ($attachment['name'] ?? 'attachment');
            $meta[] = ['name' => $name, 'size' => $attachment['size'] ?? null];
            if ($request->boolean('save_attachments')) {
                $this->storeAttachment($request, $matter, $name, base64_decode((string) $attachment['contentBytes'], true) ?: '');
                $saved++;
            }
        }

        $email = MatterEmail::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'user_id' => $request->user()->id,
            'direction' => 'inbound',
            'provider' => 'microsoft',
            'external_message_id' => $message['id'] ?? $validated['message_id'],
            'conversation_id' => $message['conversationId'] ?? null,
            'from_name' => $message['from']['emailAddress']['name'] ?? null,
            'from_email' => $message['from']['emailAddress']['address'] ?? null,
            'to_recipients' => collect($message['toRecipients'] ?? [])->pluck('emailAddress.address')->filter()->values()->all(),
            'cc_recipients' => collect($message['ccRecipients'] ?? [])->pluck('emailAddress.address')->filter()->values()->all(),
            'subject' => $message['subject'] ?? '(No subject)',
            'body_preview' => Str::limit((string) ($message['bodyPreview'] ?? $text), 240),
            'body_html' => EmailHtmlSanitizer::clean($html),
            'body_text' => $text,
            'has_attachments' => $meta !== [],
            'attachments_meta' => $meta,
            'sent_or_received_at' => isset($message['receivedDateTime']) ? \Carbon\Carbon::parse($message['receivedDateTime']) : now(),
            'filed_at' => now(),
        ]);

        activity()->causedBy($request->user())->performedOn($email)->withProperties(['attachments_saved' => $saved])->log('matter_email_filed');

        return back()->with('success', $saved > 0 ? 'Email filed, and attachments saved to Documents.' : 'Email filed to this matter.');
    }

    public function show(Request $request, Matter $matter, MatterEmail $email): JsonResponse
    {
        $this->authorizeMatter($request, $matter, false);
        abort_unless($email->matter_id === $matter->id && $email->firm_id === $matter->firm_id, 404);

        return response()->json(['email' => $email->present(true)]);
    }

    private function authorizeMatter(Request $request, Matter $matter, bool $write): void
    {
        $this->authorize('view', $matter);
        abort_unless($matter->firm_id === $request->user()->firm_id, 404);
        if ($write) {
            $matter->ensureMutableBy($request->user());
        }
    }

    private function connection(Request $request): ?UserEmailConnection
    {
        return UserEmailConnection::query()
            ->where('user_id', $request->user()->id)
            ->where('provider', 'microsoft')
            ->first();
    }

    /**
     * @return list<string>
     */
    private function addresses(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $value) ?: []), fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));
    }

    private function storeAttachment(Request $request, Matter $matter, string $name, string $bytes): void
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($bytes === '' || ! in_array($extension, DocumentMediaType::ALLOWED_EXTENSIONS, true)) {
            return;
        }

        $path = 'documents/'.$matter->firm_id.'/'.$matter->id.'/'.Str::uuid().($extension ? '.'.$extension : '');
        Storage::disk('local')->put($path, $bytes);

        Document::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $request->user()->id,
            'name' => $name,
            'original_name' => $name,
            's3_key' => $path,
            'folder' => ($matter->name ?: $matter->matter_number).'/Emails',
            'mime_type' => 'application/octet-stream',
            'size_bytes' => strlen($bytes),
            'is_client_visible' => false,
            'version' => 1,
        ]);
    }
}
