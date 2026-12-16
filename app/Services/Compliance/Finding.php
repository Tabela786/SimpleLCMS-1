<?php

namespace App\Services\Compliance;

/**
 * One problem the health check has found. Stored as a HealthAlert.
 * Amounts stay off the title and the reason so a person without finance
 * access can still be shown the words.
 */
class Finding
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $checkKey,
        public readonly string $area,
        public readonly string $severity,
        public readonly string $fingerprint,
        public readonly ?string $matterId,
        public readonly string $title,
        public readonly string $reason,
        public readonly string $suggestedFix,
        public readonly ?string $amount = null,
        public readonly array $meta = [],
    ) {}
}
