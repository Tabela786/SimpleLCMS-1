<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\BackupArchive;
use App\Support\BackupCipher;
use App\Support\BackupCipherException;
use App\Support\BackupSettings;
use App\Support\BackupStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Symfony\Component\Process\Process;

class BackupController extends Controller
{
    public function index()
    {
        $this->authorizeSuperAdmin();

        $backups = $this->getBackupFiles();

        return Inertia::render('SuperAdmin/Backups/Index', [
            'backups' => $backups,
            'uploadLimit' => $this->uploadLimit(),
            'scheduleLabel' => BackupSettings::label(),
            'retentionDays' => BackupSettings::retentionDays(),
            'offServerCopy' => 'Off-server copy: not set up yet (planned with UK hosting)',
            'lastAutomatic' => BackupStatus::lastAutomatic(),
            'encryptionKeySet' => BackupCipher::hasKey(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'include_database' => ['sometimes', 'boolean'],
            'include_files' => ['sometimes', 'boolean'],
        ]);

        $database = $request->boolean('include_database', true);
        $files = $request->boolean('include_files', true);

        if (! $database && ! $files) {
            return back()->with('error', 'Choose at least one thing to back up.');
        }

        $options = ['--cleanup' => true];

        if (! $database) {
            $options['--no-database'] = true;
        }

        if (! $files) {
            $options['--no-files'] = true;
        }

        try {
            $exitCode = Artisan::call('app:backup', $options);
            $output = trim(Artisan::output());

            if ($exitCode !== 0) {
                return back()->with('error', $this->lastOutputLine($output) ?: 'Backup failed to create.');
            }

            activity()->causedBy($request->user())
                ->withProperties(['database' => $database, 'files' => $files])
                ->log('backup_created');

            $what = collect(['database' => $database, 'documents' => $files])
                ->filter()->keys()->join(' and ');

            return back()->with('success', "Backup created ({$what}).");
        } catch (\Exception $e) {
            report($e);

            return back()->with('error', 'Backup failed. See the application log for details.');
        }
    }

    public function download(Request $request, string $filename)
    {
        $this->authorizeSuperAdmin();

        // BackupArchive::pathFor() strips any directory component and admits
        // only names this system generates, so a route parameter can never
        // point outside the backup directory.
        try {
            $backupPath = BackupArchive::pathFor($filename);
        } catch (\RuntimeException) {
            abort(404);
        }

        if (! is_file($backupPath)) {
            abort(404);
        }

        return Response::download($backupPath, basename($backupPath));
    }

    public function restore(Request $request)
    {
        $this->authorizeSuperAdmin();

        // Restoring replays SQL with full database privileges. It runs only
        // against archives this system produced and signed -- an uploaded
        // archive would be arbitrary SQL from an untrusted source.
        $validated = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'restore_database' => ['sometimes', 'boolean'],
            'restore_files' => ['sometimes', 'boolean'],
        ]);
        try {
            $backupPath = BackupArchive::pathFor($validated['filename']);
        } catch (\RuntimeException) {
            return back()->with('error', 'Unknown backup file.');
        }

        if (! is_file($backupPath)) {
            return back()->with('error', 'That backup no longer exists.');
        }

        if (BackupCipher::isEncrypted($backupPath)) {
            try {
                BackupCipher::assertKey();
            } catch (BackupCipherException $e) {
                return back()->with('error', $e->getMessage());
            }

            $intact = BackupArchive::ciphertextMacMatches($backupPath);
        } else {
            $intact = BackupArchive::verify($backupPath);
        }

        if (! $intact) {
            activity()->causedBy($request->user())
                ->withProperties(['filename' => basename($backupPath)])
                ->log('backup_restore_rejected_unverified');

            return back()->with('error', 'That backup failed its integrity check and was not restored.');
        }

        $contents = BackupArchive::contents($backupPath);
        $database = $request->boolean('restore_database', true) && $contents['database'];
        $files = $request->boolean('restore_files', true) && $this->hasFilePayload($contents);

        if (! $database && ! $files) {
            return back()->with('error', 'Choose at least one thing to restore that this backup actually contains.');
        }

        $options = ['file' => $backupPath, '--force' => true];

        if (! $database) {
            $options['--no-database'] = true;
        }

        if (! $files) {
            $options['--no-files'] = true;
        }

        activity()->causedBy($request->user())
            ->withProperties([
                'filename' => basename($backupPath),
                'ip' => $request->ip(),
                'database' => $database,
                'files' => $files,
            ])
            ->log('backup_restore_started');

