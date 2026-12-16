<?php

namespace App\Services\Compliance\Checks;

use App\Models\CalendarEvent;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Task;
use App\Services\Compliance\Finding;
use App\Services\Compliance\KeyDates;
use App\Services\Compliance\UkDate;
use Illuminate\Support\Carbon;

class KeyDateCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $warning = (int) $settings['thresholds']['deadline_warning_days'];
        $today = Carbon::now('Europe/London')->startOfDay();
        $horizon = $today->copy()->addDays($warning);

        $tasks = Task::query()
            ->where('firm_id', $firm->id)
            ->whereNotIn('status', ['done'])
            ->whereNull('completed_at')
            ->whereNotNull('due_date')
            ->where(function ($q) {
                $q->where('title', 'like', '%limitation%')
                    ->orWhere('title', 'like', '%key date%')
                    ->orWhere('title', 'like', 'Deadline%');
            })
            ->get();

        $events = CalendarEvent::query()
            ->where('firm_id', $firm->id)
            ->where(function ($q) {
                $q->where('type', 'deadline')
                    ->orWhere('is_court_date', true)
                    ->orWhere('title', 'like', '%limitation%');
            })
            ->get();

        $matterIds = $tasks->pluck('matter_id')->merge($events->pluck('matter_id'))->filter()->unique()->all();
        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $matterIds)
            ->get()
            ->keyBy('id');

        $findings = [];
        foreach ($tasks as $task) {
            if (! KeyDates::taskTitle($task->title)) {
                continue;
            }
            $finding = $this->finding(
                $matters->get($task->matter_id),
                $task->matter_id,
                Carbon::parse($task->due_date),
                $today,
                $horizon,
                $warning,
                true,
                'key_date:task:'.$task->id,
                $task->title,
            );
            if ($finding) {
                $findings[] = $finding;
            }
        }

        foreach ($events as $event) {
            $finding = $this->finding(
                $matters->get($event->matter_id),
                $event->matter_id,
                Carbon::parse($event->start_at),
                $today,
                $horizon,
                $warning,
                KeyDates::missedStaysOpen($event->title, (string) $event->type),
                'key_date:event:'.$event->id,
                $event->title,
            );
            if ($finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    private function finding(
        ?Matter $matter,
        ?string $matterId,
        Carbon $due,
        Carbon $today,
        Carbon $horizon,
        int $warning,
        bool $missedStays,
        string $fingerprint,
        string $name,
    ): ?Finding {
        if ($matter && ($matter->trashed() || $matter->isClosed())) {
            return null;
        }

        $dueDay = $due->copy()->timezone('Europe/London')->startOfDay();
        if ($dueDay->gt($horizon)) {
            return null;
        }

        $missed = $dueDay->lt($today);
        if ($missed && ! $missedStays && $dueDay->lt($today->copy()->subDays($warning))) {
            return null;
        }

        $when = UkDate::format($dueDay);
        $where = $matter ? 'matter '.$matter->matter_number : 'the firm diary';
        if ($missed) {
            $reason = 'The key date "'.$name.'" on '.$where.' was '.$when.' and has been missed.';
            $title = 'Key date missed';
        } elseif ($dueDay->equalTo($today)) {
            $reason = 'The key date "'.$name.'" on '.$where.' is today ('.$when.').';
            $title = 'Key date today';
        } else {
            $days = (int) $today->diffInDays($dueDay);
            $reason = 'The key date "'.$name.'" on '.$where.' is '.$when.', which is in '.$days.' '.($days === 1 ? 'day' : 'days').'.';
            $title = 'Key date coming up';
        }

        return new Finding(
            checkKey: 'key_date',
            area: 'deadlines',
            severity: 'serious',
            fingerprint: $fingerprint,
            matterId: $matterId,
            title: $title,
            reason: $reason,
            suggestedFix: 'Open the file, confirm the date is still right, and make sure the next step is in the diary before it passes.',
            meta: ['due_on' => $when],
        );
    }
}
