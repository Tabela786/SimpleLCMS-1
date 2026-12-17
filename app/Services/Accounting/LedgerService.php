<?php

namespace App\Services\Accounting;

use App\Exceptions\SraComplianceException;
use App\Models\BankReconciliation;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\TrustEntry;
use Illuminate\Support\Facades\DB;

/**
 * The sole writer of SRA ledger data (and, by extension, the legacy
 * trust_entries rows it keeps in sync). Every public method:
 *
 *  - runs inside one DB transaction (all legs or nothing),
 *  - locks the matter row before any funds check (no TOCTOU overdraft),
 *  - moves money as decimal strings compared with bccomp(..., 2),
 *  - scopes every query to the constructor firm (BelongsToFirm backs this).
 *
 * There are deliberately no update/delete paths: corrections are reversals.
 */
class LedgerService
{
    public function __construct(
        protected string $firmId,
        protected string $userId,
    ) {}

    // ── Balances ────────────────────────────────────────────────

    /** Matter client balance (credits − debits) as a decimal string. */
    public function clientBalance(string $matterId): string
    {
        return bcsub($this->legTotal($matterId, 'matter_client', 'credit'), $this->legTotal($matterId, 'matter_client', 'debit'), 2);
    }

    /** Matter office balance (debits − credits, i.e. applied to office) as a decimal string. */
    public function officeBalance(string $matterId): string
    {
        return bcsub($this->legTotal($matterId, 'matter_business', 'debit'), $this->legTotal($matterId, 'matter_business', 'credit'), 2);
    }

    /** System client cash-sheet balance (debits − credits) as a decimal string. */
    public function cashSheetBalance(?string $asAtDate = null): string
    {
        return $this->sheetBalance('cash_sheet_client', $asAtDate);
    }

    /** System office cash-sheet balance (debits − credits) as a decimal string. */
    public function officeCashBalance(?string $asAtDate = null): string
    {
        return $this->sheetBalance('cash_sheet_business', $asAtDate);
    }

    protected function sheetBalance(string $accountType, ?string $asAtDate = null): string
    {
        $q = LedgerPosting::where('firm_id', $this->firmId)->where('account_type', $accountType);
        if ($asAtDate !== null) {
            $q->where('value_date', '<=', $asAtDate);
        }

        return bcsub((string) (clone $q)->where('entry_type', 'debit')->sum('amount'), (string) (clone $q)->where('entry_type', 'credit')->sum('amount'), 2);
    }

    /**
     * Per-matter client balances as at a value date. A negative balance is
     * an overdrawn client ledger. Zero balances are left out.
     *
     * @return list<array{matter_id: string, matter_number: string, matter_name: string, balance: string}>
     */
    public function clientLedgerLines(?string $asAtDate = null): array
    {
        $matterIds = LedgerPosting::where('firm_id', $this->firmId)
            ->where('account_type', 'matter_client')
            ->when($asAtDate !== null, fn ($q) => $q->where('value_date', '<=', $asAtDate))
            ->distinct()
            ->pluck('matter_id');

        $matters = Matter::where('firm_id', $this->firmId)
            ->whereIn('id', $matterIds)
            ->get(['id', 'name', 'matter_number'])
            ->keyBy('id');

        $lines = [];
        foreach ($matterIds as $matterId) {
            $balance = $asAtDate === null
                ? $this->clientBalance($matterId)
                : $this->clientBalanceAsAt($matterId, $asAtDate);
            if (bccomp($balance, '0', 2) === 0) {
                continue;
            }
            $matter = $matters->get($matterId);
            $lines[] = [
                'matter_id' => (string) $matterId,
                'matter_number' => (string) ($matter->matter_number ?? ''),
                'matter_name' => (string) ($matter->name ?? ''),
                'balance' => $balance,
            ];
        }

        usort($lines, fn ($a, $b) => strcmp($a['matter_name'], $b['matter_name']));

        return $lines;
    }

