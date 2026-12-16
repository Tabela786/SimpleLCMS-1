<?php

namespace App\Import;

use Carbon\Carbon;

/**
 * Dates on a spreadsheet may be written the British way or as an ISO date.
 * Ambiguous values are not guessed: 03/04/2026 is 3 April, never 4 March.
 */
class Dates
{
    public static function parse(?string $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m)) {
            return self::make((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
        }

        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m)) {
            return self::make((int) $m[3], (int) $m[2], (int) $m[1], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
        }

        return null;
    }

    public static function time(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) {
            $hour = (int) $m[1];
            $minute = (int) $m[2];
            if ($hour > 23 || $minute > 59) {
                return null;
            }

            return sprintf('%02d:%02d', $hour, $minute);
        }

        return null;
    }

    /**
     * Excel stores a date as a day count from 30 December 1899.
     */
    public static function fromExcelSerial(float $serial): ?Carbon
    {
        if ($serial < 20000 || $serial > 80000) {
            return null;
        }

        $whole = (int) floor($serial);
        $fraction = $serial - $whole;
        $date = Carbon::create(1899, 12, 30, 0, 0, 0)?->addDays($whole);
        if ($date === null) {
            return null;
        }

        if ($fraction > 0) {
            $date->addSeconds((int) round($fraction * 86400));
        }

        return $date;
    }

    public static function money(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = str_replace(['£', ',', ' '], '', trim($value));
        if ($clean === '' || ! preg_match('/^-?\d+(\.\d+)?$/', $clean)) {
            return null;
        }

        return number_format((float) $clean, 2, '.', '');
    }

    private static function make(int $year, int $month, int $day, int $hour, int $minute, int $second): ?Carbon
    {
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return Carbon::create($year, $month, $day, $hour, $minute, $second);
    }
}
