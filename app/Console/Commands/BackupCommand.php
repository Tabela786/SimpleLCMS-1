<?php

namespace App\Console\Commands;

use App\Mail\BackupFailedMail;
use App\Models\User;
use App\Support\BackupArchive;
use App\Support\BackupCipher;
use App\Support\BackupCipherException;
use App\Support\BackupRetention;
use App\Support\BackupSettings;
use App\Support\BackupStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;

class BackupCommand extends Command
{
    protected $signature = 'app:backup
        {--cleanup : Delete backups older than the retention period}
        {--no-database : Skip the database dump}
        {--no-files : Skip the document store}
        {--scheduled : Record this run as the automatic nightly backup}';

    protected $description = 'Create an encrypted backup of the database, documents, firm logos and user photos';

    public function handle(): int
    {
        $scheduled = (bool) $this->option('scheduled');
        $start = now();
        $this->info('Starting backup at '.$start->copy()->timezone(BackupSettings::timezone())->format('Y-m-d H:i:s'));

        try {
            BackupCipher::assertKey();
        } catch (BackupCipherException $e) {
            return $this->failBackup($e->getMessage(), null, null, $scheduled);
        }

        $this->discardPlaintextLeftovers();

        $backupName = 'backup-'.$start->format('Y-m-d-H-i-s').'-'.substr(bin2hex(random_bytes(4)), 0, 8);
        $backupDir = BackupArchive::directory()."/{$backupName}";
        $partial = null;
        $final = BackupArchive::directory()."/{$backupName}.tar.gz";

        if (! is_dir($backupDir) && ! mkdir($backupDir, 0700, true) && ! is_dir($backupDir)) {
            return $this->failBackup('The backup folder could not be created.', null, null, $scheduled);
        }

        $includeDatabase = ! $this->option('no-database');
        $includeFiles = ! $this->option('no-files');

        if (! $includeDatabase && ! $includeFiles) {
            return $this->failBackup('Nothing selected to back up.', $backupDir, null, $scheduled);
        }

        try {
            // Manifest first: inspection and restore can stop reading as soon
            // as they have it, instead of decompressing the whole archive.
            $this->writeManifest($backupDir, $includeDatabase, $includeFiles);

            if ($includeDatabase) {
                $this->info('Backing up database...');
                $this->backupDatabase("{$backupDir}/database.sql");
            } else {
                $this->line('Skipping database.');
            }

            if ($includeFiles) {
                $this->info('Backing up documents...');
                $this->backupStorage($backupDir);
            } else {
                $this->line('Skipping documents.');
            }

            $this->info('Backing up firm logos and user photos...');
            $this->backupBranding($backupDir);

            $this->info('Creating archive...');
            $partial = $this->createArchive($backupDir, $backupName);
            $this->assertNoSettingsFile($partial);

            // Sign the plaintext, then encrypt. The signature is checked
            // again after decryption. The key itself is never stored.
            BackupArchive::writeSignature($final, BackupArchive::signatureOf($partial));
            BackupCipher::encrypt($partial, $final);
            $this->discardFile($partial);
            $partial = null;

            $this->info('Checking the encrypted backup...');
            BackupArchive::confirmEncryptedArchive($final);
            BackupArchive::writeCiphertextMac($final);
            BackupArchive::writeMeta(
                $final,
                $includeDatabase,
                $includeFiles,
                $start->toIso8601String(),
                true,
                true,
                true,
                true,
            );

            $this->cleanupTempDir($backupDir);
        } catch (\Throwable $e) {
            $this->discardFile($partial);
            $message = $e instanceof BackupCipherException
                ? $e->getMessage()
                : 'Backup failed: '.$e->getMessage();

            return $this->failBackup($message, $backupDir, $final, $scheduled);
        }

        $this->info("Backup completed successfully: {$final}");
        BackupStatus::record($scheduled, true, basename($final), null, true);

        if ($this->option('cleanup')) {
            try {
                $this->cleanupOldBackups();
            } catch (\Throwable $e) {
                $this->error('The backup was created, but old backups could not be removed: '.$e->getMessage());
            }
        }

        return Command::SUCCESS;
    }

