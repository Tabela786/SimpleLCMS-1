<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsIndexTables;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController extends Controller
{
    use SortsIndexTables;

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canViewFinances(), 403);

        $user = $request->user();
        $firmId = $user->firm_id;

        $query = Payment::with(['invoice', 'invoice.matter', 'invoice.matter.contacts'])
            ->where('firm_id', $firmId)
            ->when(! $request->user()->isFirmAdmin(), fn ($q) => $q->whereHas('invoice.matter', fn ($qq) => $qq->visibleTo($request->user())));

        $sortBy = $request->input('sort_by');
        $sortDir = $this->normalizeSortDir($request->input('sort_dir'));
        $sortApplied = $this->applyTableSort($query, [
            'date' => ['expr' => 'payments.paid_at'],
            'matter' => ['expr' => '(SELECT name FROM matters WHERE matters.id = (SELECT matter_id FROM invoices WHERE invoices.id = payments.invoice_id))'],
            'invoice' => ['expr' => '(SELECT invoice_number FROM invoices WHERE invoices.id = payments.invoice_id)'],
            'method' => ['expr' => 'payments.method'],
            'amount' => ['expr' => 'payments.amount'],
            'notes' => ['expr' => 'payments.notes'],
        ], $sortBy, $sortDir);
        if (! $sortApplied) {
            $sortBy = null;
            $query->orderBy('paid_at', 'desc');
        }
        $query->orderBy('payments.created_at', 'desc');

        if ($request->filled('matter_id')) {
            $query->whereHas('invoice', fn ($q) => $q->where('matter_id', $request->matter_id));
        }

        if ($request->filled('method')) {
            $query->where('method', $request->method);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('paid_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('paid_at', '<=', $request->date_to);
        }

        $transactions = $query->paginate(25)->withQueryString();

        $outstandingInvoices = Invoice::where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->whereIn('status', ['draft', 'sent', 'partial'])
            ->get(['id', 'total']);
        $paidPerInvoice = Payment::where('firm_id', $firmId)
            ->whereIn('invoice_id', $outstandingInvoices->pluck('id'))
            ->selectRaw('invoice_id, SUM(amount) as paid_total')
            ->groupBy('invoice_id')
            ->pluck('paid_total', 'invoice_id');
        $outstanding = $outstandingInvoices->sum(fn ($inv) => max(0, (float) $inv->total - (float) ($paidPerInvoice[$inv->id] ?? 0)));

        // Money stats follow the same assignment scope as the listing:
        // non-admins see totals for their matters only.
        $assignedScope = fn ($q) => $request->user()->isFirmAdmin()
            ? $q
            : $q->whereHas('invoice.matter', fn ($qq) => $qq->visibleTo($request->user()));

        $stats = [
            'total_received' => (float) $assignedScope(Payment::where('firm_id', $firmId))->sum('amount'),
            'received_this_month' => (float) $assignedScope(Payment::where('firm_id', $firmId))
                ->whereMonth('paid_at', now()->month)
                ->whereYear('paid_at', now()->year)
                ->sum('amount'),
            'received_this_week' => (float) $assignedScope(Payment::where('firm_id', $firmId))
                ->whereBetween('paid_at', [now()->startOfWeek(), now()->endOfWeek()])
                ->sum('amount'),
            'outstanding' => (float) $outstanding,
        ];

        $matters = Matter::where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->orderBy('name')
            ->get(['id', 'name', 'matter_number'])
            ->each(fn ($m) => $m->setAppends([]));

        $openInvoices = Invoice::with('matter')
            ->where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->whereNotIn('status', ['paid', 'cancelled'])
            ->orderBy('created_at', 'desc')
            ->get(['id', 'invoice_number', 'total', 'status', 'matter_id'])
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'total' => (float) $inv->total,
                'status' => $inv->status,
                'matter_name' => $inv->matter?->name ?? '—',
                'matter_number' => $inv->matter?->matter_number ?? '—',
            ]);

        return Inertia::render('Transactions/Index', [
            'transactions' => $transactions,
            'stats' => $stats,
            'matters' => $matters,
            'openInvoices' => $openInvoices,
            'filters' => [...$request->only('matter_id', 'method', 'date_from', 'date_to'), 'sort_by' => $sortBy, 'sort_dir' => $sortBy ? $sortDir : null],
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->canManageFinances(), 403);

        $user = $request->user();
        $firmId = $user->firm_id;

        $validated = $request->validate([
            'invoice_id' => ['required', 'uuid', Rule::exists('invoices', 'id')->where(fn ($q) => $q->where('firm_id', $request->user()->firm_id))],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'in:cash,cheque,bacs,faster_payments,chaps,card,bank_transfer,stripe_card'],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = Invoice::where('id', $validated['invoice_id'])
            ->where('firm_id', $firmId)
            ->visibleTo($request->user())
            ->firstOrFail();

        $payment = Payment::create([
            'firm_id' => $firmId,
            'invoice_id' => $invoice->id,
            'amount' => $validated['amount'],
            'method' => $validated['method'],
            'paid_at' => $validated['paid_at'],
            'notes' => $validated['notes'] ?? null,
        ]);

        $totalPaid = Payment::where('invoice_id', $invoice->id)->sum('amount');
        if ($totalPaid >= $invoice->total) {
            $invoice->update(['status' => 'paid', 'paid_at' => $validated['paid_at']]);
        } elseif ($totalPaid > 0) {
            $invoice->update(['status' => 'partial']);
        }

        activity()->causedBy($user)->performedOn($payment)->log('payment_recorded');

        return back()->with('success', 'Payment recorded successfully.');
    }
}
