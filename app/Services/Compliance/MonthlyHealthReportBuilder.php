<?php

namespace App\Services\Compliance;

use App\Models\Firm;
use App\Models\HealthAlert;
use App\Models\HealthReport;
use Illuminate\Support\Carbon;

class MonthlyHealthReportBuilder
{
    /** @return array<string, mixed> */
    public function measure(Firm $firm): array
    {
        $alerts = HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->whereIn('status', [HealthAlert::STATUS_OPEN, HealthAlert::STATUS_REVIEWED])
            ->with('matter:id,matter_number,name')
            ->get();

        $start = Carbon::now('Europe/London')->startOfMonth();
        $previous = HealthReport::query()
            ->where('firm_id', $firm->id)
            ->whereDate('period_start', '<', $start->toDateString())
            ->orderByDesc('period_start')
            ->first();

        $scores = [];
        foreach (HealthCheckCatalogue::AREAS as $area => $label) {
            $inArea = $alerts->where('area', $area);
            $serious = $inArea->where('severity', HealthAlert::SEVERITY_SERIOUS)->count();
            $attention = $inArea->where('severity', HealthAlert::SEVERITY_ATTENTION)->count();
            $score = max(0, 100 - ($serious * 25) - ($attention * 10));
            $prev = $previous?->scores[$area]['score'] ?? null;
            $scores[$area] = [
                'label' => $label,
                'score' => $score,
                'serious' => $serious,
                'attention' => $attention,
                'open' => $inArea->count(),
                'previous_score' => $prev,
                'direction' => $this->direction($score, $prev),
            ];
        }

        $top = $alerts
            ->sortBy(fn (HealthAlert $alert) => sprintf(
                '%d-%010d',
                $alert->isSerious() ? 0 : 1,
                $alert->detected_at?->timestamp ?? 0,
            ))
            ->take(3)
            ->map(fn (HealthAlert $alert) => [
                'title' => $alert->title,
                'suggested_fix' => $alert->suggested_fix,
                'area' => HealthCheckCatalogue::areaLabel($alert->area),
                'matter_number' => $alert->matter?->matter_number,
                'matter_name' => $alert->matter?->name,
            ])
            ->values()
            ->all();

        $end = $start->copy()->endOfMonth();

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'period_label' => UkDate::format($start).' to '.UkDate::format($end),
            'scores' => $scores,
            'top_fixes' => $top,
            'open_count' => $alerts->count(),
            'serious_count' => $alerts->where('severity', HealthAlert::SEVERITY_SERIOUS)->count(),
        ];
    }

    public function persist(Firm $firm): HealthReport
    {
        $measured = $this->measure($firm);

        $report = HealthReport::query()->updateOrCreate(
            ['firm_id' => $firm->id, 'period_start' => $measured['period_start']],
            [
                'period_end' => $measured['period_end'],
                'scores' => $measured['scores'],
                'top_fixes' => $measured['top_fixes'],
                'open_count' => $measured['open_count'],
                'serious_count' => $measured['serious_count'],
                'generated_at' => now(),
            ],
        );

        activity()
            ->performedOn($report)
            ->withProperties(['period_start' => $measured['period_start']])
            ->log('health_report_generated');

        return $report;
    }

    private function direction(int $score, mixed $previous): string
    {
        if (! is_numeric($previous)) {
            return 'first';
        }
        if ($score > (int) $previous) {
            return 'better';
        }
        if ($score < (int) $previous) {
            return 'worse';
        }

        return 'unchanged';
    }
}
