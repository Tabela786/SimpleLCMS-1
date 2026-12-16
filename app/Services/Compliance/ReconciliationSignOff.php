<?php

namespace App\Services\Compliance;

use App\Models\BankReconciliation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Where the health check reads "when was the client account last reconciled?".
 *
 * This branch stores the date the reconciliation was run
 * (bank_reconciliations.reconciliation_date). Pull request #13, not yet
 * merged, adds signed_off_at for the COFA sign-off and locks that row.
 * When that column exists, only a real sign-off counts — a snapshot that
 * was never signed does not clear the alert. Change this class, and nowhere
 * else, when that column lands.
 */
class ReconciliationSignOff
{
    /**
     * @return array{uses_sign_off: bool, signed_off_at: ?Carbon, recorded_at: ?Carbon}
     */
    public function dates(string $firmId): array
    {
        $usesSignOff = Schema::hasColumn('bank_reconciliations', 'signed_off_at');

        $recorded = BankReconciliation::query()
            ->where('firm_id', $firmId)
            ->orderByDesc('reconciliation_date')
            ->orderByDesc('created_at')
            ->value('reconciliation_date');

        $signed = null;
        if ($usesSignOff) {
            $signed = BankReconciliation::query()
                ->where('firm_id', $firmId)
                ->whereNotNull('signed_off_at')
                ->orderByDesc('signed_off_at')
                ->value('signed_off_at');
        }

        return [
            'uses_sign_off' => $usesSignOff,
            'signed_off_at' => $signed ? Carbon::parse($signed) : null,
            'recorded_at' => $recorded ? Carbon::parse($recorded)->startOfDay() : null,
        ];
    }

    /**
     * Overdue when there is no date, or the date is strictly more than five
     * weeks ago. A reconciliation dated exactly 35 days ago is still inside
     * the five weeks.
     */
    public function isOverdue(?Carbon $at, Carbon $today): bool
    {
        if ($at === null) {
            return true;
        }

        $limit = $today->copy()->timezone('Europe/London')->startOfDay()->subDays(HealthCheckSettings::RECONCILIATION_DAYS);

        return $at->copy()->timezone('Europe/London')->startOfDay()->lt($limit);
    }
}