    private function backupDatabase(string $outputPath): void
    {
        $config = config('database.connections.'.config('database.default'));
        $driver = $config['driver'] ?? null;

        $process = match ($driver) {
            'mysql' => $this->createMysqlDumpProcess($config),
            'pgsql' => $this->createPostgresDumpProcess($config),
            'sqlite' => $this->createSqliteDumpProcess($config),
            default => throw new \Exception("Unsupported database driver: {$driver}")
        };

        $process->mustRun();

        file_put_contents($outputPath, $process->getOutput());
    }

    private function createMysqlDumpProcess(array $config): Process
    {
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? '3306';
        $database = $config['database'] ?? '';
        $username = $config['username'] ?? '';
        $password = $config['password'] ?? '';

        $command = [
            'mysqldump',
            "--host={$host}",
            "--port={$port}",
            "--user={$username}",
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            $database,
        ];

        // MYSQL_PWD rather than --password=: process arguments are readable by
        // any local account via /proc, the environment is not.
        return new Process($command, null, ['MYSQL_PWD' => $password], null, 3600);
    }

    private function createPostgresDumpProcess(array $config): Process
    {
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? '5432';
        $database = $config['database'] ?? '';
        $username = $config['username'] ?? '';

        $env = [
            'PGPASSWORD' => $config['password'] ?? '',
        ];

        $command = [
            'pg_dump',
            "--host={$host}",
            "--port={$port}",
            "--username={$username}",
            '--no-password',
            '--verbose',
            '--clean',
            '--if-exists',
            '--create',
            $database,
        ];

        return new Process($command, null, $env, null, 3600);
    }

    private function createSqliteDumpProcess(array $config): Process
    {
        $database = $config['database'] ?? '';
        if (! file_exists($database)) {
            throw new \Exception("SQLite database not found: {$database}");
        }

        $command = ['sqlite3', $database, '.dump'];

        return new Process($command, null, null, null, 3600);
    }

    private function backupStorage(string $backupDir): void
    {
        $storagePath = BackupSettings::documentsPath();
        $this->assertSafeSource($storagePath);
        $targetPath = "{$backupDir}/storage";

        if (is_dir($storagePath)) {
            // Use system cp for efficiency. The directory is the document
            // store only, never the application folder or the settings file.
            $process = new Process(['cp', '-r', $storagePath, $targetPath], null, null, null, 0);
            $process->mustRun();
        } else {
            mkdir($targetPath, 0755, true);
        }
    }

    /**
     * Firm logos and user photos live on the public disk, outside the
     * document store. They are included in every backup. The .env file is not.
     */
    private function backupBranding(string $backupDir): void
    {
        $this->copyTree(BackupSettings::logosPath(), "{$backupDir}/firm-logos");
        $this->copyTree(BackupSettings::avatarsPath(), "{$backupDir}/avatars");
    }

    private function copyTree(string $source, string $destination): void
    {
        $this->assertSafeSource($source);

        if (! is_dir($destination) && ! mkdir($destination, 0700, true) && ! is_dir($destination)) {
            throw new \RuntimeException('Could not create a folder inside the backup.');
        }

        // Present even when the firm has no logo yet, so restore knows this
        // backup included that folder and can replace what is on disk.
        file_put_contents($destination.'/.included', "included\n");

        if (! is_dir($source)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isLink()) {
                continue;
            }

            $relative = substr($item->getPathname(), strlen(rtrim($source, '/')) + 1);

            if ($relative === false || $relative === '' || str_contains($relative, '..') || basename($relative) === '.env') {
                continue;
            }

            $target = $destination.'/'.$relative;

            if ($item->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0700, true) && ! is_dir($target)) {
                    throw new \RuntimeException('Could not copy a folder into the backup.');
                }

