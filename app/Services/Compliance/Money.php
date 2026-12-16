<?php

namespace App\Services\Compliance;

class Money
{
    public static function of(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    public static function label(string $amount): string
    {
        $formatted = '£'.number_format(abs((float) $amount), 2);

        return bccomp($amount, '0', 2) < 0
            ? 'Overdrawn by '.$formatted
            : $formatted;
    }
}
