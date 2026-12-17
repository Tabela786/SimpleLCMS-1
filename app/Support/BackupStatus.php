<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The last automatic backup, kept beside the archives and never inside them.
 * A backup made by hand does not overwrite this.
 */
class BackupStatus
{
    public static function path(): string
    {
        return BackupSettings::directory().'/last-automatic.json';
    }

    public static function record(bool $scheduled, bool $succeeded, ?string $filename, ?string $message, ?bool $encrypted = null): void
    {
        if (! $scheduled) {
            return;
        }

        $directory = BackupSettings::directory();

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            return;
        }

        $payload = [
            'ran_at' => now()->toIso8601String(),
            'succeeded' => $succeeded,
            'filename' => $filename,
            'encrypted' => $succeeded ? (bool) $encrypted : null,
            'message' => $succeeded ? null : $message,
        ];

        file_put_contents(self::path(), json_encode($payload, JSON_PRETTY_PRINT));
        @chmod(self::path(), 0600);
    }

    /**
     * @return array{ran_at: string, ran_at_display: string, succeeded: bool, encrypted: ?bool, message: ?string, filename: ?string}|null
     */
    public static function lastAutomatic(): ?array
    {
        if (! is_file(self::path())) {
            return null;
        }

        $data = json_decode((string) file_get_contents(self::path()), true);

        if (! is_array($data) || ! is_string($data['ran_at'] ?? null)) {
            return null;
        }

        try {
            $display = Carbon::parse($data['ran_at'])
                ->timezone(BackupSettings::timezone())
                ->format('d.m.Y H:i');
        } catch (\Throwable) {
            $display = $data['ran_at'];
        }

        return [
            'ran_at' => $data['ran_at'],
            'ran_at_display' => $display,
            'succeeded' => (bool) ($data['succeeded'] ?? false),
            'encrypted' => array_key_exists('encrypted', $data) && $data['encrypted'] !== null
                ? (bool) $data['encrypted']
                : null,
            'message' => is_string($data['message'] ?? null) ? $data['message'] : null,
            'filename' => is_string($data['filename'] ?? null) ? $data['filename'] : null,
        ];
    }
}