                continue;
            }

            if (! $item->isFile()) {
                continue;
            }

            $folder = dirname($target);

            if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
                throw new \RuntimeException('Could not copy a file into the backup.');
            }

            if (! copy($item->getPathname(), $target)) {
                throw new \RuntimeException('Could not copy a file into the backup.');
            }
        }
    }

    private function assertSafeSource(string $path): void
    {
        $base = realpath(base_path());
        $real = realpath($path);

        if ($real !== false && $base !== false && $real === $base) {
            throw new \RuntimeException('Refusing to back up the application folder. The settings file is not included.');
        }
    }

    private function createArchive(string $backupDir, string $backupName): string
    {
        // Plaintext stays out of the finished name so a crash cannot leave an
        // unencrypted file that looks like a completed backup.
        $partial = BackupArchive::directory()."/{$backupName}.tar.gz.partial";

        $process = new Process([
            'tar', '-czf', $partial, '-C', dirname($backupDir), $backupName,
        ], null, null, null, 0);

        $process->mustRun();
        @chmod($partial, 0600);

        return $partial;
    }

    private function assertNoSettingsFile(string $archivePath): void
    {
        $listing = new Process(['tar', '-tzf', $archivePath], null, null, null, 0);
        $listing->mustRun();

        foreach (preg_split('/\R/', $listing->getOutput()) ?: [] as $member) {
            $parts = explode('/', rtrim($member, '/'));
            $name = array_pop($parts);

            // The application settings file sits at the root of the project.
            // A client document that happens to be named .env is still backed up.
            if ($name === '.env' && array_intersect($parts, ['storage', 'firm-logos', 'avatars']) === []) {
                throw new \RuntimeException('Refusing to keep this backup because it contains the settings file.');
            }
        }
    }

    private function cleanupTempDir(string $backupDir): void
    {
        if (is_dir($backupDir)) {
            $process = new Process(['rm', '-rf', $backupDir]);
            $process->run(); // Don't throw on failure
        }
    }

    private function cleanupOldBackups(): void
    {
        $days = BackupSettings::retentionDays();
        $this->info("Removing backups older than {$days} days...");

        foreach (BackupRetention::prune() as $name) {
            $this->line('Deleted old backup: '.$name);
        }
    }

    private function failBackup(string $message, ?string $backupDir, ?string $archivePath, bool $scheduled): int
    {
        $this->error($message);

        if ($backupDir !== null) {
            $this->cleanupTempDir($backupDir);
        }

        if ($archivePath !== null) {
            BackupArchive::deleteArchive($archivePath);
            $this->discardFile($archivePath);
        }

        $this->discardPlaintextLeftovers();
        BackupStatus::record($scheduled, false, null, $message, null);
        $this->notifySuperAdmins($message);

        return Command::FAILURE;
    }

    private function notifySuperAdmins(string $reason): void
    {
        try {
            $admins = User::role('super_admin')
                ->where('is_active', true)
                ->whereNotNull('email')
                ->get();
        } catch (\Throwable $e) {
            Log::error('Backup failed and the super admin could not be looked up.', [
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $when = now()->timezone(BackupSettings::timezone())->format('d.m.Y H:i');
        $sent = false;

        foreach ($admins as $admin) {
            if (! filter_var($admin->email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                Mail::to($admin->email)->send(new BackupFailedMail($when, $reason));
                $sent = true;
            } catch (\Throwable $e) {
                Log::error('Could not email a super admin about a failed backup.', [
                    'user_id' => $admin->id,
                ]);
                report($e);
            }
        }

        if (! $sent) {
            Log::error('Backup failed and no super admin email could be sent.');
        }
    }

    private function discardPlaintextLeftovers(): void
    {
        $directory = BackupArchive::directory();

        if (! is_dir($directory)) {
            return;
        }

        foreach (glob($directory.'/*.partial') ?: [] as $file) {
            $this->discardFile($file);
        }
    }

    private function discardFile(?string $path): void
    {
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Describes the archive's contents so restore never has to guess.
     */
    private function writeManifest(string $backupDir, bool $database, bool $files): void
    {
        file_put_contents("{$backupDir}/manifest.json", json_encode([
            'version' => 1,
            'created_at' => now()->toIso8601String(),
            'app_name' => config('app.name'),
            'db_driver' => config('database.default'),
            'contents' => [
                'database' => $database,
                'files' => $files,
                'logos' => true,
                'avatars' => true,
            ],
            // The settings file (.env) is intentionally absent. It holds secrets.
        ], JSON_PRETTY_PRINT));
    }
}
