<?php

namespace App\Support;

/**
 * Server settings for backups. Times and retention shown on the super admin
 * screen come from here, so they match the scheduled command.
 */
class BackupSettings
{
    public static function scheduleTime(): string
    {
        $time = (string) config('backup.schedule_time', '02:00');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : '02:00';
    }

    public static function timezone(): string
    {
        $timezone = (string) config('backup.timezone', 'Europe/London');

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'Europe/London';
    }

    public static function label(): string
    {
        return 'Daily at '.self::scheduleTime().' ('.self::timezone().')';
    }

    /**
     * A blank or non-positive value stays at 30 so a typo cannot delete every backup.
     */
    public static function retentionDays(): int
    {
        $days = (int) config('backup.retention_days', 30);

        return $days >= 1 ? $days : 30;
    }

    public static function directory(): string
    {
        return self::path('backup.directory', storage_path('app/backups'));
    }

    public static function documentsPath(): string
    {
        return self::path('backup.documents_path', storage_path('app/private/documents'));
    }

    public static function logosPath(): string
    {
        return self::path('backup.logos_path', storage_path('app/public/firm-logos'));
    }

    public static function avatarsPath(): string
    {
        return self::path('backup.avatars_path', storage_path('app/public/avatars'));
    }

    private static function path(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
