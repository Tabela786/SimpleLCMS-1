<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Models\Task;
use App\Services\Compliance\Finding;
use App\Services\Compliance\KeyDates;
use App\Services\Compliance\UkDate;
use Illuminate\Support\Carbon;

class OverdueTaskCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $today = Carbon::now('Europe/London')->startOfDay();
        $tasks = Task::query()
            ->where('firm_id', $firm->id)
            ->whereNotIn('status', ['done'])
            ->whereNull('completed_at')
            ->whereNotNull('due_date')
            ->where('due_date', '<', $today)
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $tasks->pluck('matter_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        $findings = [];
        foreach ($tasks as $task) {
            if (KeyDates::taskTitle($task->title)) {
                continue;
            }
            $matter = $matters->get($task->matter_id);
            if ($matter && ($matter->trashed() || $matter->isClosed())) {
                continue;
            }
            $when = UkDate::format($task->due_date);
            $where = $matter ? ' on matter '.$matter->matter_number : '';

            $findings[] = new Finding(
                checkKey: 'overdue_tasks',
                area: 'deadlines',
                severity: 'attention',
                fingerprint: 'overdue_task:'.$task->id,
                matterId: $task->matter_id,
                title: 'Task overdue',
                reason: 'The task "'.$task->title.'"'.$where.' was due on '.$when.' and is still open.',
                suggestedFix: 'Complete the task, or change the due date if it is no longer needed.',
                meta: ['due_on' => $when],
            );
        }

        return $findings;
    }
}
