<?php

namespace App\Services;

use App\Exceptions\LetterActionException;
use App\Mail\MatterLetterMail;
use App\Models\Document;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\User;
use App\Support\DocumentMediaType;
use App\Support\Letters\LetterCatalogue;
use App\Support\Letters\LetterDocx;
use App\Support\Letters\SampleLetterTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prepares client care letters and letters of authority, and sends them
 * only when a person asks. Nothing in this class sends mail except
 * send() and sendChaser().
 */
class MatterLetterService
{
    public const CHASER_AFTER_DAYS = 7;

    public const MAX_CHASERS = 2;

    public function userCanAct(User $user, Matter $matter): bool
    {
        if (! $user->is_active || $user->firm_id !== $matter->firm_id) {
            return false;
        }

        if ($matter->isClosed() && ! $user->isFirmAdmin()) {
            return false;
        }

        if ($user->isFirmAdmin()) {
            return true;
        }

        return $user->hasPermissionTo('send_letters') && $matter->isAssignedTo($user);
    }

    public function prepareForNewMatter(Matter $matter, User $user): void
    {
        $matter->load(['contacts', 'responsibleUser', 'firm']);

        foreach (array_keys(LetterCatalogue::KINDS) as $kind) {
            $exists = MatterLetter::where('matter_id', $matter->id)->where('kind', $kind)->exists();
            if ($exists) {
                continue;
            }

            $this->createDraft($matter, $user, $kind);
        }
    }

    /**
     * Optional closing letter. Prepared as a draft only; staff review and
     * send it themselves. It is never emailed from this method.
     */
    public function prepareClosingLetter(Matter $matter, User $user): MatterLetter
    {
        $existing = MatterLetter::where('matter_id', $matter->id)->where('kind', 'closing')->first();
        if ($existing) {
            return $existing;
        }

        $matter->loadMissing(['contacts', 'responsibleUser', 'firm']);
        $values = LetterCatalogue::mergeValues($matter);
        $path = tempnam(sys_get_temp_dir(), 'closing');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary letter file.');
        }
        $docx = $path.'.docx';
        @unlink($path);

        LetterDocx::writeLines([
            'Closing letter (draft — review before sending)',
            'Date: '.($values['date'] ?? now()->timezone('Europe/London')->format('d.m.Y')),
            'Firm: '.($values['firm_name'] ?? ''),
            'Client: '.($values['client_name'] ?? ''),
            'Client reference: '.($values['client_reference'] ?? ''),
            'Client email: '.($values['client_email'] ?? ''),
            'Matter: '.($values['matter_name'] ?? ''),
            'Reference: '.($values['matter_reference'] ?? ''),
            'We are writing to confirm that this matter is being closed.',
            'Please keep this letter with your papers. A member of staff will review this draft and send it only when they click Send.',
        ], $docx);

        $document = $this->storeGeneratedFile($matter, $user, $docx, 'Closing letter.docx');
        @unlink($docx);

