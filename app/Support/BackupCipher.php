<?php

namespace App\Support;

/**
 * Encrypts a backup archive with libsodium secretstream (XChaCha20-Poly1305).
 *
 * The file is encrypted in chunks so a large document store is never held in
 * memory. Each chunk is authenticated. A wrong key or a damaged file fails
 * closed. The backup key is not written into the file.
 *
 * Layout: 8-byte magic "SLBKENC1", the secretstream header, then length-prefixed
 * ciphertext chunks. The last chunk is marked final. An ordinary .tar.gz does
 * not start with this magic, so older unencrypted backups stay recognisable.
 */
class BackupCipher
{
    public const MAGIC = 'SLBKENC1';

    private const CHUNK_BYTES = 1048576;

    public const CANNOT_OPEN = 'The backup could not be opened. The encryption key is wrong, or the file is damaged.';

    public static function isEncrypted(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $magic = fread($handle, strlen(self::MAGIC));
        fclose($handle);

        return $magic === self::MAGIC;
    }

    public static function hasKey(): bool
    {
        try {
            self::keyBytes();

            return true;
        } catch (BackupCipherException) {
            return false;
        }
    }

    public static function assertKey(): void
    {
        self::keyBytes();
    }

    public static function encrypt(string $plaintextPath, string $ciphertextPath): void
    {
        $key = self::keyBytes();
        $input = fopen($plaintextPath, 'rb');
        $output = fopen($ciphertextPath, 'wb');

        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            sodium_memzero($key);

            throw new BackupCipherException('The backup could not be encrypted because a file could not be opened.', 'encrypt_failed');
        }

        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            self::writeAll($output, self::MAGIC);
            self::writeAll($output, $header);

            $chunk = fread($input, self::CHUNK_BYTES);

            if ($chunk === false) {
                throw new BackupCipherException('The backup could not be read while it was being encrypted.', 'encrypt_failed');
            }

            if ($chunk === '') {
                self::writeFrame($output, $state, '', true);
            }

            while ($chunk !== '') {
                $next = fread($input, self::CHUNK_BYTES);

                if ($next === false) {
                    throw new BackupCipherException('The backup could not be read while it was being encrypted.', 'encrypt_failed');
                }

                self::writeFrame($output, $state, $chunk, $next === '');
                $chunk = $next;
            }

