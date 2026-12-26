<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsIndexTables;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\Payment;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Services\Billing\InvoiceWorkflow;
use App\Services\InvoiceEmailService;
use App\Support\InvoiceNumberGenerator;
use App\Support\InvoicePdf;
use App\Support\Letters\LetterCatalogue;
use App\Support\Letters\LetterDocx;
use App\Support\Timeframe;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    use SortsIndexTables;

    public function index(Request $request)
    {
        abort_unless($request->user()->canViewFinances(), 403);

        $user = auth()->user();
        $firmId = $user->firm_id;

        $request->validate([
            'timeframe' => 'nullable|in:today,week,month,quarter,ytd,custom,all',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'date_field' => 'nullable|in:created_at,due_date,sent_at,paid_at',
            'matter_id' => ['nullable', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'user_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'status' => 'nullable|in:draft,approved,sent,partial,paid,written_off,cancelled,credited,outstanding,overdue',
            'search' => 'nullable|string|max:255',
        ]);

        [$dateFrom, $dateTo] = Timeframe::resolve($request->input('timeframe'), $request->input('date_from'), $request->input('date_to'));
        $dateField = $request->input('date_field', 'created_at');

        $query = Invoice::with(['matter', 'matter.responsibleUser'])
            ->withSum('payments as amount_paid', 'amount')
            ->where('firm_id', $firmId)
            ->visibleTo($request->user());

        $sortBy = $request->input('sort_by');
        $sortDir = $this->normalizeSortDir($request->input('sort_dir'));
        $sortApplied = $this->applyTableSort($query, [
            'number' => ['expr' => 'invoices.invoice_number'],
            'matter' => ['expr' => '(SELECT name FROM matters WHERE matters.id = invoices.matter_id)'],
            'date' => ['expr' => 'invoices.created_at'],
            'due' => ['expr' => 'invoices.due_date'],
            'amount' => ['expr' => 'invoices.total'],
            'status' => ['expr' => 'invoices.status'],
        ], $sortBy, $sortDir);
        if (! $sortApplied) {
            $sortBy = null;
            // Urgency first: collectable (sent/partial) by due date with
            // overdue on top, then drafts, then finished (paid/written
            // off/cancelled) by recency. Dateless invoices sink via COALESCE
            // so MySQL and PgSQL agree (MySQL sorts NULLs first on ASC).
            $query
                ->orderByRaw("CASE WHEN status IN ('approved', 'sent', 'partial') THEN 0 WHEN status = 'draft' THEN 1 ELSE 2 END")
                ->orderByRaw("COALESCE(due_date, '9999-12-31') ASC")
                ->orderBy('created_at', 'desc');
        } else {
            $query->orderBy('invoices.created_at', 'desc');
        }

        // Filters
        if ($request->filled('status')) {
            $this->applyStatusFilter($query, $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('matter', fn ($mq) => $mq->where('name', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('matter_id')) {
            $query->where('matter_id', $request->matter_id);
        }

        if ($request->filled('user_id')) {
            $query->whereHas('matter', fn ($mq) => $mq->where('responsible_user_id', $request->user_id));
        }

        if ($dateFrom && $dateTo) {
            if ($dateField === 'paid_at') {
                $query->whereHas('payments', fn ($pq) => $pq->whereBetween('paid_at', [$dateFrom, $dateTo]));
            } else {
                $query->whereBetween($dateField, [$dateFrom, $dateTo]);
            }
        }

        $invoices = $query->paginate(15)->withQueryString();

        // Stats for dashboard - respect same filters except pagination, but not search for cleaner KPI
        $statsBase = Invoice::where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->when($request->filled('status'), fn ($q) => $this->applyStatusFilter($q, $request->status))
            ->when($request->filled('matter_id'), fn ($q) => $q->where('matter_id', $request->matter_id))
            ->when($request->filled('user_id'), fn ($q) => $q->whereHas('matter', fn ($mq) => $mq->where('responsible_user_id', $request->user_id)))
            ->when($dateFrom && $dateTo && $dateField !== 'paid_at', fn ($q) => $q->whereBetween($dateField, [$dateFrom, $dateTo]));

        $outstandingInvoices = (clone $statsBase)
            ->whereIn('status', ['draft', 'approved', 'sent', 'partial'])
            ->get(['id', 'total']);
        $paidPerInvoice = Payment::where('firm_id', $firmId)
            ->whereIn('invoice_id', $outstandingInvoices->pluck('id'))
            ->when($dateField === 'paid_at' && $dateFrom && $dateTo, fn ($q) => $q->whereBetween('paid_at', [$dateFrom, $dateTo]))
            ->selectRaw('invoice_id, SUM(amount) as paid_total')
            ->groupBy('invoice_id')
            ->pluck('paid_total', 'invoice_id');

        $stats = [
            'total_outstanding' => round($outstandingInvoices->sum(
                fn ($inv) => max(0, (float) $inv->total - (float) ($paidPerInvoice[$inv->id] ?? 0))
            ), 2),
            'overdue_amount' => (clone $statsBase)
                ->whereIn('status', ['sent', 'partial'])
                ->whereNotNull('due_date')
                ->where('due_date', '<', now())
                ->get(['id', 'total'])
                ->sum(fn ($inv) => max(0, (float) $inv->total - (float) ($paidPerInvoice[$inv->id] ?? 0))),
            'paid_this_month' => Payment::where('firm_id', $firmId)
                ->when(! $request->user()->isFirmAdmin(), fn ($q) => $q->whereHas('invoice.matter', fn ($qq) => $qq->visibleTo($request->user())))
                ->when($dateFrom && $dateTo, fn ($q) => $q->whereBetween('paid_at', [$dateFrom, $dateTo]), fn ($q) => $q->whereMonth('paid_at', now()->month)->whereYear('paid_at', now()->year))
                ->when($request->filled('matter_id'), fn ($q) => $q->whereHas('invoice', fn ($iq) => $iq->where('matter_id', $request->matter_id)))
                ->sum('amount'),
            'draft_count' => (clone $statsBase)->where('status', 'draft')->count(),
        ];

        $filterOptions = [
            'matters' => Matter::where('firm_id', $firmId)->visibleTo($request->user())->orderBy('name')->get(['id', 'name', 'matter_number']),
            'users' => User::where('firm_id', $firmId)->where('is_active', true)->get(['id', 'full_name']),
        ];

        return Inertia::render('Billing/Index', [
            'invoices' => $invoices,
            'stats' => $stats,
            'filters' => $request->only(['status', 'search', 'matter_id', 'user_id', 'timeframe', 'date_from', 'date_to', 'date_field']),
            'filterOptions' => $filterOptions,
            'hasInvoiceTemplate' => app(\App\Services\InvoiceTemplateService::class)->firmHasTemplate($firmId),
        ]);
    }

    /**
     * Status filter including the two collectable pseudo-statuses the stat
     * cards link to: 'outstanding' (draft/sent/partial) and 'overdue'
     * (sent/partial past due). Plain values pass straight through.
     */
    private function applyStatusFilter(mixed $query, string $status): mixed
    {
        if ($status === 'outstanding') {
            return $query->whereIn('status', ['draft', 'approved', 'sent', 'partial']);
        }

        if ($status === 'overdue') {
            return $query->whereIn('status', ['sent', 'partial'])
                ->whereNotNull('due_date')
                ->where('due_date', '<', now());
        }

        return $query->where('status', $status);
    }

    public function create(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->is_active && (
            $user->canManageFinances()
            || $user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('edit_matters')
        ), 403);

        $firmId = $user->firm_id;

        $matters = $this->invoiceableMatters($user)
            ->with(['responsibleUser', 'contacts'])
            ->orderBy('name')
            ->get()
            ->each(fn ($m) => $m->setAppends([]));

        $matterIds = $matters->pluck('id');

        $unbilledTime = TimeEntry::where('firm_id', $firmId)
            ->where('billed', false)
            ->where('billable', true)
            ->whereNull('invoice_id')
            ->whereIn('matter_id', $matterIds)
            ->with(['matter', 'user'])
            ->orderBy('date', 'desc')
            ->get();

        $unbilledExpenses = Expense::where('firm_id', $firmId)
            ->where('billed', false)
            ->whereNull('invoice_id')
            ->whereIn('matter_id', $matterIds)
            ->with('matter')
            ->orderBy('date', 'desc')
            ->get();

        $firmVatRate = $user->firm->effectiveVatRate();
        $paymentTermsDays = (int) ($user->firm->payment_terms_days ?? 30);

        $selectedMatterId = (string) $request->query('matter_id', '');
        if ($selectedMatterId !== '' && ! $matters->contains('id', $selectedMatterId)) {
            $selectedMatterId = '';
        }

        return Inertia::render('Billing/Create', [
            'matters' => $matters,
            'unbilledTime' => $unbilledTime,
            'unbilledExpenses' => $unbilledExpenses,
            'nextInvoiceNumber' => InvoiceNumberGenerator::peek($firmId),
            'firmVatRate' => $firmVatRate,
            'paymentTermsDays' => $paymentTermsDays,
            'selectedMatterId' => $selectedMatterId !== '' ? $selectedMatterId : null,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->is_active, 403);
        $firmId = $user->firm_id;

        $validated = $request->validate([
            'matter_id' => [
                'required', 'uuid',
                Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $firmId)),
            ],
            'invoice_number' => ['required', 'string', 'max:255'],
            'due_date' => 'required|date',
            'issue_date' => 'nullable|date',
            'line_items' => 'required|array|min:1',
            'line_items.*.description' => 'required|string|max:2000',
            'line_items.*.quantity' => 'required|numeric|min:0|max:100000',
            'line_items.*.unit_rate' => 'required|numeric|min:0|max:10000000',
            'line_items.*.type' => 'nullable|in:time,expense,fixed,fixed_fee',
            'line_items.*.vatable' => 'nullable|boolean',
            'vat_rate' => 'required|numeric|min:0|max:100',
            'discount_amount' => 'nullable|numeric|min:0',
            'discount_reason' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:5000',
            'action' => 'nullable|in:draft,send',
            'message' => 'nullable|string|max:2000',
        ]);

        // A draft may be raised for a matter the person works on. Firm-wide
        // finance staff may raise one for any open matter in the firm.
        // Nothing here numbers or emails the invoice.
        $targetMatter = Matter::where('firm_id', $firmId)->where('id', $validated['matter_id'])->first();
        abort_unless($targetMatter && $request->user()->canRaiseDraftInvoice($targetMatter), 403);
        $targetMatter->ensureMutableBy($request->user());

        // Linked unbilled records must belong to this firm + matter and not already be billed.
        foreach (['bill_time_entry_ids' => [TimeEntry::class, 'time entries'], 'bill_expense_ids' => [Expense::class, 'disbursements']] as $field => [$model, $label]) {
            $ids = array_values(array_filter((array) $request->input($field, [])));
            if (empty($ids)) {
                continue;
            }

            $validCount = $model::whereIn('id', $ids)
                ->where('firm_id', $firmId)
                ->where('matter_id', $validated['matter_id'])
                ->where('billed', false)
                ->whereNull('invoice_id')
                ->count();

            abort_unless($validCount === count($ids), 422, "Some selected {$label} are invalid, already billed, or belong to another matter.");
        }

        $invoiceId = null;

        DB::transaction(function () use ($validated, $firmId, $request, &$invoiceId) {
            $issueDate = isset($validated['issue_date'])
                ? Carbon::parse($validated['issue_date'])
                : now();

            // A draft is not numbered. The number is claimed when the invoice
            // is approved, so deleting a draft cannot open a gap.
            $firm = Firm::find($firmId);

            // Recalculate all money server-side; never trust client-computed amounts.
            $vatRate = ($firm && ! $firm->chargesVat()) ? 0.0 : (float) $validated['vat_rate'];
            $subtotal = 0;
            $vatAmount = 0;
            $lineItems = [];

            foreach ($validated['line_items'] as $item) {
                $qty = round((float) $item['quantity'], 2);
                $rate = round((float) $item['unit_rate'], 2);
                $amount = round($qty * $rate, 2);
                $vatable = filter_var($item['vatable'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $vat = ($vatable && $vatRate > 0) ? round($amount * $vatRate / 100, 2) : 0.0;

                $subtotal += $amount;
                $vatAmount += $vat;

                $lineItems[] = [
                    'description' => $item['description'],
                    'quantity' => $qty,
                    'unit_rate' => $rate,
                    'amount' => $amount,
                    'vat_amount' => $vat,
                    'vatable' => $vatable && $vatRate > 0,
                    'type' => in_array($item['type'] ?? null, ['time', 'expense'], true) ? $item['type'] : 'fixed_fee',
                ];
            }

            $subtotal = round($subtotal, 2);
            $vatAmount = round($vatAmount, 2);
            $discountAmount = round(min((float) ($validated['discount_amount'] ?? 0), $subtotal + $vatAmount), 2);
            $total = round($subtotal + $vatAmount - $discountAmount, 2);

            $invoice = Invoice::create([
                'firm_id' => $firmId,
                'matter_id' => $validated['matter_id'],
                'invoice_number' => null,
                'status' => 'draft',
                'subtotal' => $subtotal,
                'vat_amount' => $vatAmount,
                'vat_rate' => $vatRate,
                'total' => max(0, $total),
                'discount_amount' => $discountAmount,
                'discount_reason' => $validated['discount_reason'] ?? null,
                'due_date' => $validated['due_date'],
                'sent_at' => null,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Honour the issue date shown on the form without touching the
            // model's normal timestamps behaviour.
            if (isset($validated['issue_date'])) {
                $invoice->timestamps = false;
                $invoice->created_at = $issueDate->copy()->setTimeFrom(now());
                $invoice->save();
                $invoice->timestamps = true;
            }

            foreach ($lineItems as $item) {
                $invoice->lineItems()->create($item);
            }

            // Reserve the work on this draft. It is marked billed only when
            // the invoice is approved.
            $timeEntryIds = array_values(array_filter((array) $request->input('bill_time_entry_ids', [])));
            if (! empty($timeEntryIds)) {
                TimeEntry::whereIn('id', $timeEntryIds)
                    ->update(['billed' => false, 'invoice_id' => $invoice->id]);
            }

            $expenseIds = array_values(array_filter((array) $request->input('bill_expense_ids', [])));
            if (! empty($expenseIds)) {
                Expense::whereIn('id', $expenseIds)
                    ->update(['billed' => false, 'invoice_id' => $invoice->id]);
            }

            $invoiceId = $invoice->id;
        });

        return redirect()->route('billing.show', $invoiceId)
            ->with('success', 'Draft invoice prepared. Nothing is numbered or emailed until it is approved and you click Send.');
    }

    public function show(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $invoice->load([
            'matter', 'matter.responsibleUser', 'matter.contacts', 'lineItems', 'payments',
            'approver:id,full_name', 'sender:id,full_name', 'creditor:id,full_name',
            'emails' => fn ($query) => $query->with([
                'sentBy:id,full_name',
                'declinedBy:id,full_name',
                'payment:id,amount',
            ])->latest()->limit(20),
        ]);

        $invoiceArray = $invoice->toArray();

        return Inertia::render('Billing/Show', [
            'invoice' => array_merge($invoiceArray, [
                'lineItems' => $invoice->lineItems->values()->toArray(),
                'payments' => $invoice->payments->values()->toArray(),
                'emails' => $invoice->emails->values()->toArray(),
            ]),
            'partyDetails' => $invoice->matter
                ? \App\Support\DocumentPartyDetails::forMatter($invoice->matter)
                : null,
            'hasInvoiceTemplate' => app(\App\Services\InvoiceTemplateService::class)->firmHasTemplate($invoice->firm_id),
        ]);
    }

    public function update(Request $request, Invoice $invoice)
    {
        $this->authorize('update', $invoice);

        $validated = $request->validate([
            'status' => 'sometimes|in:draft,sent,partial,paid,written_off,cancelled',
            'notes' => 'nullable|string|max:5000',
        ]);

        // Guard rails: cancelled and written-off invoices are terminal; paid
        // invoices cannot be reopened. Only apply these when a status is
        // actually being changed, so editing notes on a settled invoice still
        // works.
        $changingStatus = array_key_exists('status', $validated);

        if ($changingStatus && ! $request->user()->canManageFinances() && ! $request->user()->isFirmAdmin()) {
            return redirect()->back()->with('error', 'Only finance staff can change an invoice status. You can still edit a draft.');
        }

        if ($changingStatus && in_array($validated['status'], ['approved', 'sent'], true)) {
            $message = $validated['status'] === 'approved'
                ? 'Use Approve. Only someone with invoice approval can approve a draft.'
                : 'Use Send to give the invoice to the client. Nothing is emailed until then.';

            return redirect()->back()->with('error', $message);
        }

        if ($changingStatus && ($validated['status'] ?? null) === 'cancelled' && $invoice->ledger_transaction_id) {
            return redirect()->back()->with('error', 'This bill has been posted to the ledger. Issue a credit note instead of cancelling it.');
        }

        if ($changingStatus && $invoice->status === 'cancelled' && $validated['status'] !== 'cancelled') {
            return redirect()->back()->with('error', 'A cancelled invoice cannot be reopened. Duplicate it instead.');
        }

        if ($changingStatus && $invoice->status === 'written_off' && $validated['status'] !== 'written_off') {
            return redirect()->back()->with('error', 'A written-off invoice cannot be reopened. Duplicate it instead.');
        }

        if ($changingStatus && $invoice->status === 'paid' && $validated['status'] !== 'paid') {
            return redirect()->back()->with('error', 'A fully paid invoice cannot change status. Record a refund or write it off via support.');
        }

        // Cancelling releases linked time entries and expenses back to the unbilled pool.
        if (($validated['status'] ?? null) === 'cancelled' && $invoice->status !== 'cancelled') {
            TimeEntry::where('invoice_id', $invoice->id)->update(['billed' => false, 'invoice_id' => null]);
            Expense::where('invoice_id', $invoice->id)->update(['billed' => false, 'invoice_id' => null]);
        }

        if ($request->input('status') === 'paid') {
            $validated['paid_at'] = now();
        }

        $invoice->update($validated);

        return redirect()->back()->with('success', 'Invoice updated.');
    }

    public function recordPayment(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances(), 403);

        $maxAmount = $invoice->amount_outstanding;

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.$maxAmount],
            'method' => 'required|in:cash,cheque,bacs,faster_payments,chaps,card,bank_transfer,stripe_card',
            'paid_at' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $payment = Payment::create([
            'firm_id' => $invoice->firm_id,
            'invoice_id' => $invoice->id,
            'amount' => $validated['amount'],
            'method' => $validated['method'],
            'paid_at' => $validated['paid_at'],
            'notes' => $validated['notes'] ?? null,
        ]);

        $invoice->refresh();

        // Office money for a delivered bill. The client ledger is left
        // alone; taking client cash is the separate transfer, and only
        // after the bill has been sent. A second call for this payment
        // does not post again.
        $ledger = (new LedgerService($invoice->firm_id, $request->user()->id))
            ->recordInvoiceOfficeReceipt($payment);
        if ($ledger) {
            activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
                'payment_id' => $payment->id,
                'ledger_transaction_id' => $ledger->id,
                'amount' => $payment->amount,
                'method' => $payment->method,
            ])->log('invoice_payment_posted_to_office_ledger');
        }

        if ($invoice->amount_outstanding <= 0.01) {
            $invoice->update(['status' => 'paid', 'paid_at' => $validated['paid_at']]);
        } elseif ($invoice->amount_paid > 0) {
            $invoice->update(['status' => 'partial']);
        }

        // Prepare a receipt for staff to check. Nothing is emailed until
        // someone clicks Send. No client email on the matter means no
        // receipt row — the payment itself is already recorded, and the
        // invoice PDF (which shows the payment) can still be downloaded.
        $invoice->loadMissing(['matter.contacts']);
        $contact = $invoice->emailableClientContact();
        if ($contact) {
            $receipt = app(InvoiceEmailService::class)->prepare(
                $invoice,
                InvoiceEmail::TYPE_PAYMENT_RECEIPT,
                $contact->invoiceEmail(),
                $contact->invoiceName(),
                $request->user(),
                $payment,
            );

            activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
                'email_id' => $receipt->id,
                'payment_id' => $payment->id,
                'recipient_email' => $receipt->recipient_email,
                'prepared_at' => now()->toIso8601String(),
            ])->log('payment_receipt_prepared');

            $message = 'Payment recorded. The receipt is ready to check and send. Nothing has been sent to the client yet.';
        } else {
            $message = 'Payment recorded. No email address is on file for this client, so no receipt email was prepared. Download or print the invoice PDF on this page. It shows the payment.';
        }

        return redirect()->back()->with('success', $message);
    }

    public function destroy(Invoice $invoice)
    {
        $this->authorize('delete', $invoice);

        // Numbered invoices stay on the record. A credit note reverses them.
        // Only an unapproved draft (which has no number) can be deleted.
        if ($invoice->status !== 'draft' || $invoice->invoice_number) {
            return redirect()->route('billing.index')
                ->with('error', 'An approved invoice cannot be deleted. Issue a credit note so the number is kept and the bill is reversed.');
        }

        // Unlink time entries and expenses so they return to the unbilled pool
        TimeEntry::where('invoice_id', $invoice->id)->update(['billed' => false, 'invoice_id' => null]);
        Expense::where('invoice_id', $invoice->id)->update(['billed' => false, 'invoice_id' => null]);

        activity()->causedBy(auth()->user())->performedOn($invoice)->withProperties([
            'invoice_number' => $invoice->invoice_number,
            'total' => $invoice->total,
        ])->log('invoice_deleted');

        $invoice->delete();

        return redirect()->route('billing.index')
            ->with('success', 'Invoice deleted.');
    }

    public function sendEmail(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);

        if ($invoice->status === 'draft') {
            return back()->with('error', 'Approve the invoice before sending it. Nothing is emailed until you click Send.');
        }

        if (! in_array($invoice->status, ['approved', 'sent', 'partial', 'paid'], true)) {
            return back()->with('error', 'This invoice cannot be emailed.');
        }

        $validated = $request->validate([
            'recipient_email' => 'required|email',
            'recipient_name' => 'nullable|string|max:255',
            'message' => 'nullable|string|max:2000',
        ]);

        $invoice->load(['matter', 'matter.contacts', 'lineItems']);

        $recipient = strtolower(trim($validated['recipient_email']));

        // The invoice carries the firm's bank details, so it may only be sent
        // to an address already recorded against this matter -- otherwise the
        // endpoint is a self-service exfiltration channel.
        $permitted = $this->matterRecipientEmails($invoice);

        if (! $permitted->contains($recipient)) {
            return back()->withErrors([
                'recipient_email' => 'Invoices can only be emailed to a contact on this matter. Add the recipient to the matter first.',
            ]);
        }

        $contact = $invoice->matter->contacts->first(function (Contact $contact) use ($recipient) {
            return strtolower(trim((string) $contact->email)) === $recipient
                || strtolower(trim((string) $contact->contact_person_email)) === $recipient;
        });

        $clientName = ($validated['recipient_name'] ?? null)
            ?: $contact?->invoiceName()
            ?: 'Valued Client';

        $email = $this->dispatchInvoiceEmail(
            $invoice,
            InvoiceEmail::TYPE_INVOICE,
            $validated['recipient_email'],
            $clientName,
            $request->user(),
            $validated['message'] ?? null,
        );

        if ($invoice->matter) {
            app(\App\Services\ClientUpdateRecorder::class)->record(
                $invoice->matter,
                $request->user(),
                'Invoice emailed to the client.',
            );
        }

        return back()->with(...$this->emailFlash($email, 'Invoice email'));
    }

    /**
     * Send an immediate payment reminder. The scheduled command handles the
     * automatic milestones; this is the "chase it now" button.
     */
    public function sendReminder(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);

        if (! in_array($invoice->status, ['sent', 'partial'], true)) {
            return back()->with('error', 'Reminders can only be sent for invoices that have already been sent to the client.');
        }

        if ($invoice->amount_outstanding <= 0.01) {
            return back()->with('error', 'This invoice has no outstanding balance.');
        }

        $invoice->loadMissing(['matter.contacts']);

        $contact = $invoice->emailableClientContact();
        if (! $contact) {
            return back()->with('error', 'Add an email address to a contact on this matter before sending a reminder.');
        }

        $email = $this->dispatchInvoiceEmail(
            $invoice,
            InvoiceEmail::TYPE_REMINDER_MANUAL,
            $contact->invoiceEmail(),
            $contact->invoiceName(),
            $request->user(),
        );

        $invoice->loadMissing('matter');
        if ($invoice->matter) {
            app(\App\Services\ClientUpdateRecorder::class)->record(
                $invoice->matter,
                $request->user(),
                'Invoice reminder emailed to the client.',
            );
        }

        return back()->with(...$this->emailFlash($email, 'Reminder'));
    }

    public function retryEmail(Request $request, Invoice $invoice, InvoiceEmail $invoiceEmail)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);

        abort_unless($invoiceEmail->invoice_id === $invoice->id, 404);

        if ($invoiceEmail->status === InvoiceEmail::STATUS_READY_TO_SEND) {
            return back()->with('error', 'This receipt has not been sent yet. Check it and use Send.');
        }

        if ($invoiceEmail->status === InvoiceEmail::STATUS_NOT_SENT) {
            return back()->with('error', 'This receipt was marked as not to be sent.');
        }

        if ($invoiceEmail->status === InvoiceEmail::STATUS_SENT) {
            return back()->with('error', 'That email has already been delivered.');
        }

        $invoiceEmail->update([
            'status' => InvoiceEmail::STATUS_QUEUED,
            'attempts' => 0,
            'last_error' => null,
        ]);

        $email = $this->dispatchEmailLog($invoiceEmail);

        return back()->with(...$this->emailFlash($email, 'Email'));
    }

    /**
     * Staff have checked a prepared payment receipt and chosen to send it.
     * Only then does it join the same tracked outbox as invoices.
     */
    public function sendReceipt(Request $request, Invoice $invoice, InvoiceEmail $invoiceEmail)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);
        $this->assertReceiptOnInvoice($invoice, $invoiceEmail);

        if ($invoiceEmail->status === InvoiceEmail::STATUS_SENT) {
            return back()->with('error', 'That receipt has already been sent.');
        }

        if ($invoiceEmail->status === InvoiceEmail::STATUS_NOT_SENT) {
            return back()->with('error', 'This receipt was marked as not to be sent.');
        }

        if ($invoiceEmail->status !== InvoiceEmail::STATUS_READY_TO_SEND) {
            return back()->with('error', 'This receipt is not waiting to be sent.');
        }

        $validated = $request->validate([
            'recipient_email' => 'nullable|email',
            'recipient_name' => 'nullable|string|max:255',
        ]);

        $requested = trim((string) ($validated['recipient_email'] ?? $invoiceEmail->recipient_email));
        $recipient = strtolower($requested);

        if (! $this->matterRecipientEmails($invoice)->contains($recipient)) {
            return back()->withErrors([
                'recipient_email' => 'Receipts can only be emailed to a contact on this matter. Add the recipient to the matter first.',
            ]);
        }

        $contact = $this->contactForRecipient($invoice, $recipient);
        $name = filled($validated['recipient_name'] ?? null)
            ? $validated['recipient_name']
            : ($contact?->invoiceName() ?: $invoiceEmail->recipient_name);

        $claimed = InvoiceEmail::query()
            ->whereKey($invoiceEmail->id)
            ->where('status', InvoiceEmail::STATUS_READY_TO_SEND)
            ->update([
                'status' => InvoiceEmail::STATUS_QUEUED,
                'recipient_email' => $requested,
                'recipient_name' => $name,
                'sent_by_user_id' => $request->user()->id,
                'attempts' => 0,
                'last_error' => null,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return back()->with('error', 'This receipt is not waiting to be sent.');
        }

        $invoiceEmail->refresh();

        activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
            'email_id' => $invoiceEmail->id,
            'payment_id' => $invoiceEmail->payment_id,
            'recipient_email' => $invoiceEmail->recipient_email,
            'clicked_at' => now()->toIso8601String(),
        ])->log('payment_receipt_sent');

        $email = $this->dispatchEmailLog($invoiceEmail);

        $invoice->loadMissing('matter');
        if ($invoice->matter) {
            app(\App\Services\ClientUpdateRecorder::class)->record(
                $invoice->matter,
                $request->user(),
                'Payment receipt emailed to the client.',
            );
        }

        return back()->with(...$this->emailFlash($email, 'Payment receipt'));
    }

    /**
     * Keep the receipt on the invoice but never email it (for example a
     * client who paid in cash and was given a paper copy).
     */
    public function declineReceipt(Request $request, Invoice $invoice, InvoiceEmail $invoiceEmail)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);
        $this->assertReceiptOnInvoice($invoice, $invoiceEmail);

        if ($invoiceEmail->status !== InvoiceEmail::STATUS_READY_TO_SEND) {
            return back()->with('error', 'Only a receipt that is waiting to be sent can be marked as not to be sent.');
        }

        $claimed = InvoiceEmail::query()
            ->whereKey($invoiceEmail->id)
            ->where('status', InvoiceEmail::STATUS_READY_TO_SEND)
            ->update([
                'status' => InvoiceEmail::STATUS_NOT_SENT,
                'declined_by_user_id' => $request->user()->id,
                'declined_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return back()->with('error', 'Only a receipt that is waiting to be sent can be marked as not to be sent.');
        }

        $invoiceEmail->refresh();

        activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
            'email_id' => $invoiceEmail->id,
            'payment_id' => $invoiceEmail->payment_id,
            'recipient_email' => $invoiceEmail->recipient_email,
            'declined_at' => $invoiceEmail->declined_at?->toIso8601String(),
        ])->log('payment_receipt_not_sent');

        return back()->with('success', 'Receipt kept on record. It will not be emailed to the client.');
    }

    /**
     * Show the receipt email as the client would see it, without sending it.
     */
    public function previewReceipt(Invoice $invoice, InvoiceEmail $invoiceEmail)
    {
        $this->authorize('view', $invoice);
        abort_unless(auth()->user()->canManageFinances() || auth()->user()->canApproveInvoices(), 403);
        $this->assertReceiptOnInvoice($invoice, $invoiceEmail);

        $invoice->loadMissing(['matter.contacts', 'lineItems', 'firm', 'payments']);
        $mailable = app(InvoiceEmailService::class)->mailableFor($invoiceEmail, $invoice, $invoice->firm);

        return response($mailable->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    /**
     * Create a fresh draft from an existing invoice. Line items, VAT, discount
     * and notes are copied; time entries and expenses are deliberately not
     * re-linked because they belong to the original invoice.
     */
    public function duplicate(Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless(auth()->user()->canManageFinances(), 403);

        $invoice->load(['lineItems', 'matter']);
        $matter = $invoice->matter;
        abort_unless($matter, 404);

        abort_unless(
            Matter::where('firm_id', $invoice->firm_id)
                ->visibleTo(auth()->user())
                ->whereKey($matter->id)
                ->exists(),
            403
        );

        $matter->ensureMutableBy(auth()->user());

        $copy = DB::transaction(function () use ($invoice) {
            $firm = Firm::find($invoice->firm_id);
            $dueDate = now()->addDays((int) ($firm?->payment_terms_days ?? 30));

            $copy = Invoice::create([
                'firm_id' => $invoice->firm_id,
                'matter_id' => $invoice->matter_id,
                'invoice_number' => null,
                'status' => 'draft',
                'subtotal' => $invoice->subtotal,
                'vat_amount' => $invoice->vat_amount,
                'vat_rate' => $invoice->vat_rate,
                'total' => $invoice->total,
                'discount_amount' => $invoice->discount_amount,
                'discount_reason' => $invoice->discount_reason,
                'due_date' => $dueDate->toDateString(),
                'notes' => $invoice->notes,
            ]);

            foreach ($invoice->lineItems as $item) {
                $copy->lineItems()->create([
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_rate' => $item->unit_rate,
                    'amount' => $item->amount,
                    'vat_amount' => $item->vat_amount,
                    'vatable' => $item->vatable,
                    'type' => $item->type,
                ]);
            }

            return $copy;
        });

        activity()->causedBy(auth()->user())->performedOn($copy)->withProperties([
            'duplicated_from' => $invoice->id,
            'duplicated_from_number' => $invoice->invoice_number,
        ])->log('invoice_duplicated');

        return redirect()->route('billing.show', $copy)
            ->with('success', 'Invoice duplicated as a draft. Review it before sending.');
    }

    /**
     * Write off the outstanding balance. The invoice stays on record with its
     * payments intact (a write-off is an accounting decision, not a deletion),
     * and linked time/expenses stay billed because the work was invoiced.
     */
    public function writeOff(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances(), 403);

        if (in_array($invoice->status, ['paid', 'cancelled', 'written_off', 'credited'], true)) {
            return back()->with('error', 'This invoice cannot be written off in its current state.');
        }

        if ($invoice->amount_outstanding <= 0.01) {
            return back()->with('error', 'This invoice has no outstanding balance to write off.');
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $writtenOff = $invoice->amount_outstanding;

        $invoice->update(['status' => 'written_off']);

        activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
            'amount_written_off' => $writtenOff,
            'reason' => $validated['reason'] ?? null,
        ])->log('invoice_written_off');

        return back()->with('success', "Invoice {$invoice->invoice_number} written off (£".number_format($writtenOff, 2).').');
    }

    public function downloadPdf(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $invoice->load(['matter', 'matter.contacts', 'lineItems']);

        $name = $invoice->invoice_number ?: 'draft';

        return InvoicePdf::make($invoice, $invoice->firm)
            ->download("invoice-{$name}.pdf");
    }

    public function downloadDocx(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $service = app(\App\Services\InvoiceTemplateService::class);
        abort_unless($service->firmHasTemplate($invoice->firm_id), 404);

        $path = $service->render($invoice);
        $name = LetterDocx::safeDownloadName(($invoice->invoice_number ?: 'draft').'.docx');

        return response()->download($path, $name, [
            'Content-Type' => LetterDocx::MIME,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    public function prepareForMatter(Request $request, Matter $matter, InvoiceWorkflow $workflow)
    {
        abort_unless($matter->firm_id === $request->user()->firm_id, 404);
        abort_unless($request->user()->canRaiseDraftInvoice($matter), 403);
        $matter->ensureMutableBy($request->user());

        $invoice = $workflow->prepareDraft($matter, $request->user());

        if (! $invoice) {
            return back()->with('error', 'There is no unbilled time or disbursements on this matter to put on an invoice.');
        }

        return redirect()->route('billing.show', $invoice)
            ->with('success', 'Draft invoice prepared from unbilled time and disbursements. It is not numbered or sent until it is approved and you click Send.');
    }

    /**
     * Optional follow-up after a client care letter or letter of authority
     * has been sent or posted. This only opens a draft for staff review.
     * It never numbers, approves, or emails an invoice.
     */
    public function prepareDraftAfterLetter(Request $request, Matter $matter, MatterLetter $letter, InvoiceWorkflow $workflow)
    {
        abort_unless($matter->firm_id === $request->user()->firm_id, 404);
        abort_unless($letter->matter_id === $matter->id && $letter->firm_id === $matter->firm_id, 404);
        abort_unless(in_array($letter->kind, [LetterCatalogue::KIND_CLIENT_CARE, LetterCatalogue::KIND_AUTHORITY], true), 404);
        abort_unless(in_array($letter->status, [
            MatterLetter::STATUS_SENT,
            MatterLetter::STATUS_POSTED,
            MatterLetter::STATUS_SIGNED,
        ], true), 422);
        abort_unless($request->user()->canRaiseDraftInvoice($matter), 403);
        $matter->ensureMutableBy($request->user());

        $invoice = $workflow->prepareDraft($matter, $request->user());

        if (! $invoice) {
            return redirect()->route('billing.create', ['matter_id' => $matter->id])
                ->with('success', 'No unbilled time or disbursements are on this matter yet. The draft invoice form is open with this matter selected. Nothing is numbered or sent until you save a draft and it is approved.');
        }

        return redirect()->route('billing.show', $invoice)
            ->with('success', 'Draft invoice prepared for review. It is not numbered or sent until it is approved and you click Send.');
    }

    public function monthEnd(Request $request)
    {
        abort_unless($request->user()->canViewFinances(), 403);

        $user = $request->user();
        $matters = $this->mattersWithUnbilledWork($user);

        return Inertia::render('Billing/MonthEnd', [
            'matters' => $matters,
            'canPrepare' => $user->canManageFinances(),
        ]);
    }

    public function prepareMonthEnd(Request $request, InvoiceWorkflow $workflow)
    {
        abort_unless($request->user()->canManageFinances(), 403);

        $firmId = $request->user()->firm_id;
        $validated = $request->validate([
            'matter_ids' => ['required', 'array', 'min:1'],
            'matter_ids.*' => ['uuid'],
        ]);

        $matters = Matter::where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->whereIn('id', $validated['matter_ids'])
            ->get();

        if ($matters->count() !== count(array_unique($validated['matter_ids']))) {
            return back()->with('error', 'One or more matters could not be invoiced.');
        }

        $prepared = 0;
        foreach ($matters as $matter) {
            if ($matter->isClosed() && ! $request->user()->isFirmAdmin()) {
                continue;
            }
            if ($workflow->prepareDraft($matter, $request->user())) {
                $prepared++;
            }
        }

        if ($prepared === 0) {
            return back()->with('error', 'None of those matters had unbilled time or disbursements.');
        }

        return redirect()->route('billing.index')
            ->with('success', $prepared === 1
                ? '1 draft invoice prepared. Nothing has been sent.'
                : "{$prepared} draft invoices prepared. Nothing has been sent.");
    }

    public function chasers(Request $request)
    {
        abort_unless($request->user()->canViewFinances(), 403);

        $invoices = Invoice::with(['matter:id,name,matter_number'])
            ->withSum('payments as amount_paid', 'amount')
            ->where('firm_id', $request->user()->firm_id)
            ->visibleTo($request->user())
            ->whereIn('status', ['sent', 'partial'])
            ->where('chasers_sent', '<', Invoice::CHASER_LIMIT)
            ->whereNotNull('due_date')
            ->orderBy('due_date')
            ->get()
            ->filter(fn (Invoice $invoice) => $invoice->isChaserReady())
            ->values();

        return Inertia::render('Billing/Chasers', [
            'invoices' => $invoices,
            'canSend' => $request->user()->canManageFinances() || $request->user()->canApproveInvoices(),
        ]);
    }

    public function approve(Request $request, Invoice $invoice, InvoiceWorkflow $workflow)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canApproveInvoices(), 403);

        try {
            $workflow->approve($invoice, $request->user());
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', 'Invoice approved. It now has its number and the bill is on the office ledger. It has not been sent.');
    }

    public function creditNote(Request $request, Invoice $invoice, InvoiceWorkflow $workflow)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances(), 403);

        try {
            $credited = $workflow->creditNote($invoice, $request->user());
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', "Credit note {$credited->credit_note_number} issued. The bill has been reversed and the invoice number kept.");
    }

    public function sendChaser(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);
        abort_unless($request->user()->canManageFinances() || $request->user()->canApproveInvoices(), 403);

        $invoice->loadMissing(['matter.contacts', 'payments']);

        if (! $invoice->isChaserReady()) {
            return back()->with('error', 'This invoice is not ready for a chaser. A chaser can be sent 7 days after the due date, and a second one 7 days after the first, up to two in total.');
        }

        $contact = $invoice->emailableClientContact();
        if (! $contact) {
            return back()->with('error', 'Add an email address to a contact on this matter before sending a chaser.');
        }

        $which = ((int) $invoice->chasers_sent) + 1;
        $type = $which === 1 ? InvoiceEmail::TYPE_CHASER_1 : InvoiceEmail::TYPE_CHASER_2;

        $email = $this->dispatchInvoiceEmail(
            $invoice,
            $type,
            $contact->invoiceEmail(),
            $contact->invoiceName(),
            $request->user(),
        );

        if ($email->status === InvoiceEmail::STATUS_FAILED) {
            return back()->with('warning', "Chaser {$which} could not be sent. It has not been counted. Try again from this page.");
        }

        $invoice->update([
            'chasers_sent' => $which,
            'last_chaser_at' => now(),
        ]);

        activity()->causedBy($request->user())->performedOn($invoice)->withProperties([
            'chaser' => $which,
            'sent_to' => $email->recipient_email,
        ])->log('invoice_chaser_sent');

        return back()->with(...$this->emailFlash($email, "Chaser {$which}"));
    }

    /**
     * @return \Illuminate\Support\Collection<int, Matter>
     */
    private function mattersWithUnbilledWork(User $user)
    {
        return Matter::query()
            ->where('firm_id', $user->firm_id)
            ->visibleTo($user)
            ->whereIn('status', Matter::ACTIVE_STATUSES)
            ->where(function ($query) {
                $query->whereHas('timeEntries', fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id'))
                    ->orWhereHas('expenses', fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id'));
            })
            ->withSum(['timeEntries as unbilled_time' => fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id')], 'amount')
            ->withSum(['expenses as unbilled_disbursements' => fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id')], 'amount')
            ->withCount([
                'timeEntries as unbilled_time_count' => fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id'),
                'expenses as unbilled_disbursement_count' => fn ($q) => $q->where('billable', true)->where('billed', false)->whereNull('invoice_id'),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (Matter $matter) => [
                'id' => $matter->id,
                'name' => $matter->name,
                'matter_number' => $matter->matter_number,
                'unbilled_time' => round((float) $matter->unbilled_time, 2),
                'unbilled_disbursements' => round((float) $matter->unbilled_disbursements, 2),
                'unbilled_time_count' => (int) $matter->unbilled_time_count,
                'unbilled_disbursement_count' => (int) $matter->unbilled_disbursement_count,
            ])
            ->values();
    }

    private function assertReceiptOnInvoice(Invoice $invoice, InvoiceEmail $invoiceEmail): void
    {
        abort_unless($invoiceEmail->invoice_id === $invoice->id, 404);
        abort_unless($invoiceEmail->firm_id === $invoice->firm_id, 404);
        abort_unless($invoiceEmail->type === InvoiceEmail::TYPE_PAYMENT_RECEIPT, 404);
    }

    /**
     * @return Collection<int, string>
     */
    /**
     * Matters a person may put on a draft invoice: their own files, or
     * every open file when they can see firm-wide finance.
     */
    private function invoiceableMatters(User $user)
    {
        $query = Matter::where('firm_id', $user->firm_id)
            ->whereIn('status', Matter::ACTIVE_STATUSES);

        if ($user->canViewFinances()) {
            return $query->visibleTo($user);
        }

        return $query->where(function ($q) use ($user) {
            $q->where('responsible_user_id', $user->id)
                ->orWhereHas('assignees', fn ($qq) => $qq->where('users.id', $user->id));
        });
    }

    private function matterRecipientEmails(Invoice $invoice)
    {
        $invoice->loadMissing('matter.contacts');

        return collect($invoice->matter?->contacts ?? [])
            ->flatMap(fn ($contact) => [$contact->email, $contact->contact_person_email])
            ->filter()
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->unique()
            ->values();
    }

    private function contactForRecipient(Invoice $invoice, string $recipient): ?Contact
    {
        $invoice->loadMissing('matter.contacts');

        return $invoice->matter?->contacts->first(function (Contact $contact) use ($recipient) {
            return strtolower(trim((string) $contact->email)) === $recipient
                || strtolower(trim((string) $contact->contact_person_email)) === $recipient;
        });
    }

    /**
     * Create the delivery row and push it to the queue. Returns the freshest
     * copy so callers can report sent / queued / failed accurately.
     */
    private function dispatchInvoiceEmail(
        Invoice $invoice,
        string $type,
        string $email,
        ?string $name,
        ?User $user,
        ?string $message = null,
        ?Payment $payment = null,
    ): InvoiceEmail {
        $service = app(InvoiceEmailService::class);

        $log = $service->queue($invoice, $type, $email, $name, $user, $message, $payment);

        return $this->dispatchEmailLog($log);
    }

    private function dispatchEmailLog(InvoiceEmail $log): InvoiceEmail
    {
        $service = app(InvoiceEmailService::class);

        try {
            $service->dispatch($log);
        } catch (\Throwable $e) {
            // A synchronous queue (dev/test) surfaces driver errors here; the
            // queued path records them inside the job instead.
            Log::warning('Invoice email dispatch failed', [
                'invoice_email_id' => $log->id,
                'invoice_id' => $log->invoice_id,
                'error' => $e->getMessage(),
            ]);
        }

        return $log->fresh();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function emailFlash(InvoiceEmail $email, string $subject): array
    {
        $failedSynchronously = $email->status === InvoiceEmail::STATUS_QUEUED
            && $email->attempts > 0
            && config('queue.default') === 'sync';

        if ($email->status === InvoiceEmail::STATUS_SENT) {
            return ['success', "{$subject} sent to {$email->recipient_email}."];
        }

        if ($email->status === InvoiceEmail::STATUS_FAILED || $failedSynchronously) {
            return ['warning', "{$subject} could not be sent to {$email->recipient_email}. Retry from the invoice page or check the mail configuration."];
        }

        return ['success', "{$subject} queued for delivery to {$email->recipient_email}."];
    }
}
