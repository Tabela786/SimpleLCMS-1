<?php

namespace Tests\Feature;

use App\Mail\BackupFailedMail;
use App\Models\User;
use App\Support\BackupArchive;
use App\Support\BackupCipher;
use App\Support\BackupCipherException;
use App\Support\BackupRetention;
use App\Support\BackupSettings;
use App\Support\BackupStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Encrypted backups. Files live in a temporary folder so the tests never
 * touch a real document store. The backup key is generated for the test.
 */
class BackupEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private string $work;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/sl-backup-'.bin2hex(random_bytes(4));

        foreach (['docs', 'logos', 'avatars', 'backups'] as $directory) {
            mkdir($this->work.'/'.$directory, 0700, true);
        }

        if (blank(config('app.key'))) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        $this->key = 'base64:'.base64_encode(random_bytes(32));

        config([
            'backup.directory' => $this->work.'/backups',
            'backup.documents_path' => $this->work.'/docs',
            'backup.logos_path' => $this->work.'/logos',
            'backup.avatars_path' => $this->work.'/avatars',
            'backup.encryption_key' => $this->key,
            'backup.retention_days' => 30,
            'backup.schedule_time' => '02:00',
            'backup.timezone' => 'Europe/London',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->work) && is_dir($this->work)) {
            (new Process(['rm', '-rf', $this->work]))->run();
        }

        parent::tearDown();
    }

    public function test_a_backup_file_cannot_be_read_without_the_key(): void
    {
        $this->plantFiles();

        $archive = $this->makeBackup();
        $stored = (string) file_get_contents($archive);

        $this->assertStringStartsWith(BackupCipher::MAGIC, $stored);
        $this->assertNotSame("\x1f\x8b", substr($stored, 0, 2));
        $this->assertStringNotContainsString('dummy-document-alpha', $stored);
        $this->assertStringNotContainsString('dummy-logo-beta', $stored);
        $this->assertStringNotContainsString('dummy-photo-gamma', $stored);
        $this->assertStringNotContainsString($this->keyMaterial(), $stored);

        config(['backup.encryption_key' => null]);

        try {
            BackupCipher::decrypt($archive, $this->work.'/should-not-exist.tmp');
            $this->fail('Decryption without a key should have been refused.');
        } catch (BackupCipherException $e) {
            $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->work.'/should-not-exist.tmp');
    }

    public function test_streaming_encryption_round_trips_a_file_larger_than_one_chunk(): void
    {
        $plain = $this->work.'/plain.bin';
        $cipher = $this->work.'/cipher.bin';
        $restored = $this->work.'/restored.bin';
        $marker = 'dummy-secret-phrase-kept-out-of-the-file';
        $payload = $marker.random_bytes(1048576 + 64).$marker;
        file_put_contents($plain, $payload);

        BackupCipher::encrypt($plain, $cipher);

        $stored = (string) file_get_contents($cipher);
        $this->assertStringStartsWith(BackupCipher::MAGIC, $stored);
        $this->assertStringNotContainsString($marker, $stored);

        BackupCipher::decrypt($cipher, $restored);
        $this->assertSame(hash('sha256', $payload), hash_file('sha256', $restored));
    }

    public function test_restore_with_the_key_puts_back_the_original_dummy_files(): void
    {
        Mail::fake();
        $this->plantFiles();

        $archive = $this->makeBackup(['--scheduled' => true]);
        $plain = $this->decryptToTemp($archive);
        $listing = $this->tarListing($plain);

        $this->assertStringContainsString('firm-logos/', $listing);
        $this->assertStringContainsString('avatars/', $listing);
        $this->assertStringContainsString('letter.txt', $listing);
        $this->assertDoesNotMatchRegularExpression('#(^|/)\\.env$#m', $this->rootSettingsLines($listing));
        $this->assertStringNotContainsString($this->keyMaterial(), (string) file_get_contents($plain));
        @unlink($plain);

        file_put_contents($this->work.'/docs/letter.txt', 'changed-after-backup');
        file_put_contents($this->work.'/logos/logo.png', 'changed-logo');
        file_put_contents($this->work.'/avatars/photo.png', 'changed-photo');

        $this->assertSame(0, Artisan::call('app:restore', [
            'file' => $archive,
            '--force' => true,
            '--no-database' => true,
        ]));

        $this->assertSame('dummy-document-alpha', file_get_contents($this->work.'/docs/letter.txt'));
        $this->assertSame('dummy-logo-beta', file_get_contents($this->work.'/logos/logo.png'));
        $this->assertSame('dummy-photo-gamma', file_get_contents($this->work.'/avatars/photo.png'));
        $this->assertFileDoesNotExist($this->work.'/logos/.included');
        $this->assertSame([], glob($this->work.'/backups/*.tmp') ?: []);
        $this->assertSame([], glob($this->work.'/backups/*.partial') ?: []);

        $status = BackupStatus::lastAutomatic();
        $this->assertNotNull($status);
        $this->assertTrue($status['succeeded']);
        $this->assertTrue($status['encrypted']);
        Mail::assertNotSent(BackupFailedMail::class);

        $meta = json_decode((string) file_get_contents(BackupArchive::metaPathFor($archive)), true);
        $this->assertTrue($meta['encrypted']);
        $this->assertTrue($meta['checked']);
        $this->assertTrue($meta['contents']['logos']);
        $this->assertTrue($meta['contents']['avatars']);
    }

    public function test_database_dump_is_inside_the_encrypted_backup_and_the_key_is_not(): void
    {
        $this->plantFiles();
        $archive = $this->makeBackup(['--no-database' => false]);
        $plain = $this->decryptToTemp($archive);

        $dump = $this->tarMember($plain, 'database.sql');
        $this->assertNotSame('', trim($dump));
        $this->assertStringContainsString('CREATE TABLE', $dump);
        $this->assertStringNotContainsString($this->keyMaterial(), $dump);
        @unlink($plain);
    }

    public function test_wrong_key_and_a_damaged_file_are_refused(): void
    {
        $this->plantFiles();
        $archive = $this->makeBackup();
        file_put_contents($this->work.'/docs/letter.txt', 'sentinel-must-stay');

        $wrong = 'base64:'.base64_encode(random_bytes(32));
        config(['backup.encryption_key' => $wrong]);

        $exit = Artisan::call('app:restore', [
            'file' => $archive,
            '--force' => true,
            '--no-database' => true,
        ]);

        $wrongKeyOutput = strtolower(Artisan::output());
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('wrong', $wrongKeyOutput);
        $this->assertStringContainsString('damaged', $wrongKeyOutput);
        $this->assertSame('sentinel-must-stay', file_get_contents($this->work.'/docs/letter.txt'));
        $this->assertSame([], glob($this->work.'/backups/*.tmp') ?: []);

        config(['backup.encryption_key' => $this->key]);
        $bytes = file_get_contents($archive);
        $bytes[80] = $bytes[80] === 'A' ? 'B' : 'A';
        file_put_contents($archive, $bytes);

        $exit = Artisan::call('app:restore', [
            'file' => $archive,
            '--force' => true,
            '--no-database' => true,
        ]);
        $damagedOutput = strtolower(Artisan::output());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('damaged', $damagedOutput);
        $this->assertSame('sentinel-must-stay', file_get_contents($this->work.'/docs/letter.txt'));
    }

    public function test_an_older_unencrypted_backup_can_still_be_restored(): void
    {
        $name = 'backup-2026-01-01-00-00-00-abcdef12';
        $stage = $this->work.'/backups/'.$name;
        mkdir($stage.'/storage', 0700, true);
        file_put_contents($stage.'/manifest.json', json_encode([
            'version' => 1,
            'created_at' => '2026-01-01T00:00:00+00:00',
            'contents' => ['database' => false, 'files' => true],
        ]));
        file_put_contents($stage.'/storage/old.txt', 'old-unencrypted-body');

        $archive = $this->work.'/backups/'.$name.'.tar.gz';
        (new Process(['tar', '-czf', $archive, '-C', $this->work.'/backups', $name]))->mustRun();
        BackupArchive::sign($archive);
        (new Process(['rm', '-rf', $stage]))->run();

        file_put_contents($this->work.'/docs/current.txt', 'will-be-replaced');
        file_put_contents($this->work.'/logos/keep.png', 'logo-not-in-old-backup');

        $this->assertSame(0, Artisan::call('app:restore', [
            'file' => $archive,
            '--force' => true,
            '--no-database' => true,
        ]));

        $this->assertSame('old-unencrypted-body', file_get_contents($this->work.'/docs/old.txt'));
        $this->assertFileDoesNotExist($this->work.'/docs/current.txt');
        $this->assertSame('logo-not-in-old-backup', file_get_contents($this->work.'/logos/keep.png'));
        $this->assertFalse(BackupCipher::isEncrypted($archive));
    }

    public function test_the_schedule_includes_the_daily_backup(): void
    {
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->first(function ($scheduled) {
            return str_contains((string) $scheduled->command, 'app:backup');
        });

        $this->assertNotNull($event);
        $this->assertSame('0 2 * * *', $event->expression);
        $this->assertStringContainsString('--cleanup', (string) $event->command);
        $this->assertStringContainsString('--scheduled', (string) $event->command);

        $timezone = $event->timezone;
        if ($timezone instanceof \DateTimeZone) {
            $timezone = $timezone->getName();
        }

        $this->assertSame('Europe/London', (string) $timezone);
        $this->assertSame('02:00', BackupSettings::scheduleTime());
        $this->assertSame('Daily at 02:00 (Europe/London)', BackupSettings::label());

        config(['backup.schedule_time' => '25:99']);
        $this->assertSame('02:00', BackupSettings::scheduleTime());

        config(['backup.retention_days' => 0]);
        $this->assertSame(30, BackupSettings::retentionDays());
        config(['backup.retention_days' => 10]);
        $this->assertSame(10, BackupSettings::retentionDays());
    }

    public function test_cleanup_keeps_backups_for_the_configured_number_of_days(): void
    {
        config(['backup.retention_days' => 10]);

        $keep = $this->touchBackup('backup-2026-06-01-00-00-00-aaaa1111.tar.gz', now()->subDays(9)->getTimestamp());
        $drop = $this->touchBackup('backup-2026-01-01-00-00-00-bbbb2222.tar.gz', now()->subDays(11)->getTimestamp());
        file_put_contents($this->work.'/backups/notes.txt', 'not a backup');
        file_put_contents(BackupStatus::path(), '{"ran_at":"2026-12-01T02:00:00+00:00","succeeded":true}');

        $deleted = BackupRetention::prune($this->work.'/backups');

        $this->assertSame(['backup-2026-01-01-00-00-00-bbbb2222.tar.gz'], $deleted);
        $this->assertFileExists($keep);
        $this->assertFileDoesNotExist($drop);
        $this->assertFileDoesNotExist($drop.'.sig');
        $this->assertFileDoesNotExist($drop.'.meta.json');
        $this->assertFileDoesNotExist($drop.'.mac');
        $this->assertFileExists($this->work.'/backups/notes.txt');
        $this->assertFileExists(BackupStatus::path());

        $this->plantFiles();
        $old = $this->touchBackup('backup-2025-01-01-00-00-00-cccc3333.tar.gz', now()->subDays(40)->getTimestamp());
        config(['backup.retention_days' => 30]);
        $this->makeBackup(['--cleanup' => true]);

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($old.'.sig');
        $this->assertFileDoesNotExist($old.'.meta.json');
        $this->assertFileExists($keep);
    }

    public function test_a_failed_backup_is_recorded_and_the_super_admin_is_emailed(): void
    {
        Mail::fake();
        $active = $this->superAdmin('active-backup@example.com');
        $second = $this->superAdmin('second-backup@example.com');
        $inactive = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => false,
            'email' => 'inactive-backup@example.com',
        ]);
        $inactive->assignRole('super_admin');

        $this->plantFiles();
        $old = $this->touchBackup('backup-2025-01-01-00-00-00-dddd4444.tar.gz', now()->subDays(400)->getTimestamp());
        config(['backup.encryption_key' => null]);

        $exit = Artisan::call('app:backup', [
            '--scheduled' => true,
            '--cleanup' => true,
            '--no-database' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY', Artisan::output());
        $this->assertFileExists($old);
        $this->assertSame([], glob($this->work.'/backups/backup-*.tar.gz.partial') ?: []);
        $this->assertCount(1, glob($this->work.'/backups/backup-*.tar.gz') ?: []);

        foreach (glob($this->work.'/backups/*') ?: [] as $file) {
            if (is_file($file)) {
                $this->assertStringNotContainsString('dummy-document-alpha', (string) file_get_contents($file));
            }
        }

        $status = BackupStatus::lastAutomatic();
        $this->assertNotNull($status);
        $this->assertFalse($status['succeeded']);
        $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY', (string) $status['message']);

        Mail::assertSent(BackupFailedMail::class, 2);
        Mail::assertSent(BackupFailedMail::class, fn (BackupFailedMail $mail) => $mail->hasTo($active->email));
        Mail::assertSent(BackupFailedMail::class, fn (BackupFailedMail $mail) => $mail->hasTo($second->email));
        Mail::assertNotSent(BackupFailedMail::class, fn (BackupFailedMail $mail) => $mail->hasTo($inactive->email));

        config(['backup.encryption_key' => $this->key]);
        $this->assertSame(0, Artisan::call('app:backup', ['--no-database' => true]));
        $still = BackupStatus::lastAutomatic();
        $this->assertNotNull($still);
        $this->assertFalse($still['succeeded']);
    }

    public function test_a_missing_or_invalid_key_does_not_write_an_unencrypted_backup(): void
    {
        $this->plantFiles();
        config(['backup.encryption_key' => '']);

        $this->assertSame(1, Artisan::call('app:backup', ['--no-database' => true]));
        $this->assertStringContainsString('no unencrypted backup was written', strtolower(Artisan::output()));
        $this->assertSame([], glob($this->work.'/backups/backup-*.tar.gz') ?: []);

        config(['backup.encryption_key' => 'not-a-real-key']);
        $this->assertSame(1, Artisan::call('app:backup', ['--no-database' => true]));
        $this->assertStringContainsString('not usable', strtolower(Artisan::output()));

        config(['backup.encryption_key' => config('app.key')]);
        $this->assertSame(1, Artisan::call('app:backup', ['--no-database' => true]));
        $this->assertStringContainsString('different from APP_KEY', Artisan::output());
        $this->assertSame([], glob($this->work.'/backups/*.partial') ?: []);
    }

    public function test_only_the_super_admin_can_see_download_restore_or_delete_backups(): void
    {
        $this->plantFiles();
        $archive = $this->makeBackup();
        $name = basename($archive);
        $admin = $this->superAdmin('screen-backup@example.com');

        $this->actingAsUser($admin)
            ->get('/superadmin/backups')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('SuperAdmin/Backups/Index')
                ->where('scheduleLabel', 'Daily at 02:00 (Europe/London)')
                ->where('retentionDays', 30)
                ->where('offServerCopy', 'Off-server copy: not set up yet (planned with UK hosting)')
                ->where('encryptionKeySet', true)
                ->where('backups.0.encrypted', true)
                ->where('backups.0.filename', $name)
            );

        $download = $this->actingAsUser($admin)->get('/superadmin/backups/'.$name);
        $download->assertOk();
        $binary = $download->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $binary);
        $bytes = (string) file_get_contents($binary->getFile()->getPathname());
        $this->assertStringStartsWith(BackupCipher::MAGIC, $bytes);
        $this->assertStringNotContainsString('dummy-document-alpha', $bytes);

        [$firm, $staff] = $this->createFirmAndUser(['role' => 'lawyer']);
        $this->assertNotNull($firm);

        $this->actingAsUser($staff)->get('/superadmin/backups')->assertForbidden();
        $this->actingAsUser($staff)->post('/superadmin/backups')->assertForbidden();
        $this->actingAsUser($staff)->get('/superadmin/backups/'.$name)->assertForbidden();
        $this->actingAsUser($staff)->post('/superadmin/backups/restore', [
            'filename' => $name,
        ])->assertForbidden();
        $this->actingAsUser($staff)->delete('/superadmin/backups/'.$name)->assertForbidden();
        $this->assertFileExists($archive);
    }

    public function test_the_backups_screen_shows_when_the_key_is_missing_and_when_the_nightly_run_failed(): void
    {
        Mail::fake();
        $admin = $this->superAdmin('nightly-backup@example.com');
        config(['backup.encryption_key' => null]);

        $this->assertSame(1, Artisan::call('app:backup', [
            '--scheduled' => true,
            '--no-database' => true,
        ]));

        $this->actingAsUser($admin)
            ->get('/superadmin/backups')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('encryptionKeySet', false)
                ->where('lastAutomatic.succeeded', false)
                ->where('offServerCopy', 'Off-server copy: not set up yet (planned with UK hosting)')
            );
    }

    private function plantFiles(): void
    {
        file_put_contents($this->work.'/docs/letter.txt', 'dummy-document-alpha');
        file_put_contents($this->work.'/logos/logo.png', 'dummy-logo-beta');
        file_put_contents($this->work.'/avatars/photo.png', 'dummy-photo-gamma');
    }

    /**
     * @param  array<string, bool>  $options
     */
    private function makeBackup(array $options = []): string
    {
        // Skip the database unless a test asks for it. A dump needs the
        // local test server; file checks do not.
        $options += ['--no-database' => true];

        $exit = Artisan::call('app:backup', $options);
        $this->assertSame(0, $exit, Artisan::output());

        $files = glob($this->work.'/backups/backup-*.tar.gz') ?: [];
        $this->assertNotEmpty($files);

        usort($files, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        return $files[0];
    }

    private function decryptToTemp(string $archive): string
    {
        $plain = $this->work.'/backups/inspect-'.bin2hex(random_bytes(4)).'.tmp';
        BackupCipher::decrypt($archive, $plain);

        return $plain;
    }

    private function tarListing(string $archive): string
    {
        $process = new Process(['tar', '-tzf', $archive]);
        $process->mustRun();

        return $process->getOutput();
    }

    private function tarMember(string $archive, string $suffix): string
    {
        foreach (preg_split('/\R/', trim($this->tarListing($archive))) ?: [] as $member) {
            if (str_ends_with($member, '/'.$suffix) || $member === $suffix) {
                $process = new Process(['tar', '-xOzf', $archive, $member]);
                $process->mustRun();

                return $process->getOutput();
            }
        }

        $this->fail("Archive has no {$suffix} member.");
    }

    private function rootSettingsLines(string $listing): string
    {
        $lines = [];

        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            $parts = explode('/', rtrim($line, '/'));
            $name = array_pop($parts);

            if ($name === '.env' && array_intersect($parts, ['storage', 'firm-logos', 'avatars']) === []) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    private function touchBackup(string $name, int $modified): string
    {
        $path = $this->work.'/backups/'.$name;
        file_put_contents($path, 'old-backup');
        file_put_contents($path.'.sig', 'signature');
        file_put_contents($path.'.meta.json', '{}');
        file_put_contents($path.'.mac', 'mac');
        touch($path, $modified);

        return $path;
    }

    private function superAdmin(string $email): User
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
            'email' => $email,
        ]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function keyMaterial(): string
    {
        return str_starts_with($this->key, 'base64:') ? substr($this->key, 7) : $this->key;
    }
}
