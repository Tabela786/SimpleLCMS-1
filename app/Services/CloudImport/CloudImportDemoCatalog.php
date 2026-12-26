<?php

namespace App\Services\CloudImport;

/**
 * Local dummy OneDrive / SharePoint tree for screenshots.
 * Never used outside APP_ENV=local with CLOUD_IMPORT_DEMO=true.
 */
class CloudImportDemoCatalog
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function sites(): array
    {
        return [[
            'id' => 'site-demo-firm',
            'name' => 'DemoLawFirm',
            'displayName' => 'Demo Law Firm',
            'webUrl' => 'https://demolawfirm.sharepoint.com/sites/DemoLawFirm',
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function drives(string $siteId): array
    {
        if ($siteId !== 'site-demo-firm') {
            return [];
        }

        return [[
            'id' => 'drive-demo-docs',
            'name' => 'Documents',
            'driveType' => 'documentLibrary',
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function children(?string $driveId, ?string $itemId): array
    {
        $key = ($driveId ?: 'me').':'.($itemId ?: 'root');

        return self::tree()[$key] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(?string $driveId, string $itemId): array
    {
        foreach (self::allItems() as $item) {
            if (($item['id'] ?? '') === $itemId) {
                return $item;
            }
        }

        return [
            'id' => $itemId,
            'name' => 'Unknown',
            'size' => 0,
        ];
    }

    public static function contents(?string $driveId, string $itemId): string
    {
        $item = self::item($driveId, $itemId);
        $name = (string) ($item['name'] ?? 'file.txt');

        return "Dummy import of {$name} for Demo Law Firm.\n";
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function tree(): array
    {
        return [
            'me:root' => [
                self::folder('folder-mat-0001', 'MAT-0001 Smith v Jones', '2026-12-20T10:00:00Z'),
                self::folder('folder-john-smith', 'John Smith', '2026-12-18T09:15:00Z'),
                self::file('file-notes', 'Office notes.pdf', 18432, '2026-12-12T14:22:00Z'),
                self::file('file-blocked', 'payload.exe', 4096, '2026-12-11T08:00:00Z'),
            ],
            'me:folder-mat-0001' => [
                self::file('file-witness', 'Witness statement.pdf', 245760, '2026-12-21T11:04:00Z'),
                self::file('file-photo', 'Boundary photo.jpg', 512000, '2026-12-21T11:06:00Z'),
            ],
            'me:folder-john-smith' => [
                self::file('file-id', 'Photo ID.pdf', 98304, '2026-12-19T16:40:00Z'),
            ],
            'drive-demo-docs:root' => [
                self::folder('sp-employment', 'DLF-2026-0002 Dummy imported employment file', '2026-12-15T12:00:00Z'),
            ],
            'drive-demo-docs:sp-employment' => [
                self::file('sp-et1', 'ET1 claim form.pdf', 122880, '2026-12-16T09:30:00Z'),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function allItems(): array
    {
        $items = [];
        foreach (self::tree() as $rows) {
            foreach ($rows as $row) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private static function folder(string $id, string $name, string $modified): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'size' => 0,
            'folder' => ['childCount' => 2],
            'lastModifiedDateTime' => $modified,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function file(string $id, string $name, int $size, string $modified): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'size' => $size,
            'file' => ['mimeType' => 'application/octet-stream'],
            'lastModifiedDateTime' => $modified,
        ];
    }
}
