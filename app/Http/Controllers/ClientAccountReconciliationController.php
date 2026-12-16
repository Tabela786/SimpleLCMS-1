<?php

namespace App\Http\Controllers;

use App\Http\Requests\Ledger\PrepareReconciliationRequest;
use App\Http\Requests\Ledger\SignOffReconciliationRequest;
use App\Http\Requests\Ledger\UpdateReconciliationStatementRequest;
use App\Http\Requests\Ledger\UploadBankStatementRequest;
use App\Models\BankReconciliation;
use App\Services\Accounting\ClientAccountReconciliationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Client-account reconciliation on top of the existing reconciliation list.
 * The quick "Run reconciliation" check stays on LedgerController.
 */
class ClientAccountReconciliationController extends Controller
{
    private function service(Request $request): ClientAccountReconciliationService
    {
        return new ClientAccountReconciliationService($request->user()->firm_id, $request->user()->id);
    }

    private function viewable(Request $request): void
    {
        abort_unless($request->user()->is_active && $request->user()->canViewFinances(), 403);
    }

    private function preparer(Request $request): void
    {
        $this->viewable($request);
        abort_unless($request->user()->canManageFinances(), 403);
    }

    private function signer(Request $request): void
    {
        $this->viewable($request);
        abort_unless($request->user()->hasPermissionTo('sign_reconciliation'), 403);
    }

    private function find(Request $request, string $reconciliation): BankReconciliation
    {
        return BankReconciliation::query()
            ->where('firm_id', $request->user()->firm_id)
            ->findOrFail($reconciliation);
    }

    public function sampleCsv(Request $request): HttpResponse
    {
        $this->viewable($request);

        return response()->download(
            resource_path('samples/metro-bank-client-account-dummy.csv'),
            'metro-bank-client-account-dummy.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function prepare(PrepareReconciliationRequest $request): RedirectResponse
    {
        $this->preparer($request);
        $data = $request->validated();
        $record = $this->service($request)->prepare(
            $data['as_at_date'],
            (string) $data['paper_statement_balance'],
            $data['notes'] ?? null,
        );

        return redirect()
            ->route('ledger.reconciliations.show', $record->id)
            ->with('success', 'Reconciliation started. Tick the cash book items that are on the bank statement.');
    }

    public function show(Request $request, string $reconciliation): Response
    {
        $this->viewable($request);
        $record = $this->find($request, $reconciliation);
        $firm = $request->user()->firm;

        return Inertia::render('Ledger/ReconciliationShow', [
            'reconciliation' => $this->service($request)->present($record),
            'canPrepare' => $request->user()->canManageFinances(),
            'canSignOff' => $request->user()->hasPermissionTo('sign_reconciliation'),
            'maskedAccount' => ClientAccountReconciliationService::maskAccount($firm?->bank_account_number),
            'bankAccountName' => $firm?->bank_account_name,
            'savedMapping' => $firm?->settings['client_account_csv_mapping'] ?? null,
        ]);
    }

    public function update(UpdateReconciliationStatementRequest $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validated();
        $this->service($request)->updateStatement(
            $reconciliation,
            $data['as_at_date'],
            (string) $data['paper_statement_balance'],
            $data['notes'] ?? null,
        );

        return back()->with('success', 'Statement balance updated.');
    }

    public function refresh(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->refresh($reconciliation);

        return back()->with('success', 'Cash book and client ledgers refreshed.');
    }

    public function tick(Request $request, string $reconciliation, string $item): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $request->validate(['cleared' => ['required', 'boolean']]);
        $this->service($request)->tick($reconciliation, $item, $request->boolean('cleared'));

        return back();
    }

    public function tickAll(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $request->validate(['cleared' => ['required', 'boolean']]);
        $this->service($request)->tickAll($reconciliation, $request->boolean('cleared'));

        return back()->with('success', $request->boolean('cleared')
            ? 'All cash book items ticked.'
            : 'All ticks cleared.');
    }

    public function explainItem(Request $request, string $reconciliation, string $item): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate(['explanation' => ['nullable', 'string', 'max:2000']]);
        $this->service($request)->explainItem($reconciliation, $item, $data['explanation'] ?? null);

        return back();
    }

    public function upload(UploadBankStatementRequest $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->upload(
            $reconciliation,
            $request->file('statement'),
            $request->boolean('remember_mapping'),
        );

        return back()->with('success', 'Statement file received. Check the lines below.');
    }