    /** Sum of every matter client balance as a decimal string. */
    public function aggregateClientLedgerBalance(?string $asAtDate = null): string
    {
        $matterIds = FinancialTransaction::where('firm_id', $this->firmId)->distinct()->pluck('matter_id');

        $total = '0';
        foreach ($matterIds as $matterId) {
            $total = bcadd($total, $this->clientBalanceAsAt($matterId, $asAtDate), 2);
        }

        return $total;
    }

    // ── Workflows ───────────────────────────────────────────────

    /**
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference?:?string, amount:string}  $data
     */
    public function recordClientReceipt(array $data): FinancialTransaction
    {
        $amount = $this->normalizeAmount($data['amount']);

        return DB::transaction(function () use ($data, $amount) {
            $this->lockMatter($data['matter_id']);

            $transaction = $this->createTransaction($data, 'client_receipt', $amount);

            $sheetLeg = $this->post($transaction, 'cash_sheet_client', 'debit', $amount, $data['transaction_date']);
            $this->stampBalanceAfter($sheetLeg);
            $clientLeg = $this->post($transaction, 'matter_client', 'credit', $amount, $data['transaction_date']);
            $this->stampBalanceAfter($clientLeg);

            $this->syncTrustRow($data['matter_id'], 'receipt', $amount, $data['transaction_date'], $data['reference'] ?? null, $data['narrative']);

            return $transaction->load('postings');
        });
    }

    /**
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference?:?string, amount:string}  $data
     *
     * @throws SraComplianceException (SRA Rule 5.3)
     */
    public function recordClientPayment(array $data): FinancialTransaction
    {
        $amount = $this->normalizeAmount($data['amount']);

        return DB::transaction(function () use ($data, $amount) {
            $this->assertSufficientClientFunds($data['matter_id'], $amount);

            $transaction = $this->createTransaction($data, 'client_payment', $amount);
            $this->writeClientPaymentLegs($transaction, $data, $amount);

            return $transaction->load('postings');
        });
    }

    /**
     * Client → office transfer against a delivered bill. The bill itself lives
     * in Billing (invoices); this moves the cash and records the application.
     * Reference (invoice/bill number) is mandatory.
     *
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference:string, amount:string}  $data
     *
     * @throws SraComplianceException (SRA Rule 5.3)
     */
    public function recordTransfer(array $data): FinancialTransaction
    {
        $amount = $this->normalizeAmount($data['amount']);

        if (blank($data['reference'] ?? null)) {
            throw new SraComplianceException('A client-to-office transfer must reference the delivered bill or invoice number.');
        }

        return DB::transaction(function () use ($data, $amount) {
            $this->lockMatter($data['matter_id']);
            $this->assertBillGivenBeforeTransfer($data, $amount);
            $this->assertSufficientClientFunds($data['matter_id'], $amount);

            $transaction = $this->createTransaction($data, 'client_to_office_transfer', $amount);
            $this->writeTransferLegs($transaction, $data, $amount);

            return $transaction->load('postings');
        });
    }

    /**
     * Hold a payment out of the client account until a second person approves
     * it. No ledger posting and no trust row are written here.
     *
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference?:?string, amount:string, transaction_type:string, payee_kind?:?string}  $data
     *
     * @throws SraComplianceException
     */
    public function queueOutflow(array $data): FinancialTransaction
    {
        $type = $data['transaction_type'];
        if (! in_array($type, FinancialTransaction::CLIENT_OUTFLOW_TYPES, true)) {
            throw new SraComplianceException('Only a payment out of the client account waits for a second approval.');
        }

        $amount = $this->normalizeAmount($data['amount']);

        if ($type === 'client_to_office_transfer' && blank($data['reference'] ?? null)) {
            throw new SraComplianceException('A client-to-office transfer must reference the delivered bill or invoice number.');
        }

        if ($type === 'client_to_office_transfer') {
            $this->assertBillGivenBeforeTransfer($data, $amount);
        }

        return DB::transaction(function () use ($data, $amount, $type) {
            $this->assertAvailableForNewOutflow($data['matter_id'], $amount);

            return $this->createTransaction($data, $type, $amount, [
                'approval_status' => 'awaiting_approval',
                'payee_kind' => $type === 'client_payment' ? ($data['payee_kind'] ?? null) : null,
            ]);
        });
    }