        $letter = MatterLetter::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'kind' => 'closing',
            'document_id' => $document->id,
            'used_sample_template' => true,
            'status' => MatterLetter::STATUS_DRAFT,
        ]);

        $this->audit($user, $letter, 'letter_prepared', [
            'kind' => 'closing',
            'document_id' => $document->id,
        ]);

        return $letter;
    }

    public function prepareDueChasersFor(Matter $matter, ?User $actor = null): void
    {
        $letters = MatterLetter::where('matter_id', $matter->id)->get();

        foreach ($letters as $letter) {
            $this->prepareChaserIfDue($letter, $actor);
        }
    }

    public function prepareDueChasers(): int
    {
        $prepared = 0;

        MatterLetter::acrossAllFirms()
            ->whereIn('status', [MatterLetter::STATUS_SENT, MatterLetter::STATUS_POSTED])
            ->where('chaser_pending', false)
            ->where('chasers_sent', '<', self::MAX_CHASERS)
            ->orderBy('id')
            ->each(function (MatterLetter $letter) use (&$prepared) {
                if ($this->prepareChaserIfDue($letter, null)) {
                    $prepared++;
                }
            });

        return $prepared;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function present(Matter $matter, User $user): array
    {
        $matter->loadMissing(['contacts', 'responsibleUser', 'firm']);

        $letters = MatterLetter::where('matter_id', $matter->id)
            ->with(['sentBy', 'postedBy', 'signedBy', 'lastChaserSentBy'])
            ->get()
            ->sortBy(fn (MatterLetter $letter) => array_search($letter->kind, array_keys(LetterCatalogue::KINDS), true))
            ->values();

        $values = LetterCatalogue::mergeValues($matter);
        $canAct = $this->userCanAct($user, $matter);
        $client = $matter->primaryClientContact();
        $details = \App\Support\DocumentPartyDetails::forMatter($matter);

        return $letters->map(function (MatterLetter $letter) use ($matter, $values, $canAct, $client, $details) {
            $chaser = null;
            if ($letter->chaser_pending || $letter->chasers_sent > 0) {
                $chaser = [
                    'pending' => $letter->chaser_pending,
                    'status_label' => $letter->chaser_pending ? 'Chaser ready' : 'Chaser sent',
                    'prepared_at' => $letter->chaser_prepared_at?->toIso8601String(),
                    'sent_at' => $letter->last_chaser_sent_at?->toIso8601String(),
                    'sent_by' => $letter->lastChaserSentBy?->full_name,
                    'prepared_count' => $letter->chasers_prepared,
                    'sent_count' => $letter->chasers_sent,
                    'max' => self::MAX_CHASERS,
                    'download_url' => $letter->chaser_document_id
                        ? route('matters.letters.chaser.download', [$matter, $letter])
                        : null,
                ];
            }

            return [
                'id' => $letter->id,
                'kind' => $letter->kind,
                'kind_label' => LetterCatalogue::kindLabel($letter->kind),
                'status' => $letter->status,
                'status_label' => $this->statusLabel($letter->status),
                'used_sample_template' => $letter->used_sample_template,
                'missing_fields' => LetterCatalogue::missingLabels($values),
                'client_email' => $client?->invoiceEmail(),
                'client_name' => $client?->full_name ?: $client?->name,
                'party_details' => $details,
                'from_email' => $matter->firm ? LetterCatalogue::fromAddress($matter->firm) : null,
                'can_act' => $canAct,
                'sent_at' => $letter->sent_at?->toIso8601String(),
                'sent_by' => $letter->sentBy?->full_name,
                'sent_to' => $letter->sent_to,
                'posted_at' => $letter->posted_at?->toIso8601String(),
                'posted_by' => $letter->postedBy?->full_name,
                'signed_at' => $letter->signed_at?->toIso8601String(),
                'signed_by' => $letter->signedBy?->full_name,
                'has_signed_copy' => $letter->signed_document_id !== null,
                'chaser' => $chaser,
            ];
        })->all();
    }

    public function discardDraft(MatterLetter $letter, User $user): void
    {
        $this->ensureDraft($letter);

        $document = $letter->document;
        $letter->delete();

        if ($document) {
            $document->delete();
        }

        activity()
            ->causedBy($user)
            ->performedOn($letter)
            ->withProperties(['kind' => $letter->kind])
            ->log('letter_draft_discarded');
    }

    public function send(MatterLetter $letter, User $user): void
    {
        $this->ensureDraft($letter);

        $matter = $this->matterFor($letter);
        $contact = $matter->emailableClientContact();
        $email = $contact?->invoiceEmail();

        if (! filled($email)) {
            throw new LetterActionException('This client has no email address. Download the letter and post it, then mark it as posted.');
        }

        $firm = $matter->firm;
        if (! $firm || ! filter_var(LetterCatalogue::fromAddress($firm), FILTER_VALIDATE_EMAIL)) {
            throw new LetterActionException('No sending address is set. Add one under Settings, or set the application mail address, then try again.');
        }

        $document = $letter->document;
        if (! $document || ! Storage::disk('local')->exists($document->s3_key)) {
            throw new LetterActionException('The letter file is missing. Upload a corrected version and try again.');
        }

        try {
            Mail::to($email)->send(new MatterLetterMail(
                firm: $firm,
                letterLabel: LetterCatalogue::KINDS[$letter->kind] ?? 'Letter',
                matterReference: (string) $matter->matter_number,
                clientName: $contact->full_name ?: ($contact->name ?: 'Client'),
                clientReference: (string) ($contact->reference ?? ''),
                attachmentPath: Storage::disk('local')->path($document->s3_key),
                attachmentName: LetterDocx::safeDownloadName($document->original_name ?: 'letter.docx'),
            ));
        } catch (Throwable $e) {
            report($e);
            throw new LetterActionException('The letter could not be emailed. Nothing was marked as sent. Check the mail settings and try again.');
        }

        $letter->update([
            'status' => MatterLetter::STATUS_SENT,
            'sent_at' => now(),
            'sent_by_id' => $user->id,
            'sent_to' => $email,
        ]);

        $this->audit($user, $letter, 'letter_sent', ['sent_to' => $email]);
        app(\App\Services\ClientUpdateRecorder::class)->record(
            $matter,
            $user,
            (LetterCatalogue::KINDS[$letter->kind] ?? 'Letter').' emailed to the client.',
        );
    }

    public function markPosted(MatterLetter $letter, User $user): void
    {
        $this->ensureDraft($letter);

        $letter->update([
            'status' => MatterLetter::STATUS_POSTED,
            'posted_at' => now(),
            'posted_by_id' => $user->id,
        ]);

        $this->audit($user, $letter, 'letter_posted');
        app(\App\Services\ClientUpdateRecorder::class)->record(
            $this->matterFor($letter),
            $user,
            (LetterCatalogue::KINDS[$letter->kind] ?? 'Letter').' marked as posted to the client.',
        );
    }

    public function replaceDraft(MatterLetter $letter, User $user, UploadedFile $file): void
    {
        $this->ensureDraft($letter);
        LetterDocx::assertValidUpload($file);

        $matter = $this->matterFor($letter);
        $document = $this->storeUploadedFile(
            $matter,
            $user,
            $file,
            LetterDocx::safeDownloadName($file->getClientOriginalName() ?: (LetterCatalogue::KINDS[$letter->kind] ?? 'Letter').'.docx'),
            $letter->document,
        );

        $letter->update([
            'document_id' => $document->id,
            'used_sample_template' => false,
        ]);

        $this->audit($user, $letter, 'letter_edited', ['document_id' => $document->id]);
    }

    public function markSigned(MatterLetter $letter, User $user, UploadedFile $file): void
    {
        if ($letter->status === MatterLetter::STATUS_SIGNED) {
            throw new LetterActionException('A signed copy is already on this letter.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'doc', 'docx'];
        if (! in_array($extension, $allowed, true)) {
            throw new LetterActionException('Upload the signed copy as a PDF, Word file or photo.');
        }

        $sniffed = $file->getMimeType() ?: 'application/octet-stream';
        if (! DocumentMediaType::isStorable($sniffed)) {
            throw new LetterActionException('That file cannot be stored.');
        }

        $matter = $this->matterFor($letter);
        $label = LetterCatalogue::KINDS[$letter->kind] ?? 'Letter';
        $document = $this->storeUploadedFile(
            $matter,
            $user,
            $file,
            'Signed '.$label.'.'.$extension,
            null,
            $sniffed,
        );

        $letter->update([
            'status' => MatterLetter::STATUS_SIGNED,
            'signed_at' => now(),
            'signed_by_id' => $user->id,
            'signed_document_id' => $document->id,
            'chaser_pending' => false,
        ]);

        $this->audit($user, $letter, 'letter_signed', ['document_id' => $document->id]);
    }

    public function replaceChaser(MatterLetter $letter, User $user, UploadedFile $file): void
    {
        if (! $letter->chaser_pending) {
            throw new LetterActionException('There is no chaser waiting to be edited.');
        }

        LetterDocx::assertValidUpload($file);
        $matter = $this->matterFor($letter);
        $document = $this->storeUploadedFile(
            $matter,
            $user,
            $file,
            LetterDocx::safeDownloadName($file->getClientOriginalName() ?: 'Chaser.docx'),
            $letter->chaserDocument,
        );

        $letter->update(['chaser_document_id' => $document->id]);
        $this->audit($user, $letter, 'chaser_edited', ['document_id' => $document->id]);
    }

    public function sendChaser(MatterLetter $letter, User $user): void
    {
        if (! $letter->chaser_pending || ! $letter->chaser_document_id) {
            throw new LetterActionException('There is no chaser waiting to be sent.');
        }

        $matter = $this->matterFor($letter);
        $contact = $matter->emailableClientContact();
        $email = $letter->sent_to ?: $contact?->invoiceEmail();

        if (! filled($email)) {
            throw new LetterActionException('This client has no email address, so the chaser cannot be emailed. Download it and post it if you still need to chase.');
        }

        $firm = $matter->firm;
        if (! $firm || ! filter_var(LetterCatalogue::fromAddress($firm), FILTER_VALIDATE_EMAIL)) {
            throw new LetterActionException('No sending address is set. Add one under Settings and try again.');
        }

        $document = $letter->chaserDocument;
        if (! $document || ! Storage::disk('local')->exists($document->s3_key)) {
            throw new LetterActionException('The chaser file is missing. Upload a corrected version and try again.');
        }

        try {
            Mail::to($email)->send(new MatterLetterMail(
                firm: $firm,
                letterLabel: LetterCatalogue::KINDS[$letter->kind] ?? 'Letter',
                matterReference: (string) $matter->matter_number,
                clientName: $contact?->full_name ?: ($contact?->name ?: 'Client'),
                clientReference: (string) ($contact?->reference ?? ''),
                attachmentPath: Storage::disk('local')->path($document->s3_key),
                attachmentName: LetterDocx::safeDownloadName($document->original_name ?: 'chaser.docx'),
                chaser: true,
            ));
        } catch (Throwable $e) {
            report($e);
            throw new LetterActionException('The chaser could not be emailed. It has not been marked as sent.');
        }

        $letter->update([
            'chaser_pending' => false,
            'chasers_sent' => $letter->chasers_sent + 1,
            'last_chaser_sent_at' => now(),
            'last_chaser_sent_by_id' => $user->id,
        ]);

        $this->audit($user, $letter, 'chaser_sent', ['sent_to' => $email]);
        app(\App\Services\ClientUpdateRecorder::class)->record(
            $matter,
            $user,
            'Letter chaser emailed to the client.',
        );
    }

    public function absolutePath(Document $document): string
    {
        return Storage::disk('local')->path($document->s3_key);
    }

    private function createDraft(Matter $matter, User $user, string $kind): void
    {
        $slot = LetterCatalogue::slotForPracticeArea($matter->practice_area);
        $template = LetterTemplate::where('firm_id', $matter->firm_id)
            ->where('kind', $kind)
            ->where('matter_type', $slot)
            ->first();

        if (! $template && $slot !== 'default') {
            $template = LetterTemplate::where('firm_id', $matter->firm_id)
                ->where('kind', $kind)
                ->where('matter_type', 'default')
                ->first();
        }

        $samplePath = null;
        $sourcePath = null;

        try {
            if ($template && Storage::disk('local')->exists($template->storage_path)) {
                $sourcePath = Storage::disk('local')->path($template->storage_path);
                $usedSample = false;
            } else {
                $samplePath = SampleLetterTemplate::writeToTemp($kind);
                $sourcePath = $samplePath;
                $usedSample = true;
                $template = null;
            }

            $dest = tempnam(sys_get_temp_dir(), 'letter-out');
            if ($dest === false) {
                throw new \RuntimeException('Could not create a temporary letter file.');
            }
            $destDocx = $dest.'.docx';
            @unlink($dest);

            LetterDocx::merge($sourcePath, LetterCatalogue::mergeValues($matter), $destDocx);

            $label = LetterCatalogue::KINDS[$kind];
            $document = $this->storeGeneratedFile($matter, $user, $destDocx, $label.'.docx');
            @unlink($destDocx);

            $letter = MatterLetter::create([
                'firm_id' => $matter->firm_id,
                'matter_id' => $matter->id,
                'kind' => $kind,
                'document_id' => $document->id,
                'template_id' => $template?->id,
                'used_sample_template' => $usedSample,
                'status' => MatterLetter::STATUS_DRAFT,
            ]);

            $this->audit($user, $letter, 'letter_prepared', [
                'used_sample_template' => $usedSample,
                'template_id' => $template?->id,
                'document_id' => $document->id,
            ]);
        } finally {
            if ($samplePath && is_file($samplePath)) {
                @unlink($samplePath);
            }
        }
    }

    private function prepareChaserIfDue(MatterLetter $letter, ?User $actor): bool
    {
        if (! $this->chaserIsDue($letter)) {
            return false;
        }

        $matter = $letter->matter()->first();
        if (! $matter) {
            return false;
        }

        $matter->loadMissing(['contacts', 'responsibleUser', 'firm']);
        $uploaderId = $actor?->id ?? $letter->sent_by_id ?? $letter->posted_by_id ?? $matter->responsible_user_id;
        if (! $uploaderId) {
            return false;
        }

        $uploader = User::where('id', $uploaderId)->where('firm_id', $matter->firm_id)->first();
        if (! $uploader) {
            return false;
        }

        $number = $letter->chasers_prepared + 1;
        $label = LetterCatalogue::KINDS[$letter->kind] ?? 'Letter';
        $client = $matter->primaryClientContact();
        $sentOn = ($letter->sent_at ?? $letter->posted_at)?->timezone('Europe/London')->format('d.m.Y');

        $path = tempnam(sys_get_temp_dir(), 'chaser');
        if ($path === false) {
            return false;
        }
        $docx = $path.'.docx';
        @unlink($path);

        LetterDocx::writeLines([
            'Chaser '.$number.' — '.$label,
            'Date: '.now()->timezone('Europe/London')->format('d.m.Y'),
            'Firm: '.LetterCatalogue::clean((string) $matter->firm?->name),
            'Client: '.LetterCatalogue::clean($client?->full_name ?: (string) $client?->name),
            'Client reference: '.LetterCatalogue::clean((string) ($client?->reference ?? '')),
            'Matter: '.LetterCatalogue::clean((string) $matter->name),
            'Reference: '.LetterCatalogue::clean((string) $matter->matter_number),
            'This is a reminder about the '.$label.($sentOn ? ' sent on '.$sentOn : '').'.',
            'Please sign it and return a copy. This reminder is only emailed when a member of staff clicks Send.',
            'You can download this file, change the wording, and upload your version before sending.',
        ], $docx);

        $document = $this->storeGeneratedFile($matter, $uploader, $docx, 'Chaser '.$number.' - '.$label.'.docx');
        @unlink($docx);

        $letter->update([
            'chaser_document_id' => $document->id,
            'chaser_pending' => true,
            'chasers_prepared' => $number,
            'chaser_prepared_at' => now(),
        ]);

        $this->audit(null, $letter->fresh(), 'chaser_prepared', [
            'chaser_number' => $number,
            'document_id' => $document->id,
        ]);

        return true;
    }

    private function chaserIsDue(MatterLetter $letter): bool
    {
        if ($letter->chaser_pending || $letter->status === MatterLetter::STATUS_SIGNED) {
            return false;
        }

        if (! in_array($letter->status, [MatterLetter::STATUS_SENT, MatterLetter::STATUS_POSTED], true)) {
            return false;
        }

        if ($letter->chasers_sent >= self::MAX_CHASERS) {
            return false;
        }

        $anchor = $letter->last_chaser_sent_at ?? $letter->sent_at ?? $letter->posted_at;
        if (! $anchor) {
            return false;
        }

        return $anchor->copy()->addDays(self::CHASER_AFTER_DAYS)->lte(now());
    }

    private function ensureDraft(MatterLetter $letter): void
    {
        if ($letter->status !== MatterLetter::STATUS_DRAFT) {
            throw new LetterActionException('This letter has already been sent or posted.');
        }
    }

    private function matterFor(MatterLetter $letter): Matter
    {
        $matter = $letter->matter()->first();
        if (! $matter || $matter->firm_id !== $letter->firm_id) {
            throw new LetterActionException('The matter for this letter could not be found.');
        }

        $matter->loadMissing(['contacts', 'responsibleUser', 'firm']);

        return $matter;
    }

    private function storeGeneratedFile(Matter $matter, User $user, string $absolutePath, string $name): Document
    {
        $relative = 'documents/'.$matter->firm_id.'/'.$matter->id.'/'.Str::uuid().'.docx';
        Storage::disk('local')->put($relative, file_get_contents($absolutePath) ?: '');

        return $this->makeDocument($matter, $user, $relative, $name, LetterDocx::MIME, (int) filesize($absolutePath), null);
    }

    private function storeUploadedFile(
        Matter $matter,
        User $user,
        UploadedFile $file,
        string $name,
        ?Document $previous,
        ?string $mime = null,
    ): Document {
        $extension = strtolower($file->getClientOriginalExtension()) ?: 'docx';
        $relative = 'documents/'.$matter->firm_id.'/'.$matter->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($relative, file_get_contents($file->getRealPath()) ?: '');

        return $this->makeDocument(
            $matter,
            $user,
            $relative,
            $name,
            $mime ?: ($file->getMimeType() ?: LetterDocx::MIME),
            (int) $file->getSize(),
            $previous,
        );
    }

    private function makeDocument(
        Matter $matter,
        User $user,
        string $relativePath,
        string $name,
        string $mime,
        int $size,
        ?Document $previous,
    ): Document {
        $folder = ($matter->name ?: $matter->matter_number).'/Letters';

        return Document::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'parent_id' => $previous?->id,
            'name' => $name,
            'original_name' => $name,
            's3_key' => $relativePath,
            'folder' => $folder,
            'version' => $previous ? ((int) $previous->version + 1) : 1,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'is_client_visible' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function audit(?User $user, MatterLetter $letter, string $event, array $properties = []): void
    {
        $logger = activity()
            ->performedOn($letter)
            ->withProperties($properties + [
                'matter_id' => $letter->matter_id,
                'kind' => $letter->kind,
            ]);

        if ($user) {
            $logger->causedBy($user);
        }

        $logger->log($event);
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            MatterLetter::STATUS_DRAFT => 'Draft prepared',
            MatterLetter::STATUS_SENT => 'Sent',
            MatterLetter::STATUS_POSTED => 'Posted',
            MatterLetter::STATUS_SIGNED => 'Signed copy received',
            default => $status,
        };
    }
}
