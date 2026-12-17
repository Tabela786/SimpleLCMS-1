<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsIndexTables;
use App\Http\Requests\Ledger\ReverseLedgerEntryRequest;
use App\Http\Requests\Ledger\RunReconciliationRequest;
use App\Http\Requests\Ledger\StoreLedgerEntryRequest;
use App\Models\BankReconciliation;
use App\Models\FinancialTransaction;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Services\Accounting\LedgerService;
use App\Support\ClientPaymentAudit;
use App\Support\ReconciliationAttention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SRA Accounts Rules 2019 ledger. Write paths go exclusively through
 * LedgerService (double entry, deficit lock, legacy trust sync). There are
 * intentionally no update/delete actions: corrections are reversals.
 */
class LedgerController extends Controller
{
    use SortsIndexTables;

    private function service(Request $request): LedgerService
    {
        return new LedgerService($request->user()->firm_id, $request->user()->id);
    }

    /** Combined matter ledger: client + business columns with running balances. */
    public function matterLedger(Request $request, string $matter): Response
    {
        $record = Matter::where('firm_id', $request->user()->firm_id)->findOrFail($matter);
        // Assigned case workers see this matter's ledger. Firm-wide finance
        // (Partner, COFA, Accounts) see every matter. Anyone else: 403.
        abort_unless($request->user()->canSeeMatterMoney($record), 403);
        $svc = $this->service($request);

        $postings = LedgerPosting::where('firm_id', $request->user()->firm_id)
            ->where('matter_id', $record->id)
            ->whereIn('account_type', ['matter_client', 'matter_business'])
            ->with(['transaction' => function ($query) {
                $query->select([
                    'id', 'transaction_date', 'reference', 'narrative', 'transaction_type',
                    'payee_kind', 'amount', 'approval_status', 'created_by', 'created_at',
                    'approved_by', 'approved_at', 'self_approved', 'self_approval_reason',
                    'rejected_by', 'rejected_at', 'rejection_reason',
                ])->with([
                    'creator:id,full_name',
                    'approver:id,full_name',
                    'rejector:id,full_name',
                ]);
            }])
            ->orderBy('value_date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return Inertia::render('Ledger/Matter', [
            'matter' => $record->only(['id', 'name', 'matter_number', 'status']),
            'postings' => $postings,
            'balances' => [
                'client' => $svc->clientBalance($record->id),
                'office' => $svc->officeBalance($record->id),
            ],
            'awaiting' => FinancialTransaction::where('firm_id', $request->user()->firm_id)
                ->where('matter_id', $record->id)
                ->where('approval_status', 'awaiting_approval')
                ->with('creator:id,full_name')
                ->orderBy('created_at')
                ->get()
                ->map(fn (FinancialTransaction $txn) => [
                    'id' => $txn->id,
                    'label' => $txn->outflowLabel(),
                    'amount' => $txn->amount,
                    'narrative' => $txn->narrative,
                    'transaction_date' => $txn->transaction_date?->toDateString(),
                    'creator' => $txn->creator?->full_name,
                    'created_at' => $txn->created_at?->toIso8601String(),
                ])
                ->values(),
        ]);
    }

    /** System cash sheets (client + business), filterable by date range. */
    public function cashSheet(Request $request): Response
    {
        abort_unless($request->user()->is_active && $request->user()->canViewFinances(), 403);

        $validated = $request->validate([
            'account' => ['nullable', 'in:client,business'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'matter_id' => ['nullable', 'uuid'],
        ]);

        $account = $validated['account'] ?? 'client';
        $query = LedgerPosting::where('firm_id', $request->user()->firm_id)
            ->where('account_type', $account === 'business' ? 'cash_sheet_business' : 'cash_sheet_client')
            ->when(! $request->user()->isFirmAdmin(), fn ($q) => $q->whereHas('matter', fn ($qq) => $qq->visibleTo($request->user())))
            ->with([
                'transaction' => function ($query) {
                    $query->select([
                        'id', 'transaction_date', 'reference', 'narrative', 'transaction_type',
                        'payee_kind', 'approved_by', 'approved_at', 'self_approved', 'self_approval_reason',
                        'created_by', 'created_at',
                    ])->with(['creator:id,full_name', 'approver:id,full_name']);
                },
                'matter:id,name,matter_number',
            ])
            ->orderBy('value_date', 'desc')
            ->orderBy('created_at', 'desc');

        if (! empty($validated['date_from'])) {
            $query->where('value_date', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->where('value_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['matter_id'])) {
            $query->where('matter_id', $validated['matter_id']);
        }

        $postings = $query->paginate(30)->withQueryString();
        $svc = $this->service($request);

        return Inertia::render('Ledger/CashSheet', [
            'postings' => $postings,
            'balance' => $account === 'business' ? $svc->officeCashBalance() : $svc->cashSheetBalance(),
            'matters' => Matter::where('firm_id', $request->user()->firm_id)
                ->visibleTo($request->user())
                ->orderBy('name')
                ->get(['id', 'name', 'matter_number'])
                ->each(fn ($m) => $m->setAppends([])),
            'filters' => $request->only('account', 'date_from', 'date_to', 'matter_id'),
            'canPost' => $request->user()->isFirmAdmin() || $request->user()->hasPermissionTo('post_ledger'),
        ]);
    }

    public function store(StoreLedgerEntryRequest $request): RedirectResponse
    {
        // Receipts/payments: posting permission. Transfers move client money
        // to office: transfer permission AND the manage-finances flag.
        $needMoneyFlag = $request->input('transaction_type') === 'client_to_office_transfer';
        abort_unless($request->user()->is_active, 403);
        if ($needMoneyFlag) {
            abort_unless(
                $request->user()->isFirmAdmin()
                    || ($request->user()->hasPermissionTo('transfer_client_funds') && $request->user()->canManageFinances()),
                403
            );
        } else {
            abort_unless(
                $request->user()->isFirmAdmin()
                    || $request->user()->hasPermissionTo('post_ledger'),
                403
            );
        }

        $data = $request->validated();

        $target = Matter::where('firm_id', $request->user()->firm_id)
            ->where('id', $data['matter_id'])
            ->first();
        abort_unless($target, 404);
        abort_unless($request->user()->canSeeMatterMoney($target), 403);
        $target->ensureMutableBy($request->user());

        $svc = $this->service($request);

        if (in_array($data['transaction_type'], FinancialTransaction::CLIENT_OUTFLOW_TYPES, true)) {
            $transaction = $svc->queueOutflow($data);
            ClientPaymentAudit::log(
                'Submitted a client account payment for approval',
                $transaction,
                $request->user(),
            );

            return back()->with('success', 'Saved. This will not leave the client account until a second authorised person approves it.');
        }

        $transaction = $svc->recordClientReceipt($data);

        activity()->causedBy($request->user())->performedOn($transaction)->log('ledger_entry_posted');

        return back()->with('success', 'Ledger entry posted.');
    }

    public function reverse(ReverseLedgerEntryRequest $request, string $transaction): RedirectResponse
    {
        abort_unless($request->user()->canManageFinances(), 403);

        $original = FinancialTransaction::where('firm_id', $request->user()->firm_id)->findOrFail($transaction);
        abort_unless(
            $request->user()->isFirmAdmin()
                || Matter::where('id', $original->matter_id)->visibleTo($request->user())->exists(),
            403
        );
        if (! $request->user()->isFirmAdmin()) {
            Matter::where('id', $original->matter_id)->firstOrFail()->ensureMutableBy($request->user());
        }

        $reversal = $this->service($request)->recordReversal($transaction, $request->validated()['narrative']);

        activity()->causedBy($request->user())->performedOn($reversal)->log('ledger_entry_reversed');

        return back()->with('success', 'Reversal posted. The original entry is unchanged.');
    }

    public function reconciliations(Request $request): Response
    {
        abort_unless($request->user()->is_active && $request->user()->canViewFinances(), 403);

        $records = BankReconciliation::where('firm_id', $request->user()->firm_id)
            ->with('performer:id,full_name');

        $sortBy = $request->input('sort_by');
        $sortDir = $this->normalizeSortDir($request->input('sort_dir'));
        $sortApplied = $this->applyTableSort($records, [
            'as_at' => ['expr' => 'bank_reconciliations.as_at_date'],
            'run_on' => ['expr' => 'bank_reconciliations.reconciliation_date'],
            'by' => ['expr' => '(SELECT full_name FROM users WHERE users.id = bank_reconciliations.performed_by)'],
            'paper' => ['expr' => 'bank_reconciliations.paper_statement_balance'],
            'cash_sheet' => ['expr' => 'bank_reconciliations.system_cash_sheet_balance'],
            'ledgers' => ['expr' => 'bank_reconciliations.aggregate_client_ledger_balance'],
            'discrepancy' => ['expr' => 'bank_reconciliations.discrepancy'],
            'status' => ['expr' => 'bank_reconciliations.status'],
        ], $sortBy, $sortDir);
        if (! $sortApplied) {
            $sortBy = null;
            $records->orderBy('as_at_date', 'desc');
        }
        $records->orderBy('bank_reconciliations.created_at', 'desc');

        $open = BankReconciliation::where('firm_id', $request->user()->firm_id)
            ->where('workflow_status', 'draft')
            ->first();

        return Inertia::render('Ledger/Reconciliations', [
            'reconciliations' => $records->paginate(15),
            'filters' => ['sort_by' => $sortBy, 'sort_dir' => $sortBy ? $sortDir : null],
            'attention' => ReconciliationAttention::message($request->user()->firm_id),
            'openDraft' => $open ? [
                'id' => $open->id,
                'as_at_display' => $open->as_at_date->format('d.m.Y'),
            ] : null,
        ]);
    }

    public function reconcile(RunReconciliationRequest $request): RedirectResponse
    {
        abort_unless($request->user()->canManageFinances(), 403);

        $data = $request->validated();
        $record = $this->service($request)->runReconciliation(
            $data['as_at_date'],
            (string) $data['paper_statement_balance'],
            $data['notes'] ?? null,
        );

        activity()->causedBy($request->user())->performedOn($record)->log('reconciliation_run');

        return back()->with(
            'success',
            $record->status === 'balanced'
                ? 'Reconciliation balanced.'
                : "Discrepancy of £{$record->discrepancy} recorded — SRA reconciliation breach."
        );
    }
}
