<?php

namespace App\Models\Concerns;

use App\Models\BankReconciliation;
use RuntimeException;

/**
 * A signed-off reconciliation is a permanent record. Lines that belong to
 * it cannot be edited or removed; a correction is a new reconciliation.
 */
trait LocksSignedReconciliation
{
    public static function bootLocksSignedReconciliation(): void
    {
        $guard = function ($model) {
            if (! $model->bank_reconciliation_id) {
                return;
            }

            $parent = BankReconciliation::acrossAllFirms()
                ->whereKey($model->bank_reconciliation_id)
                ->first(['id', 'firm_id', 'workflow_status']);

            if ($parent === null || $parent->firm_id !== $model->firm_id || $parent->workflow_status === 'signed_off') {
                throw new RuntimeException('A signed-off reconciliation is locked. Start a new reconciliation.');
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }
}
