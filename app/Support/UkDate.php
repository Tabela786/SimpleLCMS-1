<?php

namespace App\Support;

/**
 * British day.month.year dates (16.12.2026) in the application timezone.
 */
class UkDate
{
    public static function format(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return \Carbon\Carbon::parse($value)
            ->timezone(config('app.timezone', 'Europe/London'))
            ->format('d.m.Y');
    }
}