            fflush($output);
        } catch (BackupCipherException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BackupCipherException('The backup could not be encrypted.', 'encrypt_failed');
        } finally {
            fclose($input);
            fclose($output);
            sodium_memzero($key);
        }

        @chmod($ciphertextPath, 0600);
    }

    /**
     * Decrypt to a private file. The caller deletes that file when finished.
     */
    public static function decrypt(string $ciphertextPath, string $plaintextPath): void
    {
        $output = fopen($plaintextPath, 'wb');

        if ($output === false) {
            throw new BackupCipherException('The decrypted backup could not be written.', 'decrypt_failed');
        }

        try {
            self::withPlaintext($ciphertextPath, function (string $chunk) use ($output): void {
                self::writeAll($output, $chunk);
            });
        } catch (\Throwable $e) {
            fclose($output);
            @unlink($plaintextPath);

            throw $e;
        }

        fclose($output);
        @chmod($plaintextPath, 0600);
    }

    /**
     * Stream-decrypt and confirm the plaintext is the signed .tar.gz.
     * Nothing is written to disk.
     */
    public static function assertPlaintextMatches(string $ciphertextPath, string $expectedHexMac, string $hmacKey): void
    {
        $context = hash_init('sha256', HASH_HMAC, $hmacKey);
        $checkedHeader = false;

        self::withPlaintext($ciphertextPath, function (string $chunk) use ($context, &$checkedHeader): void {
            if (! $checkedHeader) {
                if (! str_starts_with($chunk, "\x1f\x8b")) {
                    throw new BackupCipherException('The decrypted backup is not a valid archive.', 'decrypt_failed');
                }
                $checkedHeader = true;
            }

            hash_update($context, $chunk);
        });

        if (! $checkedHeader) {
            throw new BackupCipherException('The decrypted backup is empty.', 'decrypt_failed');
        }

        $actual = hash_final($context);

        if (strlen($expectedHexMac) !== strlen($actual) || ! hash_equals($expectedHexMac, $actual)) {
            throw new BackupCipherException(
                'The backup check failed. The encrypted file does not match its signature, so it was not kept.',
                'check_failed'
            );
        }
    }

    private static function withPlaintext(string $ciphertextPath, callable $onChunk): void
    {
        $key = self::keyBytes();
        $input = fopen($ciphertextPath, 'rb');

        if ($input === false) {
            sodium_memzero($key);

            throw new BackupCipherException('The backup file could not be read.', 'decrypt_failed');
        }

        try {
            $magic = fread($input, strlen(self::MAGIC));

            if ($magic !== self::MAGIC) {
                throw new BackupCipherException('This file is not an encrypted backup.', 'decrypt_failed');
            }

            $headerLength = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
            $header = fread($input, $headerLength);

            if (! is_string($header) || strlen($header) !== $headerLength) {
                throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
            }

            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $maximum = self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            $sawFinal = false;

            while (! feof($input)) {
                $lengthBytes = fread($input, 4);

                if ($lengthBytes === false) {
                    throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
                }

                if ($lengthBytes === '') {
                    break;
                }

                if (strlen($lengthBytes) !== 4) {
                    throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
                }

                $length = unpack('N', $lengthBytes)[1];

                if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $length > $maximum) {
                    throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
                }

                $cipher = self::readExact($input, $length);
                $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, '');

                if ($pulled === false) {
                    throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
                }

                [$plain, $tag] = $pulled;
                $onChunk($plain);

                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $sawFinal = true;
                    break;
                }
            }

            if (! $sawFinal) {
                throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
            }

            $extra = fread($input, 1);

            if ($extra !== '' && $extra !== false) {
                throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
            }
        } catch (BackupCipherException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
        } finally {
            fclose($input);
            sodium_memzero($key);
        }
    }

    private static function keyBytes(): string
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new BackupCipherException(
                'The server cannot encrypt backups because the sodium extension is missing. No backup was written.',
                'missing_sodium'
            );
        }

        $configured = config('backup.encryption_key');

        if (! is_string($configured) || trim($configured) === '') {
            throw new BackupCipherException(
                'BACKUP_ENCRYPTION_KEY is not set. Refusing to continue, and no unencrypted backup was written.',
                'missing_key'
            );
        }

        $configured = trim($configured);
        $encoded = str_starts_with($configured, 'base64:') ? substr($configured, 7) : $configured;
        $decoded = base64_decode($encoded, true);
        $expected = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;

        if ($decoded === false || strlen($decoded) !== $expected) {
            throw new BackupCipherException(
                'BACKUP_ENCRYPTION_KEY is not usable. It must be a 32-byte key, base64-encoded, like APP_KEY, and different from APP_KEY. Refusing to continue, and no unencrypted backup was written.',
                'invalid_key'
            );
        }

        try {
            $appKey = BackupArchive::hmacKey();
        } catch (\Throwable) {
            $appKey = null;
        }

        if (is_string($appKey) && strlen($appKey) === strlen($decoded) && hash_equals($appKey, $decoded)) {
            sodium_memzero($decoded);

            throw new BackupCipherException(
                'BACKUP_ENCRYPTION_KEY must be different from APP_KEY. Refusing to continue, and no unencrypted backup was written.',
                'invalid_key'
            );
        }

        return $decoded;
    }

    /**
     * @param  resource  $output
     */
    private static function writeFrame($output, string &$state, string $plain, bool $final): void
    {
        $tag = $final
            ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
            : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, '', $tag);
        self::writeAll($output, pack('N', strlen($cipher)));
        self::writeAll($output, $cipher);
    }

    /**
     * @param  resource  $output
     */
    private static function writeAll($output, string $bytes): void
    {
        $written = fwrite($output, $bytes);

        if ($written !== strlen($bytes)) {
            throw new BackupCipherException('The encrypted backup could not be written.', 'encrypt_failed');
        }
    }

    /**
     * @param  resource  $input
     */
    private static function readExact($input, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $part = fread($input, $length - strlen($buffer));

            if ($part === false || $part === '') {
                throw new BackupCipherException(self::CANNOT_OPEN, 'decrypt_failed');
            }

            $buffer .= $part;
        }

        return $buffer;
    }
}
