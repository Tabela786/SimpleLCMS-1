<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Reads config('two_factor.enforcement') and decides whether a user who has
 * not set up two-step login must do so before using the rest of the system.
 */
class TwoFactorEnforcement
{
    public static function enrollmentRequired(): bool
    {
        $setting = strtolower(trim((string) config('two_factor.enforcement', 'required')));

        if ($setting === 'optional') {
            return false;
        }

        // A calendar date is a grace period: not required until that day.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $setting) === 1) {
            $from = Carbon::createFromFormat('!Y-m-d', $setting);
            if ($from === false || $from->format('Y-m-d') !== $setting) {
                return true;
            }

            return now()->startOfDay()->greaterThanOrEqualTo($from->startOfDay());
        }

        // "required", blank, and anything unrecognised: fail closed.
        return true;
    }
}
