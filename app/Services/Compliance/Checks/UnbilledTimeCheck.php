<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Models\TimeEntry;
use App\Services\Compliance\Finding;
use App\Services\Compliance\Money;
use App\Services\Compliance\UkDate;
use Illuminate\Support\Carbon;

class UnbilledTimeCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $days = (int) $settings['thresholds']['unbilled_time_days'];
        $cutoff = Carbon::now('Europe/London')->startOfDay()->subDays($days)->toDateString();

        $rows = TimeEntry::query()
            ->where('firm_id', $firm->id)
            ->where('billable', true)
            ->where('billed', false)
            ->whereNotNull('matter_id')
            ->whereDate('date', '<', $cutoff)
            ->groupBy('matter_id')
            ->selectRaw('matter_id, COUNT(*) as entries, SUM(amount) as total, MIN(date) as oldest')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $rows->pluck('matter_id')->all())
            ->get()
            ->keyBy('id');

        $findings = [];
        foreach ($rows as $row) {
            $matter = $matters->get($row->matter_id);
            if (! $matter || $matter->trashed()) {
                continue;
            }
            $count = (int) $row->entries;
            $oldest = UkDate::format($row->oldest);

            $findings[] = new Finding(
                checkKey: 'unbilled_time',
                area: 'billing',
                severity: 'attention',
                fingerprint: 'unbilled_time:'.$matter->id,
                matterId: $matter->id,
                title: 'Unbilled time is getting old',
                reason: 'Matter '.$matter->matter_number.' has '.$count.' unbilled time '.($count === 1 ? 'entry' : 'entries')
                    .' older than '.$days.' days. The oldest is dated '.$oldest.'.',
                suggestedFix: 'Review the time and raise a bill, or mark it as not billable if it should not be charged.',
                amount: Money::of($row->total),
                meta: ['entries' => $count, 'oldest_on' => $oldest],
            );
        }

        return $findings;
    }
}
