<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Document;
use App\Models\Matter;
use App\Models\User;
use App\Support\DocumentMediaType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BulkUploadService
{
    public const SOURCE = 'bulk_api';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(User $user, array $payload, bool $dryRun, ?UploadedFile $multipart = null): array
    {
        $firmId = (string) $user->firm_id;
        $clients = array_values($payload['clients'] ?? []);
        $matters = array_values($payload['matters'] ?? []);
        $documents = array_values($payload['documents'] ?? []);

        $preview = [
            'dry_run' => $dryRun,
            'clients' => [],
            'matters' => [],
            'documents' => [],
        ];

        $clientMap = [];

        foreach ($clients as $index => $row) {
            $preview['clients'][] = $this->planClient($firmId, $user, is_array($row) ? $row : [], $index, $dryRun, $clientMap);
        }

        foreach ($matters as $index => $row) {
            $preview['matters'][] = $this->planMatter($firmId, $user, is_array($row) ? $row : [], $index, $dryRun, $clientMap);
        }

        foreach ($documents as $index => $row) {
            $preview['documents'][] = $this->planDocument($firmId, $user, is_array($row) ? $row : [], $index, $dryRun, $multipart);
        }

        if ($multipart && $documents === []) {
            $preview['documents'][] = $this->planDocument($firmId, $user, [
                'matter_reference' => $payload['matter_reference'] ?? null,
                'client_reference' => $payload['client_reference'] ?? null,
                'filename' => $multipart->getClientOriginalName(),
            ], 0, $dryRun, $multipart);
        }

        return $preview;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, Contact>  $clientMap
     * @return array<string, mixed>
     */
    private function planClient(string $firmId, User $user, array $row, int $index, bool $dryRun, array &$clientMap): array
    {
        $reference = $this->text($row['reference'] ?? null);
        $email = $this->text($row['email'] ?? null);
        $email = $email ? strtolower($email) : null;
        $type = in_array(($row['type'] ?? 'individual'), ['individual', 'company'], true) ? ($row['type'] ?? 'individual') : 'individual';
        $name = $this->clientName($row, $type);

        if ($name === '') {
            return $this->fail('client', $index, 'Each client needs a name.');
        }
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail('client', $index, 'The email address is not valid.');
        }

        $existing = $this->findClient($firmId, $reference, $email);
        if (is_string($existing)) {
            return $this->fail('client', $index, $existing);
        }

        if ($existing) {
            $clientMap[$existing->reference ?: $existing->id] = $existing;
            if ($email) {
                $clientMap['email:'.$email] = $existing;
            }

            return [
                'index' => $index,
                'action' => 'matched',
                'id' => $existing->id,
                'reference' => $existing->reference,
                'name' => $existing->name,
                'message' => 'Matched existing client '.$existing->name.($existing->reference ? ' ('.$existing->reference.')' : '').'.',
            ];
        }

        if ($dryRun) {
            $tempRef = $reference ?: 'CL-preview-'.($index + 1);
            $clientMap[$tempRef] = null;
            if ($email) {
                $clientMap['email:'.$email] = null;
            }

            return [
                'index' => $index,
                'action' => 'create',
                'reference' => $reference ?: '(CL- number assigned on commit)',
                'name' => $name,
                'message' => 'Would create client '.$name.'.',
            ];
        }

        $contact = Contact::create([
            'firm_id' => $firmId,
            'type' => $type,
            'reference' => $reference,
            'prefix' => $this->text($row['prefix'] ?? null),
            'first_name' => $this->text($row['first_name'] ?? null),
            'middle_name' => $this->text($row['middle_name'] ?? null),
            'last_name' => $this->text($row['last_name'] ?? null),
            'name' => $name,
            'email' => $email,
            'phone' => $this->text($row['phone'] ?? null),
            'company_number' => $this->text($row['company_number'] ?? null),
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);

        $clientMap[$contact->reference] = $contact;
        if ($email) {
            $clientMap['email:'.$email] = $contact;
        }

        $this->audit($user, $contact, 'client', self::SOURCE);

        return [
            'index' => $index,
            'action' => 'created',
            'id' => $contact->id,
            'reference' => $contact->reference,
            'name' => $contact->name,
            'message' => 'Created client '.$contact->name.' ('.$contact->reference.').',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, Contact|null>  $clientMap
     * @return array<string, mixed>
     */
    private function planMatter(string $firmId, User $user, array $row, int $index, bool $dryRun, array &$clientMap): array
    {
        $name = $this->text($row['name'] ?? null);
        if (! $name) {
            return $this->fail('matter', $index, 'Each matter needs a name.');
        }

        $reference = $this->text($row['reference'] ?? $row['matter_number'] ?? null);
        $clientRef = $this->text($row['client_reference'] ?? null);
        $clientEmail = $this->text($row['client_email'] ?? null);
        $clientEmail = $clientEmail ? strtolower($clientEmail) : null;

        $client = $this->resolveClient($firmId, $clientRef, $clientEmail, $clientMap);
        if (! $client && ! $dryRun) {
            return $this->fail('matter', $index, 'Link the matter to a client reference or email that exists in this firm.');
        }
        if (! $client && $dryRun && ! $clientRef && ! $clientEmail) {
            return $this->fail('matter', $index, 'Each matter needs a client reference or client email.');
        }

        if ($reference) {
            $existing = Matter::where('firm_id', $firmId)->whereRaw('LOWER(matter_number) = ?', [strtolower($reference)])->first();
            if ($existing) {
                return [
                    'index' => $index,
                    'action' => 'matched',
                    'id' => $existing->id,
                    'reference' => $existing->matter_number,
                    'name' => $existing->name,
                    'message' => 'Matched existing matter '.$existing->matter_number.'.',
                ];
            }
        }

        $practice = $this->text($row['practice_area'] ?? $row['matter_type'] ?? null) ?: 'custom';
        $allowed = ['conveyancing', 'family_law', 'litigation', 'employment', 'wills_probate', 'corporate', 'immigration', 'criminal', 'personal_injury', 'discrimination', 'civil_litigation', 'custom', 'sar'];
        if (! in_array($practice, $allowed, true)) {
            $practice = 'custom';
        }

        if ($dryRun) {
            return [
                'index' => $index,
                'action' => 'create',
                'reference' => $reference ?: '(firm matter reference assigned on commit)',
                'name' => $name,
                'client_reference' => $client?->reference ?: $clientRef,
                'message' => 'Would create matter '.$name.'.',
            ];
        }

        $matterNumber = $reference ?: app(MatterReferenceGenerator::class)->next($firmId, $client->id, $user->id);
        $matter = Matter::create([
            'firm_id' => $firmId,
            'matter_number' => $matterNumber,
            'name' => $name,
            'description' => $this->text($row['description'] ?? null),
            'status' => 'open',
            'priority' => 'medium',
            'practice_area' => $practice,
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $user->id,
            'opened_at' => now(),
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);
        $matter->assignees()->syncWithoutDetaching([$user->id]);
        $matter->contacts()->attach($client->id, ['role' => 'client']);

        app(MatterLetterService::class)->prepareForNewMatter($matter, $user);
        $this->audit($user, $matter, 'matter', self::SOURCE);

        return [
            'index' => $index,
            'action' => 'created',
            'id' => $matter->id,
            'reference' => $matter->matter_number,
            'name' => $matter->name,
            'message' => 'Created matter '.$matter->name.' ('.$matter->matter_number.').',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function planDocument(string $firmId, User $user, array $row, int $index, bool $dryRun, ?UploadedFile $multipart): array
    {
        $filename = $this->text($row['filename'] ?? $row['name'] ?? null) ?: ($multipart?->getClientOriginalName());
        if (! $filename) {
            return $this->fail('document', $index, 'Each document needs a file name.');
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($extension, DocumentMediaType::ALLOWED_EXTENSIONS, true)) {
            return $this->fail('document', $index, 'That file type cannot be stored.');
        }

        $matter = $this->findMatter($firmId, $this->text($row['matter_reference'] ?? null), $this->text($row['matter_id'] ?? null));
        if (! $matter && ! $dryRun) {
            return $this->fail('document', $index, 'Attach the document to a matter reference in this firm.');
        }

        $bytes = null;
        if ($multipart && ($row['filename'] ?? null) === null) {
            $bytes = file_get_contents($multipart->getRealPath()) ?: '';
        } elseif (! empty($row['content_base64'])) {
            $decoded = base64_decode((string) $row['content_base64'], true);
            if ($decoded === false) {
                return $this->fail('document', $index, 'The document content is not valid base64.');
            }
            $bytes = $decoded;
        } elseif ($multipart) {
            $bytes = file_get_contents($multipart->getRealPath()) ?: '';
        }

        if ($bytes === null && ! $dryRun) {
            return $this->fail('document', $index, 'Send the document as a file upload or as base64.');
        }

        $max = 20 * 1024 * 1024;
        if (is_string($bytes) && strlen($bytes) > $max) {
            return $this->fail('document', $index, 'Each document must be 20 MB or smaller.');
        }

        if (is_string($bytes)) {
            $tmp = tempnam(sys_get_temp_dir(), 'bulk-doc');
            file_put_contents($tmp, $bytes);
            $mime = mime_content_type($tmp) ?: 'application/octet-stream';
            @unlink($tmp);
            if (! DocumentMediaType::isStorable($mime)) {
                return $this->fail('document', $index, 'That file appears to contain web page or script content and cannot be stored.');
            }
        }

        if ($dryRun) {
            return [
                'index' => $index,
                'action' => 'create',
                'filename' => $filename,
                'matter_reference' => $matter?->matter_number ?: ($row['matter_reference'] ?? null),
                'message' => 'Would attach '.$filename.($matter ? ' to '.$matter->matter_number : '').'.',
            ];
        }

        $relative = 'documents/'.$firmId.'/'.$matter->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($relative, $bytes);

        $document = Document::create([
            'firm_id' => $firmId,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => $filename,
            'original_name' => $filename,
            's3_key' => $relative,
            'folder' => $matter->name ?: $matter->matter_number,
            'version' => 1,
            'mime_type' => $mime ?? 'application/octet-stream',
            'size_bytes' => strlen($bytes),
            'is_client_visible' => false,
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);

        $this->audit($user, $document, 'document', self::SOURCE);

        return [
            'index' => $index,
            'action' => 'created',
            'id' => $document->id,
            'filename' => $filename,
            'matter_reference' => $matter->matter_number,
            'message' => 'Attached '.$filename.' to '.$matter->matter_number.'.',
        ];
    }

    private function findClient(string $firmId, ?string $reference, ?string $email): Contact|string|null
    {
        $byRef = $reference
            ? Contact::where('firm_id', $firmId)->whereRaw('LOWER(reference) = ?', [strtolower($reference)])->first()
            : null;
        $byEmail = null;
        if ($email) {
            $matches = Contact::where('firm_id', $firmId)->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
            if ($matches->count() > 1 && ! $byRef) {
                return 'That email matches more than one client. Use the client reference.';
            }
            $byEmail = $matches->first();
        }
        if ($byRef && $byEmail && $byRef->id !== $byEmail->id) {
            return 'The reference and email belong to different clients.';
        }

        return $byRef ?? $byEmail;
    }

    /**
     * @param  array<string, Contact|null>  $clientMap
     */
    private function resolveClient(string $firmId, ?string $reference, ?string $email, array $clientMap): ?Contact
    {
        if ($reference && array_key_exists($reference, $clientMap) && $clientMap[$reference] instanceof Contact) {
            return $clientMap[$reference];
        }
        if ($email && isset($clientMap['email:'.$email]) && $clientMap['email:'.$email] instanceof Contact) {
            return $clientMap['email:'.$email];
        }

        $found = $this->findClient($firmId, $reference, $email);

        return $found instanceof Contact ? $found : null;
    }

    private function findMatter(string $firmId, ?string $reference, ?string $id): ?Matter
    {
        if ($id) {
            return Matter::where('firm_id', $firmId)->whereKey($id)->first();
        }
        if ($reference) {
            return Matter::where('firm_id', $firmId)->whereRaw('LOWER(matter_number) = ?', [strtolower($reference)])->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function clientName(array $row, string $type): string
    {
        if ($type === 'company') {
            return trim((string) ($row['name'] ?? $row['company_name'] ?? ''));
        }

        $composed = trim(implode(' ', array_filter([
            $this->text($row['prefix'] ?? null),
            $this->text($row['first_name'] ?? null),
            $this->text($row['middle_name'] ?? null),
            $this->text($row['last_name'] ?? null),
        ])));

        return $composed !== '' ? $composed : trim((string) ($row['name'] ?? ''));
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function fail(string $kind, int $index, string $message): array
    {
        return [
            'index' => $index,
            'action' => 'failed',
            'kind' => $kind,
            'message' => $message,
        ];
    }

    private function audit(User $user, Contact|Matter|Document $record, string $kind, string $source): void
    {
        activity('import')
            ->causedBy($user)
            ->performedOn($record)
            ->withProperties([
                'source' => $source,
                'kind' => $kind,
                'imported_at' => now()->toIso8601String(),
            ])
            ->log('Imported '.$kind.' via '.$source);
    }
}
