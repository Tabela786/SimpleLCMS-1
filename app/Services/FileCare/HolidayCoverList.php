<?php

namespace App\Services\FileCare;

use App\Models\CalendarEvent;
use App\Models\CoverAssignment;
use App\Models\Matter;
use App\Models\Task;
use App\Models\User;
use App\Support\UkDate;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One list of everything a fee earner must cover between two dates:
 * open tasks, deadlines, hearings and other key dates on their matters.
 */
class HolidayCoverList
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function items(User $feeEarner, Carbon $from, Carbon $to): Collection
    {
        $matterIds = Matter::query()
            ->where('firm_id', $feeEarner->firm_id)
            ->where('responsible_user_id', $feeEarner->id)
            ->pluck('id');

        if ($matterIds->isEmpty()) {
            return collect();
        }

        $tasks = Task::query()
            ->where('firm_id', $feeEarner->firm_id)
            ->whereIn('matter_id', $matterIds)
            ->whereIn('status', ['todo', 'in_progress'])
            ->whereNull('completed_at')
            ->whereBetween('due_date', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->with('matter:id,name,matter_number')
            ->get();

        $events = CalendarEvent::query()
            ->where('firm_id', $feeEarner->firm_id)
            ->whereIn('matter_id', $matterIds)
            ->whereBetween('start_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->with('matter:id,name,matter_number')
            ->get();

        $rows = collect();
        foreach ($tasks as $task) {
            $kind = str_starts_with((string) $task->title, 'Deadline') ? 'Deadline' : 'Open task';
            $rows->push($this->row('task', $task->id, $kind, $task->title, $task->due_date, $task->matter));
        }
        foreach ($events as $event) {
            $kind = ($event->is_court_date || $event->type === 'court_date')
                ? 'Hearing'
                : ($event->type === 'deadline' ? 'Deadline' : 'Key date');
            $rows->push($this->row('calendar_event', $event->id, $kind, $event->title, $event->start_at, $event->matter));
        }

        $covers = CoverAssignment::query()
            ->where('firm_id', $feeEarner->firm_id)
            ->where('fee_earner_id', $feeEarner->id)
            ->whereIn('item_id', $rows->pluck('item_id')->filter()->all())
            ->with('coverUser:id,full_name')
            ->get()
            ->keyBy(fn (CoverAssignment $cover) => $cover->item_type.':'.$cover->item_id);

        return $rows
            ->map(function (array $row) use ($covers) {
                $cover = $covers->get($row['item_type'].':'.$row['item_id']);
                $row['cover_user_id'] = $cover?->cover_user_id;
                $row['cover_name'] = $cover?->coverUser?->full_name;

                return $row;
            })
            ->sortBy('sort_at')
            ->values();
    }

    public function assign(User $actor, User $feeEarner, Carbon $from, Carbon $to, string $itemType, string $itemId, ?string $coverUserId): void
    {
        $match = $this->items($feeEarner, $from, $to)->first(
            fn (array $row) => $row['item_type'] === $itemType && $row['item_id'] === $itemId
        );
        if ($match === null) {
            throw ValidationException::withMessages([
                'item_id' => 'That item is not on this cover list.',
            ]);
        }

        $cover = $this->coverUser($feeEarner, $coverUserId);
        DB::transaction(function () use ($actor, $feeEarner, $from, $to, $match, $cover) {
            $this->store($feeEarner, $from, $to, $match, $cover);
            if ($cover) {
                $this->grantIfAllowed($actor, $match['matter_id'], $cover);
            }
            $this->log($actor, $feeEarner, $match, $cover);
        });
    }

    public function assignAll(User $actor, User $feeEarner, Carbon $from, Carbon $to, ?string $coverUserId): int
    {
        $rows = $this->items($feeEarner, $from, $to);
        $cover = $this->coverUser($feeEarner, $coverUserId);
        $granted = [];

        DB::transaction(function () use ($actor, $feeEarner, $from, $to, $rows, $cover, &$granted) {
            foreach ($rows as $row) {
                $this->store($feeEarner, $from, $to, $row, $cover);
                if ($cover && ! isset($granted[$row['matter_id']])) {
                    $this->grantIfAllowed($actor, $row['matter_id'], $cover);
                    $granted[$row['matter_id']] = true;
                }
                $this->log($actor, $feeEarner, $row, $cover);
            }
        });

        return $rows->count();
    }

    public function canGrantFileAccess(User $actor): bool
    {
        return $actor->isFirmAdmin() || $actor->hasPermissionTo('manage_assignments');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function store(User $feeEarner, Carbon $from, Carbon $to, array $row, ?User $cover): void
    {
        if ($cover === null) {
            CoverAssignment::query()
                ->where('firm_id', $feeEarner->firm_id)
                ->where('fee_earner_id', $feeEarner->id)
                ->where('item_type', $row['item_type'])
                ->where('item_id', $row['item_id'])
                ->delete();

            return;
        }

        CoverAssignment::updateOrCreate(
            [
                'firm_id' => $feeEarner->firm_id,
                'fee_earner_id' => $feeEarner->id,
                'item_type' => $row['item_type'],
                'item_id' => $row['item_id'],
            ],
            [
                'cover_user_id' => $cover->id,
                'matter_id' => $row['matter_id'],
                'period_start' => $from->toDateString(),
                'period_end' => $to->toDateString(),
            ]
        );
    }

    private function grantIfAllowed(User $actor, ?string $matterId, User $cover): void
    {
        if ($matterId === null || ! $this->canGrantFileAccess($actor)) {
            return;
        }

        $matter = Matter::where('firm_id', $actor->firm_id)->find($matterId);
        if ($matter === null) {
            return;
        }

        $before = $matter->assignees()->pluck('users.id')->map(fn ($id) => (string) $id)->all();
        $matter->assignees()->syncWithoutDetaching([$cover->id]);
        if (in_array((string) $cover->id, $before, true)) {
            return;
        }

        activity()
            ->causedBy($actor)
            ->performedOn($matter)
            ->withProperties([
                'added' => [['id' => $cover->id, 'name' => $cover->full_name]],
                'removed' => [],
                'via' => 'holiday_cover',
            ])
            ->log('assignees_updated');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function log(User $actor, User $feeEarner, array $row, ?User $cover): void
    {
        $matter = $row['matter_id']
            ? Matter::where('firm_id', $feeEarner->firm_id)->find($row['matter_id'])
            : null;

        $logger = activity()->causedBy($actor);
        if ($matter) {
            $logger->performedOn($matter);
        }
        $logger->withProperties([
            'fee_earner_id' => $feeEarner->id,
            'matter_id' => $row['matter_id'],
            'item_type' => $row['item_type'],
            'item_id' => $row['item_id'],
            'cover_user_id' => $cover?->id,
        ])->log($cover ? 'cover_assigned' : 'cover_cleared');
    }

    private function coverUser(User $feeEarner, ?string $coverUserId): ?User
    {
        if ($coverUserId === null || $coverUserId === '') {
            return null;
        }

        $cover = User::where('firm_id', $feeEarner->firm_id)->where('is_active', true)->find($coverUserId);
        if ($cover === null) {
            throw ValidationException::withMessages([
                'cover_user_id' => 'Choose a colleague in this firm.',
            ]);
        }

        return $cover;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $type, string $id, string $kind, string $title, mixed $when, ?Matter $matter): array
    {
        return [
            'key' => $type.':'.$id,
            'item_type' => $type,
            'item_id' => $id,
            'kind' => $kind,
            'title' => $title,
            'when' => $when instanceof \DateTimeInterface ? $when->format('Y-m-d H:i:s') : (string) $when,
            'when_label' => UkDate::format($when),
            'sort_at' => $when instanceof \DateTimeInterface ? $when->format('Y-m-d H:i:s') : (string) $when,
            'matter_id' => $matter?->id,
            'matter_name' => $matter?->name,
            'matter_number' => $matter?->matter_number,
        ];
    }
}
