<?php

namespace App\Services\Compliance;

use Illuminate\Support\Carbon;

class UkDate
{
    public static function format(Carbon|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return Carbon::parse($date)->timezone('Europe/London')->format('d.m.Y');
    }
}
