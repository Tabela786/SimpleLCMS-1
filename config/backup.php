<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Backup encryption key
    |--------------------------------------------------------------------------
    |
    | 32 bytes, base64-encoded, like APP_KEY, but a different value. It is
    | read from the server settings only. It is never written into a backup.
    | If it is missing, a backup is refused rather than stored unencrypted.
    |
    */

    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),

    /*
    |--------------------------------------------------------------------------
    | How long backups are kept
    |--------------------------------------------------------------------------
    |
    | Age in days. The nightly backup deletes encrypted archives older than
    | this, together with their signature and details files. Deploying this
    | setting does not delete anything by itself.
    |
    */

    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | When the automatic backup runs
    |--------------------------------------------------------------------------
    |
    | The server still needs cron to run `php artisan schedule:run` every
    | minute. The time is interpreted in the timezone below.
    |
    */

    'schedule_time' => env('BACKUP_SCHEDULE_TIME', '02:00'),

    'timezone' => env('BACKUP_TIMEZONE', 'Europe/London'),

    /*
    |--------------------------------------------------------------------------
    | Where the files live
    |--------------------------------------------------------------------------
    |
    | The settings file (.env) is never copied. It holds APP_KEY, this backup
    | key, and the database password.
    |
    */

    'directory' => storage_path('app/backups'),

    'documents_path' => storage_path('app/private/documents'),

    'logos_path' => storage_path('app/public/firm-logos'),

    'avatars_path' => storage_path('app/public/avatars'),

];
