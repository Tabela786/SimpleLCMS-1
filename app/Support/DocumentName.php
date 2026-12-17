<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Display names offered when a file is uploaded to a matter.
 * The file's own name is always kept separately as original_name.
 *
 * Shape: "{matter reference} {yyyy-mm-dd} {type} - {original name}"
 * The date is yyyy-mm-dd so a folder of files sorts in date order.
 * Keep resources/js/lib/documentName.ts in step with this.
 */
class DocumentName
{
    public const TYPES = [
        'Letter',
        'Email',
        'Witness statement',
        'Contract',
        'ID',
        'Court form',
        'Invoice',
        'Other',
    ];

    public static function suggest(string $matterNumber, string $originalName, string $type, ?DateTimeInterface $on = null): string
    {
        if (! in_array($type, self::TYPES, true)) {
            $type = 'Other';
        }

        $moment = Carbon::parse($on ?? now());
        $date = $moment->timezone(config('app.timezone') ?: 'Europe/London')->format('Y-m-d');
        $original = trim($originalName) !== '' ? trim($originalName) : 'document';
        $reference = trim($matterNumber) !== '' ? trim($matterNumber) : 'MATTER';
        $name = preg_replace('/\s+/u', ' ', "{$reference} {$date} {$type} - {$original}") ?? '';

        return self::limit(trim($name));
    }

    /**
     * The name written on the document row.
     * Keeping the original wins, then a name the user typed, then a
     * suggestion built from the type, then the original file name.
     */
    public static function displayName(
        string $originalName,
        ?string $chosen,
        ?string $type,
        bool $useOriginal,
        ?string $matterNumber = null,
    ): string {
        $original = trim($originalName) !== '' ? trim($originalName) : 'upload';

        if ($useOriginal) {
            return self::limit($original);
        }

        if ($chosen !== null && trim($chosen) !== '') {
            $name = trim(preg_replace('/\s+/u', ' ', str_replace(['/', '\\'], ' ', $chosen)) ?? '');
            $name = self::withOriginalExtension($name, $original);

            return self::limit($name);
        }

        if ($type !== null && $type !== '' && $matterNumber !== null) {
            return self::suggest($matterNumber, $original, $type);
        }

        return self::limit($original);
    }

    public static function withOriginalExtension(string $name, string $original): string
    {
        $extension = pathinfo($original, PATHINFO_EXTENSION);
        if ($extension === '') {
            return $name;
        }

        if (str_ends_with(strtolower($name), '.'.strtolower($extension))) {
            return $name;
        }

        return $name.'.'.$extension;
    }

    public static function limit(string $name, int $max = 255): string
    {
        if (mb_strlen($name) <= $max) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' ? '.'.$extension : '';
        $room = max(1, $max - mb_strlen($suffix));

        return rtrim(mb_substr($name, 0, $room)).$suffix;
    }
}