        try {
            $exitCode = Artisan::call('app:restore', $options);
            $output = trim(Artisan::output());
        } catch (\Exception $e) {
            report($e);

            return back()->with('error', 'Restore failed: '.$e->getMessage());
        }

        if ($exitCode !== 0) {
            Log::error('Backup restore failed', [
                'filename' => basename($backupPath),
                'exit_code' => $exitCode,
                'output' => $output,
            ]);

            return back()->with('error', 'Restore failed: '.$this->failureReason($output));
        }

        activity()->causedBy($request->user())->log('backup_restore_completed');

        return back()->with('success', 'System restored successfully. You may need to log in again.');
    }

    /**
     * Restore an archive the operator downloaded earlier and is now uploading
     * back (a new server, or a copy kept off-site).
     *
     * These archives have no sidecar signature -- that file never leaves the
     * server on download -- so they cannot use the path-based restore above.
     * Instead the archive is validated structurally, the operator must type
     * RESTORE, and every step is audited. This is deliberately a separate
     * endpoint: the signed restore path stays exactly as strict as before.
     */
    public function upload(Request $request)
    {
        $this->authorizeSuperAdmin();

        $request->validate([
            'backup_file' => ['required', 'file', 'max:20971520'],
            'confirmation' => ['required', 'string', 'in:RESTORE'],
            'restore_database' => ['sometimes', 'boolean'],
            'restore_files' => ['sometimes', 'boolean'],
        ]);

        $file = $request->file('backup_file');
        $originalName = $file->getClientOriginalName();
        $temporary = $file->move(
            $this->backupDirectory(),
            'upload-'.bin2hex(random_bytes(8)).'.tar.gz'
        );

        return $this->restoreUploadedArchive($request, $temporary->getPathname(), $originalName);
    }

    /**
     * Receive one slice of a large archive.
     *
     * PHP's post_max_size is enforced before Laravel ever sees a request, so a
     * multi-gigabyte backup can never arrive in one POST. The browser sends
     * fixed-size slices instead, each comfortably below any sane limit.
     */
    public function uploadChunk(Request $request)
    {
        $this->authorizeSuperAdmin();

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'index' => ['required', 'integer', 'min:0'],
            'total' => ['required', 'integer', 'min:1', 'max:10000'],
            'chunk' => ['required', 'file', 'max:20480'],
        ]);

        if ((int) $validated['index'] >= (int) $validated['total']) {
            return response()->json(['message' => 'Chunk index is out of range.'], 422);
        }

        $this->cleanupStaleUploads();

        $directory = $this->backupDirectory().'/uploads/'.$validated['upload_id'];

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            return response()->json(['message' => 'Could not store the upload.'], 500);
        }

        $request->file('chunk')->move($directory, (int) $validated['index'].'.part');

        return response()->json([
            'received' => (int) $validated['index'],
            'total' => (int) $validated['total'],
        ]);
    }

    /**
     * Join the uploaded slices, validate the archive and restore it.
     */
    public function uploadComplete(Request $request)
    {
        $this->authorizeSuperAdmin();

        // Joining and restoring a multi-gigabyte archive takes far longer than
        // a normal web request. Let PHP keep going; the web server's own
        // timeout still applies.
        @set_time_limit(0);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'total' => ['required', 'integer', 'min:1', 'max:10000'],
            'original_name' => ['sometimes', 'string', 'max:255'],
            'confirmation' => ['required', 'string', 'in:RESTORE'],
            'restore_database' => ['sometimes', 'boolean'],
            'restore_files' => ['sometimes', 'boolean'],
        ]);

        $directory = $this->backupDirectory().'/uploads/'.$validated['upload_id'];
        $total = (int) $validated['total'];

        for ($i = 0; $i < $total; $i++) {
            if (! is_file($directory.'/'.$i.'.part')) {
                return back()->with('error', 'The upload is incomplete. Please try again.');
            }
        }

        $temporaryPath = $this->backupDirectory().'/upload-'.bin2hex(random_bytes(8)).'.tar.gz';
        $output = fopen($temporaryPath, 'wb');

        if ($output === false) {
            return back()->with('error', 'The backup could not be stored.');
        }

        $failure = null;

        try {
            for ($i = 0; $i < $total; $i++) {
                $input = fopen($directory.'/'.$i.'.part', 'rb');

                if ($input === false) {
                    throw new \RuntimeException('Could not assemble the uploaded backup.');
                }

                $copied = stream_copy_to_stream($input, $output);
                fclose($input);

                if ($copied === false) {
                    throw new \RuntimeException('Could not assemble the uploaded backup.');
                }
            }
        } catch (\RuntimeException $e) {
            $failure = $e;
        } finally {
            fclose($output);
        }

        if ($failure !== null) {
            @unlink($temporaryPath);

            return back()->with('error', $failure->getMessage());
        }

        $this->deleteDirectory($directory);

        return $this->restoreUploadedArchive(
            $request,
            $temporaryPath,
            $validated['original_name'] ?? 'uploaded-backup.tar.gz'
        );
    }

    /**
     * Validate and restore an archive that arrived over HTTP.
     *
     * These archives have no sidecar signature -- that file never leaves the
     * server on download -- so they cannot use the path-based restore above.
     * Instead the archive is validated structurally, the operator must type
     * RESTORE, and every step is audited. This is deliberately a separate
     * path: the signed restore stays exactly as strict as before.
     */
    private function restoreUploadedArchive(Request $request, string $temporaryPath, string $originalName)
    {
        $decrypted = null;
        $inspectPath = $temporaryPath;

        // A downloaded backup is still encrypted. Decrypt a private copy so
        // the existing structure check can read the archive, then delete it.
        if (BackupCipher::isEncrypted($temporaryPath)) {
            try {
                BackupCipher::assertKey();
                $decrypted = $this->backupDirectory().'/inspect-'.bin2hex(random_bytes(8)).'.tmp';
                BackupCipher::decrypt($temporaryPath, $decrypted);
                $inspectPath = $decrypted;
            } catch (BackupCipherException $e) {
                @unlink($temporaryPath);
                if ($decrypted !== null) {
                    @unlink($decrypted);
                }

                return back()->with('error', $e->getMessage());
            }
        }

        try {
            $contents = BackupArchive::inspect($inspectPath);
        } catch (\RuntimeException $e) {
            @unlink($temporaryPath);
            if ($decrypted !== null) {
                @unlink($decrypted);
            }

            activity()->causedBy($request->user())
                ->withProperties([
                    'original_name' => $originalName,
                    'reason' => $e->getMessage(),
                ])
                ->log('backup_upload_rejected');

            return back()->with('error', 'That file is not a valid backup: '.$e->getMessage());
        } finally {
            if ($decrypted !== null && is_file($decrypted)) {
                @unlink($decrypted);
            }
        }

        $database = $request->boolean('restore_database', true) && $contents['database'];
        $files = $request->boolean('restore_files', true) && $this->hasFilePayload($contents);

        if (! $database && ! $files) {
            @unlink($temporaryPath);

            return back()->with('error', 'Choose at least one thing to restore that this backup actually contains.');
        }

        // Name the stored copy from the manifest, never from the uploaded
        // filename, so no client-supplied string reaches the filesystem.
        try {
            $createdAt = $contents['created_at']
                ? Carbon::parse($contents['created_at'])
                : now();
        } catch (\Throwable) {
            $createdAt = now();
        }

        $filename = 'backup-'.$createdAt->format('Y-m-d-H-i-s').'-'.bin2hex(random_bytes(4)).'.tar.gz';
        $backupPath = $this->backupDirectory().'/'.$filename;

        if (! rename($temporaryPath, $backupPath)) {
            @unlink($temporaryPath);

            return back()->with('error', 'The backup could not be stored.');
        }

        @chmod($backupPath, 0600);
        BackupArchive::writeMeta(
            $backupPath,
            $contents['database'],
            $contents['files'],
            $contents['created_at'],
            BackupCipher::isEncrypted($backupPath),
            (bool) ($contents['logos'] ?? false),
            (bool) ($contents['avatars'] ?? false),
        );

        activity()->causedBy($request->user())
            ->withProperties([
                'filename' => $filename,
                'original_name' => $originalName,
                'size' => filesize($backupPath),
                'database' => $database,
                'files' => $files,
            ])
            ->log('backup_upload_started');

        $options = ['file' => $backupPath, '--force' => true, '--skip-verify' => true];

        if (! $database) {
            $options['--no-database'] = true;
        }

        if (! $files) {
            $options['--no-files'] = true;
        }

        try {
            $exitCode = Artisan::call('app:restore', $options);
            $output = trim(Artisan::output());
        } catch (\Exception $e) {
            report($e);

            return back()->with('error', 'Restore failed: '.$e->getMessage());
        }

        if ($exitCode !== 0) {
            Log::error('Backup restore failed', [
                'filename' => $filename,
                'exit_code' => $exitCode,
                'output' => $output,
            ]);

            // Surface the command's own last message: "tar: unrecognized
            // option ..." is far more useful than "see the log".
            $reason = collect(preg_split('/\R/', $output) ?: [])
                ->map(fn (string $line) => trim($line))
                ->filter()
                ->last();

            return back()->with(
                'error',
                'Restore failed: '.mb_strimwidth($reason ?: 'the restore command exited with an error. See the application log.', 0, 500, '…')
            );
        }

        activity()->causedBy($request->user())
            ->withProperties(['filename' => $filename])
            ->log('backup_restore_completed');

        return back()->with('success', 'Backup uploaded and restored successfully. You may need to log in again.');
    }

    private function backupDirectory(): string
    {
        $directory = BackupArchive::directory();

        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        return $directory;
    }

    private function cleanupStaleUploads(): void
    {
        $root = $this->backupDirectory().'/uploads';

        if (! is_dir($root)) {
            return;
        }

        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (filemtime($directory) < time() - 86400) {
                $this->deleteDirectory($directory);
            }
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        (new Process(['rm', '-rf', $directory]))->run();
    }

    public function destroy(Request $request, string $filename)
    {
        $this->authorizeSuperAdmin();

        try {
            $backupPath = BackupArchive::pathFor($filename);
        } catch (\RuntimeException) {
            return back()->with('error', 'Backup not found');
        }

        if (is_file($backupPath)) {
            BackupArchive::deleteArchive($backupPath);

            activity()->causedBy($request->user())
                ->withProperties(['filename' => basename($backupPath)])
                ->log('backup_deleted');

            return back()->with('success', 'Backup deleted successfully');
        }

        return back()->with('error', 'Backup not found');
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(auth()->user()->hasRole('super_admin'), 403);
    }

    private function getBackupFiles(): array
    {
        $backupsDir = BackupArchive::directory();

        if (! is_dir($backupsDir)) {
            return [];
        }

        $files = glob("{$backupsDir}/backup-*.tar.gz");
        $backups = [];

        foreach ($files as $file) {
            $filename = basename($file);
            $contents = BackupArchive::contents($file);

            $encrypted = BackupCipher::isEncrypted($file);

            $backups[] = [
                'filename' => $filename,
                'verified' => $encrypted
                    ? BackupArchive::ciphertextMacMatches($file)
                    : BackupArchive::verify($file),
                'encrypted' => $encrypted,
                'has_database' => $contents['database'],
                'has_files' => $this->hasFilePayload($contents),
                'size' => filesize($file),
                'created_at' => filemtime($file),
                'created_at_formatted' => date('Y-m-d H:i:s', filemtime($file)),
                'size_formatted' => $this->formatBytes(filesize($file)),
            ];
        }

        // Sort by creation time, newest first
        usort($backups, fn ($a, $b) => $b['created_at'] <=> $a['created_at']);

        return $backups;
    }

    /**
     * @param  array<string, mixed>  $contents
     */
    private function hasFilePayload(array $contents): bool
    {
        return (bool) ($contents['files'] ?? false)
            || (bool) ($contents['logos'] ?? false)
            || (bool) ($contents['avatars'] ?? false);
    }

    private function lastOutputLine(string $output): string
    {
        $line = collect(preg_split('/\R/', $output) ?: [])
            ->map(fn (string $row) => trim($row))
            ->filter()
            ->last();

        return is_string($line) ? $line : '';
    }

    private function failureReason(string $output): string
    {
        $reason = $this->lastOutputLine($output);

        return mb_strimwidth(
            $reason !== '' ? $reason : 'the restore command exited with an error. See the application log.',
            0,
            500,
            '…'
        );
    }

    private function formatBytes(int $size, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        for ($i = 0; $size > 1024 && $i < count($units) - 1; $i++) {
            $size /= 1024;
        }

        return round($size, $precision).' '.$units[$i];
    }

    /**
     * Smallest of PHP's two request-size limits, in bytes. Zero means
     * unlimited (or unreadable), which lets the browser pick its own slice
     * size.
     */
    private function uploadLimit(): int
    {
        $limits = array_filter([
            $this->iniBytes(ini_get('upload_max_filesize')),
            $this->iniBytes(ini_get('post_max_size')),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? 0 : min($limits);
    }

    private function iniBytes(string|false $value): int
    {
        if ($value === false) {
            return 0;
        }

        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $number = (float) $value;
        $unit = strtolower(substr($value, -1));

        return match ($unit) {
            'g' => (int) ($number * 1024 ** 3),
            'm' => (int) ($number * 1024 ** 2),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }
}
