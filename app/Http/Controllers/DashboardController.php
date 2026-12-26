<?php

namespace App\Http\Controllers;

use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TrustEntry;
use App\Services\Compliance\HealthCheckScanner;
use App\Services\Compliance\HealthCheckVisibility;
use App\Support\ReconciliationAttention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->user()->hasRole('super_admin')) {
            return redirect()->route('superadmin.dashboard');
        }

        $user = $request->user();
        $firmId = $user->firm_id;

        abort_unless($user->is_active, 403);
        $isAdmin = $user->isFirmAdmin();

        $today = Carbon::today();
        $weekStart = Carbon::now()->startOfWeek();
        $monthStart = Carbon::now()->startOfMonth();

        $recentMatters = Matter::where('firm_id', $firmId)
            ->visibleTo($user)
            ->with(['responsibleUser', 'contacts'])
            ->latest()
            ->take(5)
            ->get();

        // Widget window: overdue tasks stay listed only while within 3 days
        // past due. Older overdues remain in the overdue count and the Tasks
        // page — the widget stays actionable instead of clogging.
        $upcomingTasks = $this->whereMatterIsOpen(
            Task::where('firm_id', $firmId)
                ->visibleTo($user)
                ->where('status', '!=', 'done')
                ->where(function ($q) use ($today) {
                    $q->whereNull('due_date')
                        ->orWhereDate('due_date', '>=', $today->copy()->subDays(3));
                }),
            $firmId
        )
            ->with('assignee')
            ->orderByRaw('due_date IS NULL, due_date ASC')
            ->take(5)
            ->get();

        $stats = Cache::remember(
            'dashboard-stats:'.$firmId.':'.$user->id.':'.($user->canViewFinances() ? '1' : '0'),
            60,
            fn () => $this->dashboardStats($user, $firmId, $isAdmin, $today, $weekStart, $monthStart),
        );

        $awaitingClientPayments = 0;
        if ($user->canViewFinances()) {
            $awaitingClientPayments = FinancialTransaction::awaitingFor($user)->count();
        }

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'viewFinancial' => $user->canViewFinances(),
            'awaitingClientPayments' => $awaitingClientPayments,
            'recentMatters' => $recentMatters,
            'upcomingTasks' => $upcomingTasks,
            'reconciliationNotice' => $user->canViewFinances()
                ? ReconciliationAttention::message($firmId)
                : null,
            'healthAttention' => $this->healthAttention($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardStats($user, string $firmId, bool $isAdmin, Carbon $today, Carbon $weekStart, Carbon $monthStart): array
    {
        $hoursScope = fn ($q) => $isAdmin ? $q : $q->where('user_id', $user->id);

        $hoursToday = $hoursScope(TimeEntry::where('firm_id', $firmId))
            ->whereDate('date', $today)
            ->sum('duration_minutes') / 60;

        $hoursWeek = $hoursScope(TimeEntry::where('firm_id', $firmId))
            ->whereBetween('date', [$weekStart, $today])
            ->sum('duration_minutes') / 60;

        $hoursMonth = $hoursScope(TimeEntry::where('firm_id', $firmId))
            ->whereBetween('date', [$monthStart, $today])
            ->sum('duration_minutes') / 60;

        $matterBase = Matter::where('firm_id', $firmId)->visibleTo($user);
        $openMattersCount = (clone $matterBase)->open()->count();
        $openedMattersCount = (clone $matterBase)->whereIn('status', Matter::OPENED_STATUSES)->count();
        $inProgressMattersCount = (clone $matterBase)->whereIn('status', Matter::PROGRESS_STATUSES)->count();
        $onHoldMattersCount = (clone $matterBase)->where('status', 'on_hold')->count();
        $closedMattersCount = (clone $matterBase)->closed()->count();

        $taskBase = Task::where('firm_id', $firmId)->visibleTo($user);
        $overdueTasks = $this->whereMatterIsOpen(
            (clone $taskBase)
                ->where('status', '!=', 'done')
                ->whereDate('due_date', '<', $today),
            $firmId
        )->count();

        $stats = [
            'hours_today' => round($hoursToday, 1),
            'hours_week' => round($hoursWeek, 1),
            'hours_month' => round($hoursMonth, 1),
            'open_matters' => $openMattersCount,
            'opened_matters' => $openedMattersCount,
            'in_progress_matters' => $inProgressMattersCount,
            'on_hold_matters' => $onHoldMattersCount,
            'closed_matters' => $closedMattersCount,
            'overdue_tasks' => $overdueTasks,
        ];

        if ($user->canViewFinances()) {
            // view_finances is firm-wide: Partner, COFA, Accounts and firm admins
            // see the firm's figures, not only the matters they personally run.
            $visibleMatterIds = null;
            $invoiceScope = fn ($q) => $q;

            $hoursBilled = $hoursScope(TimeEntry::where('firm_id', $firmId))
                ->where('billed', true)
                ->whereBetween('date', [$monthStart, $today])
                ->sum('duration_minutes') / 60;

            $totalInvoiced = $invoiceScope(Invoice::where('firm_id', $firmId))->whereNotIn('status', ['cancelled'])->sum('total');
            $outstandingInvoices = $invoiceScope(Invoice::where('firm_id', $firmId))
                ->whereIn('status', ['sent', 'partial'])
                ->sum(DB::raw('GREATEST(0, total - COALESCE((SELECT SUM(amount) FROM payments WHERE payments.invoice_id = invoices.id), 0))'));

            $totalReceived = (float) Payment::where('firm_id', $firmId)
                ->when($visibleMatterIds !== null, fn ($q) => $q->whereHas('invoice', fn ($qq) => $qq->whereIn('matter_id', $visibleMatterIds)))
                ->sum('amount');

            $pendingAmount = (float) $invoiceScope(Invoice::where('firm_id', $firmId))
                ->whereNotIn('status', ['paid', 'cancelled'])
                ->sum(DB::raw('GREATEST(0, total - COALESCE((SELECT SUM(amount) FROM payments WHERE payments.invoice_id = invoices.id), 0))'));

            $trustBase = TrustEntry::where('firm_id', $firmId);
            if ($visibleMatterIds !== null) {
                $trustBase->whereIn('matter_id', $visibleMatterIds);
            }
            $trustReceipts = (clone $trustBase)->where('type', 'receipt')->sum('amount');
            $trustDisbursements = (clone $trustBase)->where('type', 'disbursement')->sum('amount');

            $stats['hours_billed'] = round($hoursBilled, 1);
            $stats['total_invoiced'] = (float) $totalInvoiced;
            $stats['outstanding_invoices'] = $outstandingInvoices;
            $stats['total_received'] = $totalReceived;
            $stats['pending_amount'] = $pendingAmount;
            $stats['trust_balance'] = $trustReceipts - $trustDisbursements;
        }

        return $stats;
    }

    /**
     * Same number the Health check page shows on its Today tab. The scan
     * runs first, as it does when that page opens, so a cleared problem
     * is not still counted here.
     */
    private function healthAttention($user): int
    {
        return Cache::remember('dashboard-health:'.$user->firm_id.':'.$user->id, 60, function () use ($user) {
            if ($user->firm) {
                app(HealthCheckScanner::class)->scan($user->firm);
            }

            return app(HealthCheckVisibility::class)->openCount($user);
        });
    }

    /**
     * Leave out tasks whose matter is closed or archived. The tasks stay
     * on record; they just do not appear in the dashboard counts or lists.
     * A task with no matter is unaffected.
     */
    private function whereMatterIsOpen($query, string $firmId)
    {
        return $query->where(function ($q) use ($firmId) {
            $q->whereNull('matter_id')
                ->orWhereHas('matter', fn ($matter) => $matter
                    ->where('firm_id', $firmId)
                    ->whereNotIn('status', Matter::CLOSED_STATUSES));
        });
    }
}
