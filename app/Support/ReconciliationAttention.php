<?php

namespace App\Support;

use App\Models\BankReconciliation;

/**
 * SRA Accounts Rules 2019, rule 8.3: the client account is reconciled,
 * and the record signed off, at least every five weeks.
 */
class ReconciliationAttention
{
    public const INTERVAL_DAYS = 35;

    /**
     * A short sentence for people who can see accounts, or null when the
     * last sign-off is still within five weeks. No money figures.
     */
    public static function message(string $firmId): ?string
    {
        $last = BankReconciliation::query()
            ->where('firm_id', $firmId)
            ->where('workflow_status', 'signed_off')
            ->orderByDesc('signed_off_at')
            ->first();

        if ($last === null || $last->signed_off_at === null) {
            return 'Client account reconciliation has not been signed off yet. The SRA expects a sign-off at least every five weeks.';
        }

        $signedOn = $last->signed_off_at->copy()->startOfDay();
        $cutoff = now()->startOfDay()->subDays(self::INTERVAL_DAYS);

        if ($signedOn->lt($cutoff)) {
            return 'Client account reconciliation is overdue. The last sign-off was on '
                .$signedOn->format('d.m.Y')
                .', which is more than five weeks ago.';
        }

        return null;
    }
}
