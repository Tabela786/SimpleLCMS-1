<?php

namespace App\Support;

use RuntimeException;

/**
 * A backup could not be encrypted or decrypted. The message is safe to show:
 * it never includes the backup key or the contents of the archive.
 */
class BackupCipherException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind)
    {
        parent::__construct($message);
    }

    public function isKeyProblem(): bool
    {
        return in_array($this->kind, ['missing_key', 'invalid_key', 'missing_sodium'], true);
    }
}
