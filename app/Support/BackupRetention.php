<?php

namespace App\Support;

/**
 * Deletes archives older than the configured number of days, with the
 * signature and details files that sit beside them. Anything that is not a
 * backup archive is left alone, including the automatic-run record.
 */
class BackupRetention
{
    /**
     * @return list<string> Basenames of the archives that were deleted.
     */
    public static function prune(?string $directory = null): array
    {
        $directory ??= BackupSettings::directory();

        if (! is_dir($directory)) {
            return [];
        }

        $cutoff = now()->subDays(BackupSettings::retentionDays())->getTimestamp();
        $deleted = [];

        foreach (glob($directory.'/backup-*.tar.gz') ?: [] as $file) {
            if (! is_file($file) || preg_match(BackupArchive::FILENAME_PATTERN, basename($file)) !== 1) {
                continue;
            }

            $modified = filemtime($file);

            if ($modified === false || $modified >= $cutoff) {
                continue;
            }

            BackupArchive::deleteArchive($file);
            $deleted[] = basename($file);
        }

        return $deleted;
    }
}