    public function applyMapping(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.date' => ['required', 'string', 'max:255'],
            'mapping.description' => ['required', 'string', 'max:255'],
            'mapping.money_in' => ['nullable', 'string', 'max:255'],
            'mapping.money_out' => ['nullable', 'string', 'max:255'],
            'mapping.balance' => ['nullable', 'string', 'max:255'],
            'mapping.reference' => ['nullable', 'string', 'max:255'],
            'remember_mapping' => ['sometimes', 'boolean'],
        ]);
        $this->service($request)->applyMapping($reconciliation, $data['mapping'], $request->boolean('remember_mapping'));

        return back()->with('success', 'Columns saved and the statement read.');
    }

    public function removeStatement(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->removeStatement($reconciliation);

        return back()->with('success', 'Statement file removed. You can still tick the cash book by hand.');
    }

    public function downloadStatement(Request $request, string $reconciliation): HttpResponse
    {
        $this->viewable($request);
        $record = $this->find($request, $reconciliation);
        if (! $record->statement_disk_path || ! Storage::disk('local')->exists($record->statement_disk_path)) {
            abort(404);
        }

        return Storage::disk('local')->download(
            $record->statement_disk_path,
            $record->statement_original_name ?: 'statement.csv'
        );
    }

    public function suggest(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $result = $this->service($request)->suggestMatches($reconciliation);

        return back()->with('success', $result['matched'].' matched, '.$result['suggested'].' suggested.');
    }

    public function match(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate([
            'statement_line_id' => ['required', 'uuid'],
            'cash_item_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
        ]);
        $this->service($request)->match($reconciliation, $data['statement_line_id'], $data['cash_item_id'], (string) $data['amount']);

        return back()->with('success', 'Matched.');
    }

    public function confirmSuggestion(Request $request, string $reconciliation, string $line): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->confirmSuggestion($reconciliation, $line);

        return back()->with('success', 'Suggestion confirmed.');
    }

    public function dismissSuggestion(Request $request, string $reconciliation, string $line): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->dismissSuggestion($reconciliation, $line);

        return back();
    }

    public function unmatch(Request $request, string $reconciliation, string $match): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $this->service($request)->unmatch($reconciliation, $match);

        return back()->with('success', 'Match removed.');
    }

    public function explainLine(Request $request, string $reconciliation, string $line): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate(['explanation' => ['nullable', 'string', 'max:2000']]);
        $this->service($request)->explainLine($reconciliation, $line, $data['explanation'] ?? null);

        return back();
    }

    public function explainLedger(Request $request, string $reconciliation, string $flag): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate(['explanation' => ['nullable', 'string', 'max:2000']]);
        $this->service($request)->explainLedger($reconciliation, $flag, $data['explanation'] ?? null);

        return back();
    }

    public function explainDifferences(Request $request, string $reconciliation): RedirectResponse
    {
        $this->preparer($request);
        $this->find($request, $reconciliation);
        $data = $request->validate([
            'bank_difference_explanation' => ['nullable', 'string', 'max:2000'],
            'ledger_difference_explanation' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->service($request)->explainDifferences(
            $reconciliation,
            $data['bank_difference_explanation'] ?? null,
            $data['ledger_difference_explanation'] ?? null,
        );

        return back()->with('success', 'Explanations saved.');
    }

    public function signOff(SignOffReconciliationRequest $request, string $reconciliation): RedirectResponse
    {
        $this->signer($request);
        $this->find($request, $reconciliation);
        $data = $request->validated();
        $this->service($request)->signOff($reconciliation, $data['name'], $data['comment']);

        return back()->with('success', 'Signed off and locked. To correct it, start a new reconciliation.');
    }

    public function pdf(Request $request, string $reconciliation): HttpResponse
    {
        $this->viewable($request);
        $record = $this->find($request, $reconciliation);
        $firm = $request->user()->firm;
        $data = $this->service($request)->present($record);
        $data['firm_name'] = $firm?->name;
        $data['masked_account'] = ClientAccountReconciliationService::maskAccount($firm?->bank_account_number);
        $data['bank_account_name'] = $firm?->bank_account_name;

        $pdf = Pdf::loadView('reconciliations.pdf', ['report' => $data])->setPaper('a4');

        return $pdf->download('client-account-reconciliation-'.$data['as_at_date'].'.pdf');
    }
}
