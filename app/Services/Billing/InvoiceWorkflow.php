<?php

namespace App\Services\Billing;

use App\Models\Expense;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Support\InvoiceNumberGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Draft, approve, and credit-note an invoice.
 *
 * A draft holds the figures and reserves the time and disbursements, but
 * it has no number and nothing is marked billed. Approval gives the number,
 * marks the work billed and posts the bill to the office ledger. Sending
 * is a separate step and is not done here.
 */
class InvoiceWorkflow
{
    public function prepareDraft(Matter $matter, User $user, ?string $dueDate = null): ?Invoice
    {
        return DB::transaction(function () use ($matter, $user, $dueDate) {
            $entries = TimeEntry::where('firm_id', $matter->firm_id)
                ->where('matter_id', $matter->id)
                ->where('billable', true)
                ->where('billed', false)
                ->whereNull('invoice_id')
                ->lockForUpdate()
                ->get();

            $expenses = Expense::where('firm_id', $matter->firm_id)
                ->where('matter_id', $matter->id)
                ->where('billable', true)
                ->where('billed', false)
                ->whereNull('invoice_id')
                ->lockForUpdate()
                ->get();

            if ($entries->isEmpty() && $expenses->isEmpty()) {
                return null;
            }

            $firm = Firm::whereKey($matter->firm_id)->firstOrFail();
            $due = $dueDate ?: now()->addDays((int) ($firm->payment_terms_days ?? 30))->toDateString();

            return $this->writeDraft($matter, $firm, $user, $entries, $expenses, $due, null);
        });
    }

    /**
     * @param  Collection<int, TimeEntry>  $entries
     * @param  Collection<int, Expense>  $expenses
     */
    public function draftFromSelection(Matter $matter, User $user, Collection $entries, Collection $expenses, string $dueDate, ?string $notes = null): Invoice
    {
        return DB::transaction(function () use ($matter, $user, $entries, $expenses, $dueDate, $notes) {
            $freshEntries = TimeEntry::whereIn('id', $entries->pluck('id'))
                ->where('firm_id', $matter->firm_id)
                ->where('matter_id', $matter->id)
                ->where('billed', false)
                ->whereNull('invoice_id')
                ->lockForUpdate()
                ->get();

            $freshExpenses = $expenses->isEmpty()
                ? collect()
                : Expense::whereIn('id', $expenses->pluck('id'))
                    ->where('firm_id', $matter->firm_id)
                    ->where('matter_id', $matter->id)
                    ->where('billed', false)
                    ->whereNull('invoice_id')
                    ->lockForUpdate()
                    ->get();

            if ($freshEntries->count() !== $entries->count() || $freshExpenses->count() !== $expenses->count()) {
                throw ValidationException::withMessages([
                    'entry_ids' => 'Some selected time or disbursements are already on an invoice.',
                ]);
            }

            $firm = Firm::whereKey($matter->firm_id)->firstOrFail();

            return $this->writeDraft($matter, $firm, $user, $freshEntries, $freshExpenses, $dueDate, $notes);
        });
    }

