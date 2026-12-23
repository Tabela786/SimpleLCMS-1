<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Matter;
use App\Models\Task;
use App\Models\User;
use App\Support\StarterPacks;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class StarterPackService
{
    public function apply(Matter $matter, User $user, string $pack): void
    {
        if (! StarterPacks::isPack($pack)) {
            throw ValidationException::withMessages([
                'starter_pack' => 'Choose Immigration, Employment, Family or Civil Litigation, or skip the starter pack.',
            ]);
        }

        if ($matter->starter_pack) {
            throw ValidationException::withMessages([
                'starter_pack' => 'A starter pack is already on this matter.',
            ]);
        }

        $definition = StarterPacks::all()[$pack];
        $assignee = $matter->responsible_user_id ?: $user->id;
        $today = Carbon::now('Europe/London')->startOfDay();

        foreach ($definition['tasks'] as $item) {
            Task::create([
                'firm_id' => $matter->firm_id,
                'matter_id' => $matter->id,
                'assignee_id' => $assignee,
                'created_by_id' => $user->id,
                'title' => $item['title'],
                'description' => $definition['label'].' starter pack. Change or complete these tasks as the file needs.',
                'due_date' => $today->copy()->addDays($item['days'])->setTime(16, 0),
                'priority' => $item['priority'],
                'status' => 'todo',
            ]);
        }

        foreach ($definition['key_dates'] as $item) {
            $start = $today->copy()->addDays($item['days'])->setTime(9, 0);
            CalendarEvent::create([
                'firm_id' => $matter->firm_id,
                'matter_id' => $matter->id,
                'created_by_id' => $user->id,
                'title' => $item['title'],
                'type' => 'deadline',
                'start_at' => $start,
                'end_at' => $start->copy()->addHour(),
                'is_court_date' => false,
            ]);
        }

        $matter->forceFill(['starter_pack' => $pack])->save();

        activity()
            ->causedBy($user)
            ->performedOn($matter)
            ->withProperties(['starter_pack' => $pack])
            ->log('starter_pack_applied');
    }
}
