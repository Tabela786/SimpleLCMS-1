<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Services\Compliance\Finding;
use App\Services\Compliance\Money;

class ClientLedgerDebitCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $rows = LedgerPosting::query()
            ->where('firm_id', $firm->id)
            ->where('account_type', 'matter_client')
            ->groupBy('matter_id')
            ->selectRaw("matter_id, SUM(CASE WHEN entry_type = 'credit' THEN amount ELSE -amount END) as balance")
            ->get();

        $debitIds = [];
        foreach ($rows as $row) {
            if (bccomp(Money::of($row->balance), '0', 2) < 0) {
                $debitIds[] = $row->matter_id;
            }
        }

        if ($debitIds === []) {
            return [];
        }

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $debitIds)
            ->get()
            ->keyBy('id');

        $findings = [];
        foreach ($rows as $row) {
            $balance = Money::of($row->balance);
            if (bccomp($balance, '0', 2) >= 0) {
                continue;
            }
            $matter = $matters->get($row->matter_id);
            if (! $matter) {
                continue;
            }

            $findings[] = new Finding(
                checkKey: 'client_ledger_debit',
                area: 'accounts',
                severity: 'serious',
                fingerprint: 'client_ledger_debit:'.$matter->id,
                matterId: $matter->id,
                title: 'Client ledger is overdrawn',
                reason: 'The client ledger for '.$matter->matter_number.' is in debit. A client account must not be overdrawn.',
                suggestedFix: 'Review this client ledger and put the shortfall right before any further payment is made from the client account.',
                amount: $balance,
                meta: ['matter_number' => $matter->matter_number],
            );
        }

        return $findings;
    }
}
