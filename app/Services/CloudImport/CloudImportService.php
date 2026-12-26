<?php

namespace App\Services\CloudImport;

use App\Exceptions\MicrosoftGraphException;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Matter;
use App\Models\User;
use App\Models\UserCloudConnection;
use App\Support\DocumentMediaType;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CloudImportService
{
    public const MAX_PREVIEW_FILES = 200;

    public function __construct(private MicrosoftCloudGraphService $graph) {}

    public function connectionFor(User $user): ?UserCloudConnection
    {
        return UserCloudConnection::query()
            ->where('user_id', $user->id)
            ->where('firm_id', $user->firm_id)
            ->where('provider', 'microsoft')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function browse(User $user, array $input): array
    {
        $connection = $this->requireConnection($user);
        $source = $input['source'] ?? 'onedrive';
        $itemId = $this->optionalId($input['item_id'] ?? null);
        $driveId = $this->optionalId($input['drive_id'] ?? null);
        $siteId = $this->optionalId($input['site_id'] ?? null);

        if ($source === 'sharepoint' && $siteId === null) {
            return [
                'source' => 'sharepoint',
                'view' => 'sites',
                'breadcrumbs' => [['id' => null, 'name' => 'SharePoint sites']],
                'items' => array_map(fn (array $site) => [
                    'id' => $site['id'] ?? '',
                    'name' => $site['displayName'] ?? $site['name'] ?? 'Site',
                    'kind' => 'site',
                    'size' => null,
                    'modified_at' => null,
                ], $this->graph->listSites($connection)),
            ];
        }

        if ($source === 'sharepoint' && $driveId === null) {
            return [
                'source' => 'sharepoint',
                'view' => 'drives',
                'site_id' => $siteId,
                'breadcrumbs' => [
                    ['id' => null, 'name' => 'SharePoint sites'],
                    ['id' => $siteId, 'name' => 'Document libraries'],
                ],
                'items' => array_map(fn (array $drive) => [
                    'id' => $drive['id'] ?? '',
                    'name' => $drive['name'] ?? 'Documents',
                    'kind' => 'drive',
                    'size' => null,
                    'modified_at' => null,
                ], $this->graph->listSiteDrives($connection, (string) $siteId)),
            ];
        }

        $children = $this->graph->listDriveChildren(
            $connection,
            $itemId,
            $source === 'sharepoint' ? $driveId : null,
        );

        $crumbs = [['id' => null, 'name' => $source === 'sharepoint' ? 'Document library' : 'My Drive']];
        if ($itemId) {
            $folder = $this->graph->getItem($connection, $itemId, $source === 'sharepoint' ? $driveId : null);
            $crumbs[] = ['id' => $itemId, 'name' => $folder['name'] ?? 'Folder'];
        }

        return [
            'source' => $source,
            'view' => 'folder',
            'site_id' => $siteId,
            'drive_id' => $driveId,
            'item_id' => $itemId,
            'breadcrumbs' => $crumbs,
            'items' => array_map(fn (array $row) => $this->presentItem($row), $children),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(User $user, array $input): array
    {
        $connection = $this->requireConnection($user);
        $files = $this->collectFiles($connection, $input);
        $matters = Matter::query()->where('firm_id', $user->firm_id)->orderBy('name')->get(['id', 'firm_id', 'name', 'matter_number', 'status']);
        $contacts = Contact::query()->where('firm_id', $user->firm_id)->orderBy('name')->get(['id', 'name']);

        $rows = [];
        foreach ($files as $file) {
            $rows[] = $this->previewRow($user, $file, $matters, $contacts);
        }

        return [
            'files' => $rows,
            'matters' => $matters->map(fn (Matter $matter) => [
                'id' => $matter->id,
                'name' => $matter->name,
                'matter_number' => $matter->matter_number,
            ])->values(),
            'counts' => [
                'ready' => collect($rows)->where('status', 'ready')->count(),
                'duplicate' => collect($rows)->where('status', 'duplicate')->count(),
                'unsupported' => collect($rows)->where('status', 'unsupported')->count(),
                'unmatched' => collect($rows)->where('status', 'unmatched')->count(),
                'too_large' => collect($rows)->where('status', 'too_large')->count(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function import(User $user, array $input): array
    {
        $connection = $this->requireConnection($user);
        $items = $input['items'] ?? [];
        if (! is_array($items) || $items === []) {
            throw new MicrosoftGraphException('Choose at least one file to import.');
        }

        $imported = 0;
        $skipped = 0;
        $matterIds = [];
        $source = ($input['source'] ?? 'onedrive') === 'sharepoint' ? 'SharePoint' : 'OneDrive';

        foreach ($items as $item) {
            if (! is_array($item) || ! empty($item['skip'])) {
                $skipped++;
                continue;
            }

            $itemId = $this->optionalId($item['id'] ?? null);
            $driveId = $this->optionalId($item['drive_id'] ?? null);
            $matterId = $item['matter_id'] ?? null;
            if (! $itemId || ! is_string($matterId)) {
                $skipped++;
                continue;
            }

            $matter = Matter::query()->where('firm_id', $user->firm_id)->where('id', $matterId)->first();
            if (! $matter) {
                $skipped++;
                continue;
            }

            $remote = $this->graph->getItem($connection, $itemId, $driveId);
            if (! empty($remote['folder'])) {
                $skipped++;
                continue;
            }

            $originalName = $this->sanitizeFilename((string) ($remote['name'] ?? 'upload'));
            $size = (int) ($remote['size'] ?? 0);
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

            if (! in_array($extension, DocumentMediaType::ALLOWED_EXTENSIONS, true) || $size > MicrosoftCloudGraphService::MAX_BYTES) {
                $skipped++;
                continue;
            }

            if ($this->isDuplicate($matter, $originalName, $size)) {
                $skipped++;
                continue;
            }

            $bytes = $this->graph->download($connection, $itemId, $driveId);
            $tmp = tempnam(sys_get_temp_dir(), 'cloud');
            file_put_contents($tmp, $bytes);
            $sniffed = mime_content_type($tmp) ?: 'application/octet-stream';
            if (! DocumentMediaType::isStorable($sniffed)) {
                @unlink($tmp);
                $skipped++;
                continue;
            }

            $path = 'documents/'.$user->firm_id.'/'.$matter->id.'/'.Str::uuid()->toString();
            Storage::disk('local')->put($path, $bytes);
            @unlink($tmp);

            Document::create([
                'firm_id' => $user->firm_id,
                'matter_id' => $matter->id,
                'uploaded_by_id' => $user->id,
                'name' => $originalName,
                'original_name' => $originalName,
                's3_key' => $path,
                'folder' => $matter->name ?: $matter->matter_number,
                'mime_type' => $sniffed,
                'size_bytes' => strlen($bytes),
                'imported_via' => 'cloud_import',
                'imported_at' => now(),
                'version' => 1,
                'is_client_visible' => false,
            ]);

            $imported++;
            $matterIds[$matter->id] = $matter->matter_number ?: $matter->name;
        }

        activity()
            ->causedBy($user)
            ->withProperties([
                'source' => $source,
                'imported' => $imported,
                'skipped' => $skipped,
                'matters' => array_values($matterIds),
            ])
            ->log('cloud_import');

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'matters' => array_values($matterIds),
            'source' => $source,
        ];
    }

    public function sanitizeFilename(string $name): string
    {
        $safe = basename(str_replace('\\', '/', $name));
        $safe = preg_replace('/[\r\n]+/', ' ', $safe) ?? '';
        $safe = str_replace(["'", '"', '\\'], ['’', '”', ''], $safe);
        $safe = preg_replace('/[\x00-\x1F\x7F]/', '', $safe) ?? '';
        $safe = preg_replace('/[\s.]+$/u', '', trim($safe)) ?? '';

        return $safe !== '' ? $safe : 'upload';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private function collectFiles(UserCloudConnection $connection, array $input): array
    {
        $source = $input['source'] ?? 'onedrive';
        $driveId = $source === 'sharepoint' ? $this->optionalId($input['drive_id'] ?? null) : null;
        $files = [];

        $selected = $input['item_ids'] ?? [];
        if (is_array($selected) && $selected !== []) {
            foreach ($selected as $id) {
                $itemId = $this->optionalId($id);
                if (! $itemId) {
                    continue;
                }
                $item = $this->graph->getItem($connection, $itemId, $driveId);
                if (! empty($item['folder'])) {
                    foreach ($this->graph->listDriveChildren($connection, $itemId, $driveId) as $child) {
                        if (empty($child['folder'])) {
                            $files[] = $this->fileRecord($child, $driveId, (string) ($item['name'] ?? ''));
                        }
                    }
                } else {
                    $files[] = $this->fileRecord($item, $driveId, '');
                }
                if (count($files) >= self::MAX_PREVIEW_FILES) {
                    break;
                }
            }

            return $files;
        }

        $folderId = $this->optionalId($input['folder_id'] ?? null);
        $folderName = '';
        if ($folderId) {
            $folder = $this->graph->getItem($connection, $folderId, $driveId);
            $folderName = (string) ($folder['name'] ?? '');
        }

        foreach ($this->graph->listDriveChildren($connection, $folderId, $driveId) as $child) {
            if (! empty($child['folder'])) {
                continue;
            }
            $files[] = $this->fileRecord($child, $driveId, $folderName);
            if (count($files) >= self::MAX_PREVIEW_FILES) {
                break;
            }
        }

        return $files;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Matter>  $matters
     * @param  \Illuminate\Support\Collection<int, Contact>  $contacts
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    private function previewRow(User $user, array $file, $matters, $contacts): array
    {
        $name = $this->sanitizeFilename((string) $file['name']);
        $size = (int) $file['size'];
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $haystack = strtolower(trim($file['folder_name'].' '.$name));

        $matchedMatter = $matters->first(function (Matter $matter) use ($haystack) {
            $number = strtolower((string) $matter->matter_number);
            $matterName = strtolower((string) $matter->name);

            return ($number !== '' && str_contains($haystack, $number))
                || ($matterName !== '' && str_contains($haystack, $matterName));
        });

        $matchedContact = null;
        if (! $matchedMatter) {
            $matchedContact = $contacts->first(function (Contact $contact) use ($haystack) {
                $contactName = strtolower((string) $contact->name);

                return $contactName !== '' && str_contains($haystack, $contactName);
            });
            if ($matchedContact) {
                $matchedMatter = Matter::query()
                    ->where('firm_id', $user->firm_id)
                    ->whereHas('contacts', fn ($q) => $q->where('contacts.id', $matchedContact->id))
                    ->orderBy('name')
                    ->first();
            }
        }

        $status = 'ready';
        $reason = null;
        if (! in_array($extension, DocumentMediaType::ALLOWED_EXTENSIONS, true)) {
            $status = 'unsupported';
            $reason = 'This file type cannot be stored.';
        } elseif ($size > MicrosoftCloudGraphService::MAX_BYTES) {
            $status = 'too_large';
            $reason = 'This file is larger than 100 MB.';
        } elseif (! $matchedMatter) {
            $status = 'unmatched';
            $reason = 'No matching matter or contact in this firm. Choose a matter or skip the file.';
        } elseif ($this->isDuplicate($matchedMatter, $name, $size)) {
            $status = 'duplicate';
            $reason = 'This matter already has a file with the same name and size.';
        }

        return [
            'id' => $file['id'],
            'drive_id' => $file['drive_id'],
            'name' => $name,
            'size' => $size,
            'size_display' => $this->sizeDisplay($size),
            'modified_at' => $file['modified_at'],
            'folder_name' => $file['folder_name'],
            'status' => $status,
            'reason' => $reason,
            'matter_id' => $matchedMatter?->id,
            'matter_label' => $matchedMatter ? trim(($matchedMatter->matter_number ? $matchedMatter->matter_number.' · ' : '').$matchedMatter->name) : null,
            'contact_name' => $matchedContact?->name,
            'skip' => in_array($status, ['duplicate', 'unsupported', 'too_large'], true),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentItem(array $row): array
    {
        $isFolder = ! empty($row['folder']);

        return [
            'id' => $row['id'] ?? '',
            'name' => $row['name'] ?? 'Untitled',
            'kind' => $isFolder ? 'folder' : 'file',
            'size' => $isFolder ? null : (int) ($row['size'] ?? 0),
            'size_display' => $isFolder ? null : $this->sizeDisplay((int) ($row['size'] ?? 0)),
            'modified_at' => $this->ukDate($row['lastModifiedDateTime'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function fileRecord(array $row, ?string $driveId, string $folderName): array
    {
        return [
            'id' => $row['id'] ?? '',
            'drive_id' => $driveId,
            'name' => $row['name'] ?? 'Untitled',
            'size' => (int) ($row['size'] ?? 0),
            'folder_name' => $folderName,
            'modified_at' => $this->ukDate($row['lastModifiedDateTime'] ?? null),
        ];
    }

    private function isDuplicate(Matter $matter, string $name, int $size): bool
    {
        return Document::query()
            ->where('firm_id', $matter->firm_id)
            ->where('matter_id', $matter->id)
            ->where('original_name', $name)
            ->where('size_bytes', $size)
            ->exists();
    }

    private function requireConnection(User $user): UserCloudConnection
    {
        $connection = $this->connectionFor($user);
        if (! $connection) {
            throw new MicrosoftGraphException('Connect Microsoft 365 before browsing OneDrive or SharePoint.');
        }

        return $connection;
    }

    private function optionalId(mixed $id): ?string
    {
        if (! is_string($id) || $id === '') {
            return null;
        }
        $this->graph->safeId($id);

        return $id;
    }

    private function sizeDisplay(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return number_format($bytes / 1048576, 1).' MB';
    }

    private function ukDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($value)->timezone('Europe/London')->format('d.m.Y');
        } catch (\Throwable) {
            return null;
        }
    }
}