    /**
     * Post a queued outflow onto the ledger. The value date is the day it is
     * approved, so a reconciliation as at an earlier day does not include it.
     *
     * @param  array{approved_by:string, self_approved?:bool, self_approval_reason?:?string}  $approval
     *
     * @throws SraComplianceException
     */
    public function postQueuedOutflow(FinancialTransaction $transaction, array $approval): FinancialTransaction
    {
        return DB::transaction(function () use ($transaction, $approval) {
            $this->lockMatter($transaction->matter_id);

            $locked = FinancialTransaction::where('firm_id', $this->firmId)
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'awaiting_approval') {
                throw new SraComplianceException('This payment is no longer waiting for approval.');
            }

            $amount = $this->normalizeAmount($locked->amount);
            $this->assertSufficientClientFunds($locked->matter_id, $amount);

            $legs = [
                'transaction_date' => now()->toDateString(),
                'narrative' => $locked->narrative,
                'reference' => $locked->reference,
            ];

            if ($locked->transaction_type === 'client_to_office_transfer') {
                $this->writeTransferLegs($locked, $legs, $amount);
            } else {
                $this->writeClientPaymentLegs($locked, $legs, $amount);
            }

            $locked->update([
                'approval_status' => 'posted',
                'approved_by' => $approval['approved_by'],
                'approved_at' => now(),
                'self_approved' => (bool) ($approval['self_approved'] ?? false),
                'self_approval_reason' => $approval['self_approval_reason'] ?? null,
            ]);

            return $locked->load('postings');
        });
    }

    /**
     * Turn a queued outflow down. Nothing is posted.
     *
     * @throws SraComplianceException
     */
    public function rejectQueuedOutflow(FinancialTransaction $transaction, string $userId, string $reason): FinancialTransaction
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new SraComplianceException('A rejection needs a written reason.');
        }

        return DB::transaction(function () use ($transaction, $userId, $reason) {
            $locked = FinancialTransaction::where('firm_id', $this->firmId)
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'awaiting_approval') {
                throw new SraComplianceException('This payment is no longer waiting for approval.');
            }

            if ($locked->postings()->exists()) {
                throw new SraComplianceException('This payment is already on the ledger and cannot be rejected.');
            }

            $locked->update([
                'approval_status' => 'rejected',
                'rejected_by' => $userId,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Correct a mistake by posting a mirror transaction. The original is never
     * touched. Reversing a receipt behaves like a withdrawal (funds lock);
     * an original can only ever have one reversal.
     *
     * @throws SraComplianceException
     */
    public function recordReversal(string $transactionId, string $narrative): FinancialTransaction
    {
        return DB::transaction(function () use ($transactionId, $narrative) {
            $original = FinancialTransaction::where('firm_id', $this->firmId)
                ->with('postings')
                ->findOrFail($transactionId);

            if ($original->transaction_type === 'reversal') {
                throw new SraComplianceException('A reversal cannot itself be reversed. Post a fresh correcting entry instead.');
            }

            if (FinancialTransaction::where('firm_id', $this->firmId)->where('reversal_of_id', $original->id)->exists()) {
                throw new SraComplianceException('This transaction has already been reversed.');
            }

            // Mirror flips client money back: if the net effect removes client
            // funds, it must pass the same deficit lock as a payment.
            $clientOut = $original->postings
                ->where('account_type', 'matter_client')
                ->sum(fn ($p) => $p->entry_type === 'credit' ? (float) $p->amount : -(float) $p->amount);

            if ($clientOut > 0) {
                $this->assertSufficientClientFunds($original->matter_id, number_format($clientOut, 2, '.', ''));
            }

            $this->lockMatter($original->matter_id);

            $reversal = FinancialTransaction::create([
                'firm_id' => $this->firmId,
                'matter_id' => $original->matter_id,
                'transaction_date' => now()->toDateString(),
                'reference' => $original->reference,
                'narrative' => $narrative,
                'transaction_type' => 'reversal',
                'reversal_of_id' => $original->id,
                'created_by' => $this->userId,
            ]);

            foreach ($original->postings as $posting) {
                $mirror = $this->post(
                    $reversal,
                    $posting->account_type,
                    $posting->entry_type === 'debit' ? 'credit' : 'debit',
                    (string) $posting->amount,
                    $reversal->transaction_date->toDateString(),
                );
                $this->stampBalanceAfter($mirror);
            }

            // Mirror the legacy trust rows the original created.
            foreach ($original->postings->where('account_type', 'matter_client') as $posting) {
                $this->syncTrustRow(
                    $original->matter_id,
                    $posting->entry_type === 'credit' ? 'disbursement' : 'receipt',
                    (string) $posting->amount,
                    $reversal->transaction_date->toDateString(),
                    $original->reference,
                    $narrative,
                );
            }

            return $reversal->load('postings');
        });
    }

    /**
     * Run a 5-week reconciliation as at a value date. All figures computed
     * server-side; the caller only supplies the paper balance and notes.
     */
    public function runReconciliation(string $asAtDate, string $paperBalance, ?string $notes = null): BankReconciliation
    {
        $system = $this->cashSheetBalance($asAtDate);
        $aggregate = $this->aggregateClientLedgerBalance($asAtDate);
        $paper = $this->normalizeAmount($paperBalance);

        $internalNotes = $notes ?? '';
        if (bccomp($system, $aggregate, 2) !== 0) {
            $internalNotes = trim($internalNotes.' [SYSTEM FLAG: cash sheet does not equal aggregate client ledgers — the double entry itself is corrupt.]');
        }

        return BankReconciliation::create([
            'firm_id' => $this->firmId,
            'as_at_date' => $asAtDate,
            'reconciliation_date' => now()->toDateString(),
            'paper_statement_balance' => $paper,
            'system_cash_sheet_balance' => $system,
            'aggregate_client_ledger_balance' => $aggregate,
            'discrepancy' => bcsub($paper, $system, 2),
            'status' => bccomp(bcsub($paper, $system, 2), '0', 2) === 0 ? 'balanced' : 'discrepancy_found',
            'notes' => $internalNotes ?: null,
            'performed_by' => $this->userId,
        ]);
    }

    /**
     * Post a bill of costs to the office side of the client ledger.
     *
     * A bill is a debt, not a movement of money: one debit on the office
     * ledger (matter_business). Client cash is not touched. A later
     * client-to-office transfer credits that same ledger, so the debt and
     * the money taken for it can be seen together. The original posting is
     * never edited; a credit note reverses it.
     *
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference:string, amount:string}  $data
     */
    /**
     * Money received against a delivered bill. This is office money: a
     * credit on the matter office ledger (so the bill is no longer shown
     * as owed) and a debit on the office cash sheet. The client ledger is
     * not touched. A transfer from the client account is a different
     * entry and still has to wait until the bill has been sent.
     *
     * Safe to call again for the same payment: the first posting is kept.
     */
    public function recordInvoiceOfficeReceipt(Payment $payment): ?FinancialTransaction
    {
        $payment->loadMissing('invoice');
        $invoice = $payment->invoice;
        if (! $invoice || (string) $invoice->firm_id !== (string) $this->firmId) {
            return null;
        }

        if ($payment->ledger_transaction_id) {
            return FinancialTransaction::where('firm_id', $this->firmId)->find($payment->ledger_transaction_id);
        }

        $amount = $this->normalizeAmount($payment->amount);
        $paidOn = $payment->paid_at?->toDateString() ?? now()->toDateString();
        $number = $invoice->invoice_number ?: 'draft';

        return DB::transaction(function () use ($payment, $invoice, $amount, $paidOn, $number) {
            $locked = Payment::where('firm_id', $this->firmId)->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }
            if ($locked->ledger_transaction_id) {
                return FinancialTransaction::where('firm_id', $this->firmId)->find($locked->ledger_transaction_id);
            }

            $this->lockMatter($invoice->matter_id);

            $transaction = $this->createTransaction([
                'matter_id' => $invoice->matter_id,
                'transaction_date' => $paidOn,
                'narrative' => "Payment received on invoice {$number}",
                'reference' => $number,
            ], 'invoice_payment', $amount);

            $officeLeg = $this->post($transaction, 'matter_business', 'credit', $amount, $paidOn);
            $this->stampBalanceAfter($officeLeg);
            $cashLeg = $this->post($transaction, 'cash_sheet_business', 'debit', $amount, $paidOn);
            $this->stampBalanceAfter($cashLeg);

            $locked->forceFill(['ledger_transaction_id' => $transaction->id])->save();

            return $transaction->load('postings');
        });
    }

    public function recordBill(array $data): FinancialTransaction
    {
        $amount = $this->normalizeAmount($data['amount']);

        if (blank($data['reference'] ?? null)) {
            throw new SraComplianceException('A bill must carry its invoice number.');
        }

        return DB::transaction(function () use ($data, $amount) {
            $this->lockMatter($data['matter_id']);

            $transaction = $this->createTransaction($data, 'bill', $amount);
            $officeLeg = $this->post($transaction, 'matter_business', 'debit', $amount, $data['transaction_date']);
            $this->stampBalanceAfter($officeLeg);

            return $transaction->load('postings');
        });
    }

    /**
     * SRA Accounts Rules, Rule 4.3: client money may be transferred for costs
     * only after the bill has been given to the client, and only for the
     * specific sum on that bill. Applies when the reference is one of this
     * firm's invoice numbers. A reference that is not an invoice is left to
     * the existing transfer rules.
     *
     * @param  array{matter_id:string, reference?:string, amount?:string}  $data
     */
    protected function assertBillGivenBeforeTransfer(array $data, string $amount): void
    {
        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            return;
        }

        $invoice = Invoice::acrossAllFirms()
            ->where('firm_id', $this->firmId)
            ->where('invoice_number', $reference)
            ->first();

        if (! $invoice) {
            return;
        }

        if ($invoice->matter_id !== $data['matter_id']) {
            throw new SraComplianceException('That bill belongs to a different matter.');
        }

        if (! in_array($invoice->status, ['sent', 'partial', 'paid'], true)) {
            throw new SraComplianceException(
                'Client money cannot be transferred for costs until the bill has been given to the client. Approve the invoice and send it first (SRA Accounts Rules, Rule 4.3).'
            );
        }

        $billTotal = number_format((float) $invoice->total, 2, '.', '');
        if (bccomp($amount, $billTotal, 2) === 1) {
            throw new SraComplianceException(
                'The transfer is larger than the bill (£'.$billTotal.'). Client money may only be taken for the specific sum on the invoice.'
            );
        }
    }

    // ── Internals ───────────────────────────────────────────────

    /**
     * MUST be called inside a DB transaction, before any funds check or
     * insert for the matter. Serializes concurrent postings per matter.
     */
    protected function lockMatter(string $matterId): Matter
    {
        return Matter::where('firm_id', $this->firmId)
            ->where('id', $matterId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Posted balance, less payments already waiting for approval on this matter.
     * MUST be called inside a DB transaction.
     *
     * @throws SraComplianceException (SRA Rule 5.3)
     */
    public function assertAvailableForNewOutflow(string $matterId, string $withdrawalAmount): void
    {
        $this->lockMatter($matterId);

        $raw = FinancialTransaction::where('firm_id', $this->firmId)
            ->where('matter_id', $matterId)
            ->where('approval_status', 'awaiting_approval')
            ->whereIn('transaction_type', FinancialTransaction::CLIENT_OUTFLOW_TYPES)
            ->sum('amount');
        $pending = is_numeric($raw) ? bcadd((string) $raw, '0', 2) : '0.00';
        $available = bcsub($this->clientBalance($matterId), $pending, 2);

        if (bccomp(bcsub($available, $withdrawalAmount, 2), '0', 2) < 0) {
            throw new SraComplianceException(
                'Transaction Blocked: Insufficient client funds. Current available balance: £'
                .number_format((float) $available, 2)
                .' (including payments already waiting for approval). Requested withdrawal: £'
                .number_format((float) $withdrawalAmount, 2)
                .'. Overdrawing a client account violates SRA Accounts Rule 5.3.'
            );
        }
    }

    /**
     * MUST be called inside a DB transaction, after lockMatter().
     *
     * @throws SraComplianceException (SRA Rule 5.3)
     */
    public function assertSufficientClientFunds(string $matterId, string $withdrawalAmount): void
    {
        $this->lockMatter($matterId);

        $balance = $this->clientBalance($matterId);

        if (bccomp(bcsub($balance, $withdrawalAmount, 2), '0', 2) < 0) {
            throw new SraComplianceException(
                'Transaction Blocked: Insufficient client funds. Current available balance: £'
                .number_format((float) $balance, 2)
                .'. Requested withdrawal: £'.number_format((float) $withdrawalAmount, 2)
                .'. Overdrawing a client account violates SRA Accounts Rule 5.3.'
            );
        }
    }

    protected function legTotal(string $matterId, string $accountType, string $entryType, ?string $asAtDate = null): string
    {
        $q = LedgerPosting::where('firm_id', $this->firmId)
            ->where('matter_id', $matterId)
            ->where('account_type', $accountType)
            ->where('entry_type', $entryType);
        if ($asAtDate !== null) {
            $q->where('value_date', '<=', $asAtDate);
        }

        return (string) $q->sum('amount');
    }

    protected function clientBalanceAsAt(string $matterId, ?string $asAtDate): string
    {
        if ($asAtDate === null) {
            return $this->clientBalance($matterId);
        }

        return bcsub(
            $this->legTotal($matterId, 'matter_client', 'credit', $asAtDate),
            $this->legTotal($matterId, 'matter_client', 'debit', $asAtDate),
            2
        );
    }

    protected function normalizeAmount(mixed $amount): string
    {
        if (! is_numeric($amount) || bccomp((string) $amount, '0', 2) <= 0) {
            throw new SraComplianceException('Amount must be a positive number.');
        }

        return number_format((float) $amount, 2, '.', '');
    }

    /** @param array{matter_id:string, transaction_date:string, narrative:string, reference?:?string, payee_kind?:?string} $data */
    protected function createTransaction(array $data, string $type, string $amount, array $extra = []): FinancialTransaction
    {
        return FinancialTransaction::create(array_merge([
            'firm_id' => $this->firmId,
            'matter_id' => $data['matter_id'],
            'transaction_date' => $data['transaction_date'],
            'reference' => $data['reference'] ?? null,
            'narrative' => $data['narrative'],
            'transaction_type' => $type,
            'amount' => $amount,
            'payee_kind' => $data['payee_kind'] ?? null,
            'approval_status' => 'posted',
            'created_by' => $this->userId,
        ], $extra));
    }

    /** @param array{transaction_date:string, narrative:string, reference?:?string} $data */
    protected function writeClientPaymentLegs(FinancialTransaction $transaction, array $data, string $amount): void
    {
        $clientLeg = $this->post($transaction, 'matter_client', 'debit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($clientLeg);
        $sheetLeg = $this->post($transaction, 'cash_sheet_client', 'credit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($sheetLeg);

        $this->syncTrustRow(
            $transaction->matter_id,
            'disbursement',
            $amount,
            $data['transaction_date'],
            $data['reference'] ?? null,
            $data['narrative'],
        );
    }

    /** @param array{transaction_date:string, narrative:string, reference?:?string} $data */
    protected function writeTransferLegs(FinancialTransaction $transaction, array $data, string $amount): void
    {
        // Client side out…
        $clientLeg = $this->post($transaction, 'matter_client', 'debit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($clientLeg);
        $clientSheet = $this->post($transaction, 'cash_sheet_client', 'credit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($clientSheet);
        // …office side in.
        $officeSheet = $this->post($transaction, 'cash_sheet_business', 'debit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($officeSheet);
        $officeLeg = $this->post($transaction, 'matter_business', 'credit', $amount, $data['transaction_date']);
        $this->stampBalanceAfter($officeLeg);

        // Office money is not client money: only the client leg syncs.
        $this->syncTrustRow(
            $transaction->matter_id,
            'disbursement',
            $amount,
            $data['transaction_date'],
            $data['reference'] ?? null,
            $data['narrative'],
        );
    }

    protected function post(FinancialTransaction $transaction, string $accountType, string $entryType, string $amount, string $valueDate): LedgerPosting
    {
        return LedgerPosting::create([
            'firm_id' => $this->firmId,
            'transaction_id' => $transaction->id,
            'matter_id' => $transaction->matter_id,
            'account_type' => $accountType,
            'entry_type' => $entryType,
            'amount' => $amount,
            'value_date' => $valueDate,
        ]);
    }

    /**
     * Snapshot the running balance onto any leg, so every chronological view
     * (matter ledger and both cash sheets) renders pagination-safe balances.
     * Matter legs run per-matter; cash-sheet legs run firm-wide.
     */
    protected function stampBalanceAfter(LedgerPosting $leg): void
    {
        $leg->balance_after = match ($leg->account_type) {
            'matter_client' => $this->clientBalance($leg->matter_id),
            'matter_business' => $this->officeBalance($leg->matter_id),
            'cash_sheet_client' => $this->cashSheetBalance(),
            'cash_sheet_business' => $this->officeCashBalance(),
        };
        $leg->save();
    }

    /**
     * Bring a client-ledger balance forward as one new dated entry.
     *
     * This only inserts. It does not load or save any transaction or posting
     * that already exists, so an opening balance can never rewrite history.
     *
     * @param  array{matter_id:string, transaction_date:string, narrative:string, reference?:?string, amount:string}  $data
     * @return array{transaction: FinancialTransaction, trust: TrustEntry}
     */
    public function recordOpeningBalance(array $data): array
    {
        $amount = $this->normalizeAmount($data['amount']);
        $narrative = $data['narrative'];
        if (! str_starts_with($narrative, 'Opening balance')) {
            $narrative = 'Opening balance: '.$narrative;
        }

        return DB::transaction(function () use ($data, $amount, $narrative) {
            $this->lockMatter($data['matter_id']);

            $transaction = $this->createTransaction([
                'matter_id' => $data['matter_id'],
                'transaction_date' => $data['transaction_date'],
                'narrative' => $narrative,
                'reference' => $data['reference'] ?? null,
            ], 'client_receipt', $amount);

            $sheetLeg = $this->post($transaction, 'cash_sheet_client', 'debit', $amount, $data['transaction_date']);
            $this->stampBalanceAfter($sheetLeg);
            $clientLeg = $this->post($transaction, 'matter_client', 'credit', $amount, $data['transaction_date']);
            $this->stampBalanceAfter($clientLeg);

            $trust = $this->syncTrustRow(
                $data['matter_id'],
                'receipt',
                $amount,
                $data['transaction_date'],
                $data['reference'] ?? null,
                $narrative,
            );

            return ['transaction' => $transaction->load('postings'), 'trust' => $trust];
        });
    }

    protected function syncTrustRow(string $matterId, string $type, string $amount, string $date, ?string $reference, string $narrative): TrustEntry
    {
        $receipts = (string) TrustEntry::where('firm_id', $this->firmId)->where('matter_id', $matterId)->where('type', 'receipt')->sum('amount');
        $disbursements = (string) TrustEntry::where('firm_id', $this->firmId)->where('matter_id', $matterId)->where('type', 'disbursement')->sum('amount');
        $prior = bcsub($receipts, $disbursements, 2);
        $after = $type === 'receipt' ? bcadd($prior, $amount, 2) : bcsub($prior, $amount, 2);

        return TrustEntry::create([
            'firm_id' => $this->firmId,
            'matter_id' => $matterId,
            'type' => $type,
            'amount' => $amount,
            'description' => $narrative,
            'date' => $date,
            'reference' => $reference,
            'balance_after' => $after,
        ]);
    }
}
