<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Matter;
use App\Models\User;
use App\Support\DocumentMediaType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class ZipFolderImporter
{
    public const SOURCE = 'zip_import';

    public const MAX_ZIP_BYTES = 50 * 1024 * 1024;

    public const MAX_FILES = 400;

    public const MAX_EXTRACTED_BYTES = 150 * 1024 * 1024;

    /**
     * @return array<string, mixed>
     */
    public function preview(User $user, UploadedFile $file): array
    {
        $this->assertZip($file);
        $parsed = $this->readArchive($file->getRealPath());

        $batch = ImportBatch::create([
            'firm_id' => $user->firm_id,
            'user_id' => $user->id,
            'type' => 'zip_folder',
            'source' => 'zip',
            'original_filename' => basename(str_replace('\\', '/', $file->getClientOriginalName())),
            'status' => 'validated',
            'duplicate_mode' => 'skip',
            'dry_run' => true,
            'total_rows' => count($parsed['documents']),
            'processed_rows' => count($parsed['documents']),
            'created_count' => count($parsed['clients']) + count($parsed['matters']) + count($parsed['documents']),
        ]);

        $path = $file->storeAs('imports/'.$user->firm_id.'/'.$batch->id, 'source.zip', 'local');
        $batch->forceFill([
            'stored_path' => $path,
            'headers' => $parsed,
        ])->save();

        activity('import')
            ->causedBy($user)
            ->performedOn($batch)
            ->withProperties(['file' => $batch->original_filename, 'source' => self::SOURCE])
            ->log('Previewed a ZIP folder import');

        return $this->present($batch, $parsed);
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(User $user, ImportBatch $batch): array
    {
        abort_unless($batch->firm_id === $user->firm_id, 404);
        abort_unless($batch->type === 'zip_folder', 404);
        abort_if($batch->status === 'completed' && ! $batch->dry_run, 409, 'This ZIP has already been imported.');

        $absolute = Storage::disk('local')->path((string) $batch->stored_path);
        $parsed = $this->readArchive($absolute);
        $created = ['clients' => 0, 'matters' => 0, 'documents' => 0];

        foreach ($parsed['clients'] as $clientRow) {
            $client = $this->findOrCreateClient($user, $clientRow['name']);
            if ($client->wasRecentlyCreated) {
                $created['clients']++;
            }

            foreach ($clientRow['matters'] as $matterRow) {
                $matter = $this->findOrCreateMatter($user, $client, $matterRow['name']);
                if ($matter->wasRecentlyCreated) {
                    $created['matters']++;
                    app(MatterLetterService::class)->prepareForNewMatter($matter, $user);
                }

                foreach ($matterRow['documents'] as $documentRow) {
                    $this->storeDocument($user, $matter, $absolute, $documentRow);
                    $created['documents']++;
                }
            }
        }

        $batch->forceFill([
            'status' => 'completed',
            'dry_run' => false,
            'created_count' => $created['clients'] + $created['matters'] + $created['documents'],
            'completed_at' => now(),
            'headers' => $parsed,
        ])->save();

        activity('import')
            ->causedBy($user)
            ->performedOn($batch)
            ->withProperties(['source' => self::SOURCE] + $created)
            ->log('Imported a ZIP folder');

        return [
            'batch_id' => $batch->id,
            'created' => $created,
            'preview' => $parsed,
        ];
    }

    /**
     * @return array{clients: list<array<string, mixed>>, matters: list<array<string, mixed>>, documents: list<array<string, mixed>>, skipped: list<string>}
     */
    public function readArchive(string $absolutePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($absolutePath) !== true) {
            throw new \RuntimeException('That ZIP file could not be read.');
        }

        $clients = [];
        $skipped = [];
        $documents = [];
        $extracted = 0;
        $files = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if ($this->unsafePath($name)) {
                $zip->close();
                throw new \RuntimeException('The ZIP contains an unsafe path and was refused.');
            }
            if (str_starts_with($name, '__MACOSX/') || str_ends_with(strtolower($name), '.ds_store')) {
                continue;
            }

            $files++;
            if ($files > self::MAX_FILES) {
                $zip->close();
                throw new \RuntimeException('The ZIP has more than '.self::MAX_FILES.' files.');
            }

            $size = (int) ($stat['size'] ?? 0);
            $extracted += $size;
            if ($extracted > self::MAX_EXTRACTED_BYTES) {
                $zip->close();
                throw new \RuntimeException('The unpacked ZIP is larger than the safe limit.');
            }

            $parts = array_values(array_filter(explode('/', $name), fn ($part) => $part !== '' && $part !== '.'));
            if ($parts === []) {
                continue;
            }

            $filename = array_pop($parts);
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! in_array($extension, DocumentMediaType::ALLOWED_EXTENSIONS, true) || $extension === 'zip') {
                $skipped[] = $name.' was skipped because that file type cannot be stored.';
                continue;
            }

            if (count($parts) >= 2) {
                $clientName = $parts[0];
                $matterName = $parts[1];
            } elseif (count($parts) === 1) {
                $clientName = $parts[0];
                $matterName = 'General file';
            } else {
                $clientName = pathinfo($filename, PATHINFO_FILENAME) ?: 'Imported client';
                $matterName = 'General file';
            }

            $clients[$clientName] ??= ['name' => $clientName, 'matters' => []];
            $clients[$clientName]['matters'][$matterName] ??= ['name' => $matterName, 'documents' => []];
            $doc = [
                'path' => $name,
                'filename' => $filename,
                'size' => $size,
                'client' => $clientName,
                'matter' => $matterName,
            ];
            $clients[$clientName]['matters'][$matterName]['documents'][] = $doc;
            $documents[] = $doc;
        }

        $zip->close();

        $clientList = [];
        $matterList = [];
        foreach ($clients as $client) {
            $matters = array_values($client['matters']);
            $clientList[] = ['name' => $client['name'], 'matters' => $matters];
            foreach ($matters as $matter) {
                $matterList[] = [
                    'client' => $client['name'],
                    'name' => $matter['name'],
                    'documents' => count($matter['documents']),
                ];
            }
        }

        return [
            'clients' => $clientList,
            'matters' => $matterList,
            'documents' => $documents,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    public function present(ImportBatch $batch, array $parsed): array
    {
        return [
            'batch_id' => $batch->id,
            'filename' => $batch->original_filename,
            'clients' => $parsed['clients'],
            'matters' => $parsed['matters'],
            'documents' => $parsed['documents'],
            'skipped' => $parsed['skipped'],
            'counts' => [
                'clients' => count($parsed['clients']),
                'matters' => count($parsed['matters']),
                'documents' => count($parsed['documents']),
            ],
        ];
    }

    private function assertZip(UploadedFile $file): void
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension !== 'zip') {
            throw new \RuntimeException('Upload a .zip archive.');
        }
        if ($file->getSize() > self::MAX_ZIP_BYTES) {
            throw new \RuntimeException('The ZIP must be 50 MB or smaller.');
        }
    }

    private function unsafePath(string $name): bool
    {
        if (str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('/^[a-zA-Z]:/', $name)) {
            return true;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                return true;
            }
        }

        return false;
    }

    private function findOrCreateClient(User $user, string $name): Contact
    {
        $existing = Contact::where('firm_id', $user->firm_id)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();
        if ($existing) {
            return $existing;
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $last = count($parts) > 1 ? array_pop($parts) : ($parts[0] ?? $name);
        $first = count($parts) > 0 ? implode(' ', $parts) : null;

        $contact = Contact::create([
            'firm_id' => $user->firm_id,
            'type' => 'individual',
            'first_name' => $first,
            'last_name' => $last,
            'name' => $name,
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);

        activity('import')
            ->causedBy($user)
            ->performedOn($contact)
            ->withProperties(['source' => self::SOURCE, 'kind' => 'client'])
            ->log('Imported client via '.self::SOURCE);

        return $contact;
    }

    private function findOrCreateMatter(User $user, Contact $client, string $name): Matter
    {
        $existing = Matter::where('firm_id', $user->firm_id)
            ->where('name', $name)
            ->whereHas('contacts', fn ($q) => $q->where('contacts.id', $client->id))
            ->first();
        if ($existing) {
            return $existing;
        }

        $matter = Matter::create([
            'firm_id' => $user->firm_id,
            'matter_number' => app(MatterReferenceGenerator::class)->next($user->firm_id, $client->id, $user->id),
            'name' => $name,
            'status' => 'open',
            'priority' => 'medium',
            'practice_area' => 'custom',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $user->id,
            'opened_at' => now(),
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);
        $matter->assignees()->syncWithoutDetaching([$user->id]);
        $matter->contacts()->attach($client->id, ['role' => 'client']);

        activity('import')
            ->causedBy($user)
            ->performedOn($matter)
            ->withProperties(['source' => self::SOURCE, 'kind' => 'matter'])
            ->log('Imported matter via '.self::SOURCE);

        return $matter;
    }

    /**
     * @param  array<string, mixed>  $documentRow
     */
    private function storeDocument(User $user, Matter $matter, string $zipPath, array $documentRow): void
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $bytes = $zip->getFromName($documentRow['path']);
        $zip->close();
        if (! is_string($bytes)) {
            return;
        }

        $filename = (string) $documentRow['filename'];
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $tmp = tempnam(sys_get_temp_dir(), 'zip-doc');
        file_put_contents($tmp, $bytes);
        $mime = mime_content_type($tmp) ?: 'application/octet-stream';
        @unlink($tmp);
        if (! DocumentMediaType::isStorable($mime)) {
            return;
        }

        $relative = 'documents/'.$matter->firm_id.'/'.$matter->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($relative, $bytes);

        $document = Document::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => $filename,
            'original_name' => $filename,
            's3_key' => $relative,
            'folder' => $matter->name ?: $matter->matter_number,
            'version' => 1,
            'mime_type' => $mime,
            'size_bytes' => strlen($bytes),
            'is_client_visible' => false,
            'imported_via' => self::SOURCE,
            'imported_at' => now(),
        ]);

        activity('import')
            ->causedBy($user)
            ->performedOn($document)
            ->withProperties(['source' => self::SOURCE, 'kind' => 'document'])
            ->log('Imported document via '.self::SOURCE);
    }
}