    public function approve(Invoice $invoice, User $user): Invoice
    {
        if ($invoice->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Only a draft invoice can be approved.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $user) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only a draft invoice can be approved.',
                ]);
            }

            $number = $locked->invoice_number ?: InvoiceNumberGenerator::claim($locked->firm_id);

            $locked->forceFill([
                'invoice_number' => $number,
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $user->id,
            ])->save();

            TimeEntry::where('invoice_id', $locked->id)->update(['billed' => true]);
            Expense::where('invoice_id', $locked->id)->update(['billed' => true]);

            $total = number_format((float) $locked->total, 2, '.', '');
            if (bccomp($total, '0.00', 2) === 1) {
                $ledger = new LedgerService($locked->firm_id, $user->id);
                $bill = $ledger->recordBill([
                    'matter_id' => $locked->matter_id,
                    'transaction_date' => now()->toDateString(),
                    'narrative' => "Bill {$number}",
                    'reference' => $number,
                    'amount' => $total,
                ]);
                $locked->forceFill(['ledger_transaction_id' => $bill->id])->save();
            }

            activity()->causedBy($user)->performedOn($locked)->withProperties([
                'invoice_number' => $number,
                'total' => $total,
            ])->log('invoice_approved');

            return $locked->fresh();
        });
    }

    public function creditNote(Invoice $invoice, User $user): Invoice
    {
        if (! in_array($invoice->status, ['approved', 'sent'], true)) {
            throw ValidationException::withMessages([
                'status' => 'A credit note can be issued for an approved or sent invoice that has not been paid.',
            ]);
        }

        if ($invoice->amount_paid > 0.01) {
            throw ValidationException::withMessages([
                'status' => 'This invoice has payments recorded. Deal with those before issuing a credit note.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $user) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['approved', 'sent'], true) || $locked->amount_paid > 0.01) {
                throw ValidationException::withMessages([
                    'status' => 'This invoice can no longer be credited.',
                ]);
            }

            $number = InvoiceNumberGenerator::claimCreditNote($locked->firm_id);

            if ($locked->ledger_transaction_id) {
                $ledger = new LedgerService($locked->firm_id, $user->id);
                $ledger->recordReversal(
                    $locked->ledger_transaction_id,
                    "Credit note {$number} reversing bill {$locked->invoice_number}",
                );
            }

            $locked->forceFill([
                'status' => 'credited',
                'credit_note_number' => $number,
                'credited_at' => now(),
                'credited_by' => $user->id,
            ])->save();

            TimeEntry::where('invoice_id', $locked->id)->update(['billed' => false, 'invoice_id' => null]);
            Expense::where('invoice_id', $locked->id)->update(['billed' => false, 'invoice_id' => null]);

            activity()->causedBy($user)->performedOn($locked)->withProperties([
                'invoice_number' => $locked->invoice_number,
                'credit_note_number' => $number,
                'total' => $locked->total,
            ])->log('invoice_credit_note');

            return $locked->fresh();
        });
    }

    /**
     * @param  Collection<int, TimeEntry>  $entries
     * @param  Collection<int, Expense>  $expenses
     */
    private function writeDraft(Matter $matter, Firm $firm, User $user, Collection $entries, Collection $expenses, string $dueDate, ?string $notes): Invoice
    {
        $rate = $firm->effectiveVatRate();
        $lineItems = [];

        foreach ($entries as $entry) {
            $entry->loadMissing('user');
            $amount = round((float) $entry->amount, 2);
            $vat = round($amount * $rate / 100, 2);
            $label = $entry->description ?: 'Legal services';
            $who = $entry->user?->full_name;
            $duration = $entry->duration_formatted;
            $description = $who ? "{$label} — {$who} ({$duration})" : "{$label} ({$duration})";

            $lineItems[] = [
                'description' => $description,
                'quantity' => round(((int) $entry->duration_minutes) / 60, 2),
                'unit_rate' => round((float) $entry->rate, 2),
                'amount' => $amount,
                'vat_amount' => $vat,
                'vatable' => $rate > 0,
                'type' => 'time',
            ];
        }

        foreach ($expenses as $expense) {
            $amount = round((float) $expense->amount, 2);
            $vatable = (bool) $expense->vatable && $rate > 0;
            $vat = $vatable ? round($amount * $rate / 100, 2) : 0.0;
            $label = $expense->description ?: 'Disbursement';
            if ($expense->vendor) {
                $label .= ' ('.$expense->vendor.')';
            }
            if (! $vatable) {
                $label .= ' — no VAT';
            }

            $lineItems[] = [
                'description' => $label,
                'quantity' => 1,
                'unit_rate' => $amount,
                'amount' => $amount,
                'vat_amount' => $vat,
                'vatable' => $vatable,
                'type' => 'expense',
            ];
        }

        $subtotal = round(collect($lineItems)->sum('amount'), 2);
        $vatTotal = round(collect($lineItems)->sum('vat_amount'), 2);

        $invoice = Invoice::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'invoice_number' => null,
            'status' => 'draft',
            'subtotal' => $subtotal,
            'vat_amount' => $vatTotal,
            'vat_rate' => $rate,
            'total' => round($subtotal + $vatTotal, 2),
            'discount_amount' => 0,
            'due_date' => $dueDate,
            'notes' => $notes,
        ]);

        foreach ($lineItems as $item) {
            $invoice->lineItems()->create($item);
        }

        if ($entries->isNotEmpty()) {
            TimeEntry::whereIn('id', $entries->pluck('id'))->update([
                'invoice_id' => $invoice->id,
                'billed' => false,
            ]);
        }

        if ($expenses->isNotEmpty()) {
            Expense::whereIn('id', $expenses->pluck('id'))->update([
                'invoice_id' => $invoice->id,
                'billed' => false,
            ]);
        }

        activity()->causedBy($user)->performedOn($invoice)->withProperties([
            'matter_id' => $matter->id,
            'time_entries' => $entries->count(),
            'disbursements' => $expenses->count(),
            'total' => $invoice->total,
        ])->log('invoice_draft_prepared');

        return $invoice;
    }
}
