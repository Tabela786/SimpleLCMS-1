<?php

namespace App\Services\Compliance\Checks;

use App\Models\FinancialTransaction;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\Matter;
use App\Services\Compliance\Finding;
use App\Services\Compliance\Money;
use App\Services\Compliance\UkDate;

/**
 * SRA Accounts Rule 4.3: client money moves to the office account only after
 * a bill (or other written notice of costs) has been given, and only for the
 * sum on that bill. The ledger already requires a reference. This check asks
 * whether that reference is a bill that has actually been given, and whether
 * the transfers stay within it.
 */
class UnbilledTransferCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $reversed = FinancialTransaction::query()
            ->where('firm_id', $firm->id)
            ->whereNotNull('reversal_of_id')
            ->pluck('reversal_of_id');

        $query = FinancialTransaction::query()
            ->where('firm_id', $firm->id)
            ->where('transaction_type', 'client_to_office_transfer')
            ->with(['postings' => fn ($q) => $q->where('account_type', 'matter_client')->where('entry_type', 'debit')]);

        if ($reversed->isNotEmpty()) {
            $query->whereNotIn('id', $reversed->all());
        }

        $transfers = $query->get();
        if ($transfers->isEmpty()) {
            return [];
        }

        $invoices = Invoice::query()
            ->where('firm_id', $firm->id)
            ->whereNotIn('status', ['cancelled'])
            ->get();

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $transfers->pluck('matter_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $findings = [];
        /** @var array<string, array{invoice: Invoice, total: string}> $matched */
        $matched = [];

        foreach ($transfers as $transfer) {
            $amount = Money::of($transfer->postings->sum(fn ($posting) => (float) $posting->amount));
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }

            $invoice = $this->matchingBill($invoices, $transfer);
            if (! $invoice || ! $this->billWasGiven($invoice)) {
                $matter = $matters->get($transfer->matter_id);
                $number = $matter?->matter_number ?? 'a matter';
                $ref = trim((string) $transfer->reference);
                $findings[] = new Finding(
                    checkKey: 'unbilled_client_transfer',
                    area: 'accounts',
                    severity: 'serious',
                    fingerprint: 'unbilled_transfer:'.$transfer->id,
                    matterId: $transfer->matter_id,
                    title: 'Client money transferred without a bill',
                    reason: 'On '.$number.', client money was transferred to the office account on '.UkDate::format($transfer->transaction_date)
                        .($ref !== '' ? ' with reference "'.$ref.'"' : '')
                        .'. That is not a bill that has been given to the client.',
                    suggestedFix: 'Give the client the bill before using their money for costs, or reverse the transfer if it should not have been made.',
                    amount: $amount,
                    meta: ['reference' => $ref !== '' ? $ref : null],
                );

                continue;
            }

            if (! isset($matched[$invoice->id])) {
                $matched[$invoice->id] = ['invoice' => $invoice, 'total' => '0.00'];
            }
            $matched[$invoice->id]['total'] = bcadd($matched[$invoice->id]['total'], $amount, 2);
        }

        foreach ($matched as $row) {
            $invoice = $row['invoice'];
            $bill = Money::of($invoice->total);
            if (bccomp($row['total'], $bill, 2) <= 0) {
                continue;
            }
            $excess = bcsub($row['total'], $bill, 2);
            $matter = $matters->get($invoice->matter_id);
            $number = $matter?->matter_number ?? 'a matter';
            $findings[] = new Finding(
                checkKey: 'unbilled_client_transfer',
                area: 'accounts',
                severity: 'serious',
                fingerprint: 'transfer_over_bill:'.$invoice->id,
                matterId: $invoice->matter_id,
                title: 'Client money transfer is more than the bill',
                reason: 'Transfers from the client account to the office account on '.$number.' for bill '.$invoice->invoice_number.' come to more than the bill.',
                suggestedFix: 'Reverse the amount above the bill, or give the client a further bill for the extra before transferring it.',
                amount: $excess,
                meta: ['invoice_number' => $invoice->invoice_number],
            );
        }

        return $findings;
    }

    private function matchingBill($invoices, FinancialTransaction $transfer): ?Invoice
    {
        $ref = trim((string) $transfer->reference);
        if ($ref === '') {
            return null;
        }

        return $invoices->first(fn (Invoice $invoice) => (string) $invoice->matter_id === (string) $transfer->matter_id
            && $invoice->invoice_number === $ref);
    }

    private function billWasGiven(Invoice $invoice): bool
    {
        if (in_array($invoice->status, ['draft', 'cancelled'], true)) {
            return false;
        }

        return $invoice->sent_at !== null || in_array($invoice->status, ['sent', 'partial', 'paid'], true);
    }
}
