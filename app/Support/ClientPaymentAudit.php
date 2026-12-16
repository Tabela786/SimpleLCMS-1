<?php

namespace App\Support;

use App\Models\FinancialTransaction;
use App\Models\User;

/**
 * One activity-log shape for client-account payments, so the person who
 * entered it, the person who decided it, the times and any reason are
 * always stored together.
 */
class ClientPaymentAudit
{
    public static function log(string $description, FinancialTransaction $transaction, User $actor, array $extra = []): void
    {
        $transaction->loadMissing(['creator:id,full_name']);

        activity()
            ->causedBy($actor)
            ->performedOn($transaction)
            ->withProperties(array_merge([
                'submitted_by' => $transaction->created_by,
                'submitted_by_name' => $transaction->creator?->full_name,
                'submitted_at' => $transaction->created_at?->toIso8601String(),
                'transaction_type' => $transaction->transaction_type,
                'payee_kind' => $transaction->payee_kind,
                'amount' => $transaction->amount !== null ? number_format((float) $transaction->amount, 2, '.', '') : null,
                'matter_id' => $transaction->matter_id,
            ], $extra))
            ->log($description);
    }
}
