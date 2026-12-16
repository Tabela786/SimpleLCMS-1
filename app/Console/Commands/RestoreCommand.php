<?php

namespace App\Console\Commands;

use App\Support\BackupArchive;
use App\Support\BackupCipher;
use App\Support\BackupCipherException;
use App\Support\BackupSettings;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class RestoreCommand extends Command
{
    protected $signature = 'app:restore
        {file : Backup file path}
        {--force : Skip confirmation}
        {--skip-verify : Bypass the provenance check (disaster recovery only)}
        {--no-database : Leave the database untouched}
        {--no-files : Leave the document store untouched}';

    protected $description = 'Restore the application from a backup file';

    public function handle(): int
    {
        $backupFile = $this->argument('file');

        if (! file_exists($backupFile)) {
            $this->error("Backup file not found: {$backupFile}");

            return Command::FAILURE;
        }

        if (! str_ends_with($backupFile, '.tar.gz')) {
            $this->error('Invalid backup file. Must be a .tar.gz archive.');

            return Command::FAILURE;
        }

        // Encrypted backups are decrypted first. The signature check below
        // then runs on the plaintext, which is how archives have always been
        // signed. Older unencrypted .tar.gz files skip decryption.
        $restoreFile = $backupFile;
        $plaintext = null;

        if (BackupCipher::isEncrypted($backupFile)) {
            $directory = BackupArchive::directory();

            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                $this->error('The backup folder could not be created.');

                return Command::FAILURE;
            }

            try {
                $plaintext = $directory.'/restore-'.bin2hex(random_bytes(8)).'.tmp';
                BackupCipher::decrypt($backupFile, $plaintext);
            } catch (BackupCipherException $e) {
                $this->discardFile($plaintext);
                $this->error($e->getMessage());

                return Command::FAILURE;
            }

            $restoreFile = $plaintext;
        }

        // Restore replays SQL with full database privileges and overwrites the
        // document store. Only archives this installation produced -- and that
        // have not been altered since -- may be used. The signature belongs
        // to the stored file; for an encrypted backup that is the plaintext
        // just decrypted.
        if (! $this->option('skip-verify') && ! BackupArchive::verify($restoreFile, $backupFile)) {
            $this->discardFile($plaintext);
            $this->error('Backup signature missing or invalid. Refusing to restore an unverified archive.');

            return Command::FAILURE;
        }

        if (! $this->option('force')) {
            $this->warn('This will completely overwrite the current database and storage files!');
            if (! $this->confirm('Are you sure you want to continue?')) {
                $this->discardFile($plaintext);
                $this->info('Restore cancelled.');

                return Command::SUCCESS;
            }
        }

        $start = now();
        $this->info("Starting restore at {$start->format('Y-m-d H:i:s')}");

        $tempDir = null;

        try {
            // Create temp directory
            $tempDir = BackupArchive::directory().'/temp_restore_'.bin2hex(random_bytes(8));
            if (! is_dir($tempDir)) {
                mkdir($tempDir, 0700, true);
            }

            // Extract archive
            $this->info('Extracting backup...');
            $this->extractArchive($restoreFile, $tempDir);

            // Find backup contents
            $extractedItems = array_filter(glob("{$tempDir}/*"), 'is_dir');
            if (empty($extractedItems)) {
                throw new \Exception('No backup contents found in archive');
            }

            $backupContents = reset($extractedItems); // First directory

            $manifest = $this->readManifest($backupContents);
            $wantDatabase = ! $this->option('no-database');
            $wantFiles = ! $this->option('no-files');

            $dbFile = "{$backupContents}/database.sql";
            $storageDir = "{$backupContents}/storage";

            $hasDatabase = file_exists($dbFile);
            $hasFiles = is_dir($storageDir);

            // Asking to restore something the archive does not contain is a
            // mistake worth stopping for, not silently skipping.
            if ($wantDatabase && ! $hasDatabase) {
                throw new \Exception('This backup contains no database dump. Re-run with --no-database to restore files only.');
            }

            if ($wantFiles && ! $hasFiles && ($manifest['contents']['files'] ?? true)) {
                throw new \Exception('This backup contains no document store. Re-run with --no-files to restore the database only.');
            }

            if (! $wantDatabase && ! $wantFiles) {
                throw new \Exception('Nothing selected to restore.');
            }

            if ($wantDatabase) {
                $this->info('Restoring database...');
                $this->restoreDatabase($dbFile);
            } else {
                $this->line('Leaving the database untouched.');
            }

            if ($wantFiles && $hasFiles) {
                $this->info('Restoring storage files...');
                $this->restoreStorage($storageDir);
            } elseif (! $wantFiles) {
                $this->line('Leaving the document store untouched.');
            } else {
                $this->line('This backup has no document store.');
            }

            if ($wantFiles) {
                $this->restoreBranding($backupContents);
            }

            // Cleanup
            $this->cleanupTempDir($tempDir);
            $this->discardFile($plaintext);

            $this->info('Restore completed successfully!');

            return Command::SUCCESS;
        } catch (\Exception $e) {
            if ($tempDir !== null) {
                $this->cleanupTempDir($tempDir);
            }

            $this->discardFile($plaintext);
            $this->error('Restore failed: '.$e->getMessage());

            return Command::FAILURE;
        }
    }

    private function extractArchive(string $archivePath, string $targetDir): void
    {
        // Refuse absolute paths, parent-directory traversal, links and special
        // files in archive members, so extraction cannot write outside
        // $targetDir or leave a symlink pointing there.
        //
        // No timeout: a multi-gigabyte archive legitimately takes minutes.
        $verbose = new Process(['tar', '-tvzf', $archivePath], null, null, null, 0);
        $verbose->mustRun();

        foreach (preg_split('/\R/', trim($verbose->getOutput())) ?: [] as $line) {
            if ($line !== '' && ! in_array($line[0], ['-', 'd'], true)) {
                throw new \RuntimeException('Archive contains an entry that is not a file or folder.');
            }
        }

        $listing = new Process(['tar', '-tzf', $archivePath], null, null, null, 0);
        $listing->mustRun();

        foreach (preg_split('/\R/', trim($listing->getOutput())) ?: [] as $member) {
            if ($member === '') {
                continue;
            }

            if (str_starts_with($member, '/') || str_contains($member, '../')) {
                throw new \RuntimeException("Unsafe path in archive: {$member}");
            }
        }

        // GNU tar strips leading "/" by default and every member was checked
        // above, so no extra option is needed (and GNU tar 1.35 rejects the
        // "--no-absolute-names" spelling outright).
        $process = new Process([
            'tar', '-xzf', $archivePath,
            '-C', $targetDir,
            '--no-overwrite-dir',
            '--no-same-owner',
        ], null, null, null, 0);

        $process->mustRun();

        // Belt and braces: even if a tar implementation lists something
        // unexpectedly, nothing extracted may be a link.
        $links = new Process(['find', $targetDir, '-type', 'l'], null, null, null, 0);
        $links->mustRun();

        if (trim($links->getOutput()) !== '') {
            throw new \RuntimeException('Archive extraction produced links, which are not allowed.');
        }
    }

    private function restoreDatabase(string $sqlFile): void
    {
        $config = config('database.connections.'.config('database.default'));
        $driver = $config['driver'] ?? null;

        $process = match ($driver) {
            'mysql' => $this->createMysqlRestoreProcess($config, $sqlFile),
            'pgsql' => $this->createPostgresRestoreProcess($config, $sqlFile),
            'sqlite' => $this->createSqliteRestoreProcess($config, $sqlFile),
            default => throw new \Exception("Unsupported database driver: {$driver}")
        };

        $process->mustRun();
    }

    private function createMysqlRestoreProcess(array $config, string $sqlFile): Process
    {
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? '3306';
        $database = $config['database'] ?? '';
        $username = $config['username'] ?? '';
        $password = $config['password'] ?? '';

        // First drop and recreate database
        $dropProcess = new Process([
            'mysql',
            "--host={$host}",
            "--port={$port}",
            "--user={$username}",
            '--batch',
            '-e', "DROP DATABASE IF EXISTS `{$database}`; CREATE DATABASE `{$database}`;",
        ], null, ['MYSQL_PWD' => $password]);
        $dropProcess->mustRun();

        // --batch and --skip-comments stop the client interpreting `\!`, which
        // in interactive mode is a shell escape -- turning a crafted dump into
        // command execution. --disable-local-infile blocks local file reads.
        $command = [
            'mysql',
            "--host={$host}",
            "--port={$port}",
            "--user={$username}",
            '--batch',
            '--skip-comments',
            '--disable-local-infile',
            $database,
        ];

        return new Process($command, null, ['MYSQL_PWD' => $password], fopen($sqlFile, 'r'), 3600);
    }

    private function createPostgresRestoreProcess(array $config, string $sqlFile): Process
    {
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? '5432';
        $database = $config['database'] ?? '';
        $username = $config['username'] ?? '';

        $env = [
            'PGPASSWORD' => $config['password'] ?? '',
        ];

        // Drop and recreate database
        $dropProcess = new Process([
            'dropdb',
            "--host={$host}",
            "--port={$port}",
            "--username={$username}",
            '--if-exists',
            $database,
        ], null, $env);
        $dropProcess->mustRun();

        $createProcess = new Process([
            'createdb',
            "--host={$host}",
            "--port={$port}",
            "--username={$username}",
            $database,
        ], null, $env);
        $createProcess->mustRun();

        // Restore
        $command = [
            'psql',
            "--host={$host}",
            "--port={$port}",
            "--username={$username}",
            '--no-password',
            '--echo-all',
            $database,
        ];

        return new Process($command, null, $env, fopen($sqlFile, 'r'), 3600);
    }

    private function createSqliteRestoreProcess(array $config, string $sqlFile): Process
    {
        $database = $config['database'] ?? '';

        // Remove existing database
        if (file_exists($database)) {
            unlink($database);
        }

        // Restore using sqlite3 CLI
        $command = ['sqlite3', $database];

        return new Process($command, null, null, fopen($sqlFile, 'r'), 3600);
    }

    private function restoreStorage(string $storageBackupDir): void
    {
        $targetPath = BackupSettings::documentsPath();

        // Clear existing storage
        if (is_dir($targetPath)) {
            // Passing "path/*" to Process is a literal argument, not a glob,
            // so the old form silently cleared nothing.
            $clearProcess = new Process(['find', $targetPath, '-mindepth', '1', '-delete'], null, null, null, 0);
            $clearProcess->mustRun();
        } else {
            mkdir($targetPath, 0755, true);
        }

        // Copy backup files
        if (is_dir($storageBackupDir)) {
            $copyProcess = new Process(['cp', '-r', "{$storageBackupDir}/.", $targetPath], null, null, null, 0);
            $copyProcess->mustRun();
        }
    }

    /**
     * Logos and photos are restored only when this backup actually contains
     * them. An older backup without those folders leaves the current files.
     */
    private function restoreBranding(string $backupContents): void
    {
        $this->restoreTree("{$backupContents}/firm-logos", BackupSettings::logosPath());
        $this->restoreTree("{$backupContents}/avatars", BackupSettings::avatarsPath());
    }

    private function restoreTree(string $source, string $target): void
    {
        if (! is_dir($source)) {
            return;
        }

        if (! is_dir($target) && ! mkdir($target, 0755, true) && ! is_dir($target)) {
            throw new \RuntimeException('Could not prepare a folder for restore.');
        }

        $clearProcess = new Process(['find', $target, '-mindepth', '1', '-delete'], null, null, null, 0);
        $clearProcess->mustRun();

        $copyProcess = new Process(['cp', '-r', "{$source}/.", $target], null, null, null, 0);
        $copyProcess->mustRun();

        // The marker only tells us the folder was part of the backup.
        @unlink($target.'/.included');
    }

    private function discardFile(?string $path): void
    {
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private function cleanupTempDir(string $tempDir): void
    {
        if (is_dir($tempDir)) {
            $process = new Process(['rm', '-rf', $tempDir]);
            $process->run();
        }
    }

    /**
     * Reads the archive's manifest. Archives written before manifests existed
     * simply report nothing, and the on-disk checks take over.
     */
    private function readManifest(string $backupContents): array
    {
        $path = "{$backupContents}/manifest.json";

        if (! is_file($path)) {
            return [];
        }

        return json_decode((string) file_get_contents($path), true) ?: [];
    }
}
