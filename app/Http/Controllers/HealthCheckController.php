<?php

namespace App\Http\Controllers;

use App\Models\Firm;
use App\Models\HealthAlert;
use App\Models\HealthReport;
use App\Models\User;
use App\Services\Compliance\HealthCheckPresenter;
use App\Services\Compliance\HealthCheckScanner;
use App\Services\Compliance\HealthCheckSettings;
use App\Services\Compliance\HealthCheckVisibility;
use App\Services\Compliance\MonthlyHealthReportBuilder;
use App\Support\HealthReportPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class HealthCheckController extends Controller
{
    public function __construct(
        private HealthCheckScanner $scanner,
        private HealthCheckSettings $settings,
        private HealthCheckVisibility $visibility,
        private HealthCheckPresenter $presenter,
        private MonthlyHealthReportBuilder $reports,
    ) {}

    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();
        $firm = $this->firmOrAbort($user);
        $this->scanner->scan($firm);

        $period = $request->string('period')->toString();
        if (! in_array($period, ['today', 'week', 'month'], true)) {
            $period = 'today';
        }

        $alerts = $this->openAlerts($firm, $user);
        $filtered = $alerts->filter(fn (HealthAlert $alert) => $this->inPeriod($alert, $period))->values();

        return Inertia::render('Compliance/Index', [
            'period' => $period,
            'alerts' => $filtered->map(fn (HealthAlert $alert) => $this->presenter->present($alert, $user))->values(),
            'counts' => [
                'today' => $alerts->filter(fn (HealthAlert $alert) => $this->inPeriod($alert, 'today'))->count(),
                'week' => $alerts->filter(fn (HealthAlert $alert) => $this->inPeriod($alert, 'week'))->count(),
                'month' => $alerts->filter(fn (HealthAlert $alert) => $this->inPeriod($alert, 'month'))->count(),
            ],
            'canManageSettings' => $user->isFirmAdmin(),
            'canViewReport' => $this->settings->canViewReport($user),
        ]);
    }

    public function review(Request $request, HealthAlert $alert): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->visibility->visible($alert, $user), 404);
        abort_unless($alert->status !== HealthAlert::STATUS_RESOLVED, 422);

        $data = $request->validate([
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $alert->forceFill([
            'status' => HealthAlert::STATUS_REVIEWED,
            'reviewed_at' => now(),
            'reviewed_by' => $user->id,
            'review_note' => $data['note'],
        ])->save();

        activity()
            ->causedBy($user)
            ->performedOn($alert)
            ->withProperties([
                'check_key' => $alert->check_key,
                'matter_id' => $alert->matter_id,
            ])
            ->log('health_alert_reviewed');

        return back()->with('success', 'Marked as reviewed.');
    }

    public function report(Request $request): InertiaResponse
    {
        $user = $request->user();
        $firm = $this->firmForReport($user);

        $this->scanner->scan($firm);
        $live = $this->reports->measure($firm);

        $saved = HealthReport::query()
            ->where('firm_id', $firm->id)
            ->orderByDesc('period_start')
            ->limit(18)
            ->get()
            ->map(fn (HealthReport $report) => [
                'id' => $report->id,
                'period_label' => $report->period_start->format('d.m.Y').' to '.$report->period_end->format('d.m.Y'),
                'generated_on' => $report->generated_at?->timezone('Europe/London')->format('d.m.Y'),
                'open_count' => $report->open_count,
                'serious_count' => $report->serious_count,
                'scores' => $report->scores,
                'top_fixes' => $report->top_fixes,
            ]);

        return Inertia::render('Compliance/Report', [
            'live' => $live,
            'saved' => $saved,
        ]);
    }

    public function livePdf(Request $request): Response
    {
        $user = $request->user();
        $firm = $this->firmForReport($user);

        $this->scanner->scan($firm);
        $live = $this->reports->measure($firm);

        return response(HealthReportPdf::output($firm, $live), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="compliance-report.pdf"',
        ]);
    }

    public function download(Request $request, HealthReport $report): Response
    {
        $user = $request->user();
        $this->firmForReport($user);
        abort_unless((string) $report->firm_id === (string) $user->firm_id, 404);

        $payload = [
            'period_start' => $report->period_start->toDateString(),
            'period_end' => $report->period_end->toDateString(),
            'period_label' => $report->period_start->format('d.m.Y').' to '.$report->period_end->format('d.m.Y'),
            'scores' => $report->scores,
            'top_fixes' => $report->top_fixes,
            'open_count' => $report->open_count,
            'serious_count' => $report->serious_count,
        ];

        return response(HealthReportPdf::output($user->firm, $payload), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="compliance-report-'.$report->period_start->format('Y-m').'.pdf"',
        ]);
    }

    private function firmOrAbort(User $user): Firm
    {
        abort_unless($user->is_active && $user->firm_id && $user->firm, 403);
        abort_unless($this->canOpen($user), 403);

        return $user->firm;
    }

    private function firmForReport(User $user): Firm
    {
        abort_unless($user->is_active && $user->firm_id && $user->firm, 403);
        abort_unless($this->settings->canViewReport($user), 403);

        return $user->firm;
    }

    private function canOpen(User $user): bool
    {
        if ($user->isFirmAdmin()) {
            return true;
        }

        foreach (['view_matters', 'view_tasks', 'view_calendar', 'view_finances'] as $permission) {
            if ($user->hasPermissionTo($permission)) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, HealthAlert> */
    private function openAlerts(Firm $firm, User $user)
    {
        return HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->whereIn('status', [HealthAlert::STATUS_OPEN, HealthAlert::STATUS_REVIEWED])
            ->with(['matter.assignees'])
            ->get()
            ->filter(fn (HealthAlert $alert) => $this->visibility->visible($alert, $user))
            ->sortBy(fn (HealthAlert $alert) => sprintf('%d-%010d', $alert->isSerious() ? 0 : 1, $alert->detected_at?->timestamp ?? 0))
            ->values();
    }

    private function inPeriod(HealthAlert $alert, string $period): bool
    {
        $detected = $alert->detected_at->copy()->timezone('Europe/London');
        $today = Carbon::now('Europe/London')->startOfDay();

        return match ($period) {
            'today' => $alert->isSerious() || $detected->gte($today->copy()->subDay()),
            'week' => $detected->gte($today->copy()->startOfWeek(Carbon::MONDAY)),
            'month' => $detected->gte($today->copy()->startOfMonth()),
            default => false,
        };
    }
}
