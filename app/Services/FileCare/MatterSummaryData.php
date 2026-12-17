<?php

namespace App\Services\FileCare;

use App\Models\CalendarEvent;
use App\Models\Matter;
use App\Models\Task;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Support\UkDate;

/**
 * Facts for the one-page matter summary. Money is omitted unless the
 * reader is allowed to see finances.
 */
class MatterSummaryData
{
    /**
     * @return array<string, mixed>
     */
    public function for(Matter $matter, User $reader): array
    {
        $matter->loadMissing(['contacts', 'responsibleUser', 'originatingUser', 'firm']);
        $includeMoney = $reader->canSeeMatterMoney($matter);

        $contacts = $matter->contacts;
        $clients = $contacts->filter(fn ($contact) => in_array($contact->pivot?->role, Matter::CLIENT_CONTACT_ROLES, true))->values();
        $others = $contacts->reject(fn ($contact) => in_array($contact->pivot?->role, Matter::CLIENT_CONTACT_ROLES, true))->values();
        if ($clients->isEmpty() && $contacts->isNotEmpty()) {
            $clients = collect([$contacts->first()]);
            $others = $contacts->slice(1)->values();
        }

        $tasks = Task::query()
            ->where('matter_id', $matter->id)
            ->whereIn('status', ['todo', 'in_progress'])
            ->whereNull('completed_at')
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->get();

        $events = CalendarEvent::query()
            ->where('matter_id', $matter->id)
            ->where('start_at', '>=', now()->startOfDay())
            ->orderBy('start_at')
            ->limit(6)
            ->get();

        $closure = $matter->isClosed()
            ? $matter->closures()->latest('closed_at')->first()
            : null;

        $money = null;
        if ($includeMoney) {
            $ledger = new LedgerService($matter->firm_id, $reader->id);
            $money = [
                'client_ledger' => '£'.number_format((float) $ledger->clientBalance($matter->id), 2),
                'office_ledger' => '£'.number_format((float) $ledger->officeBalance($matter->id), 2),
                'unbilled_time' => '£'.number_format((float) $matter->unbilled_time_value, 2),
            ];
        }

        return [
            'firm_name' => $matter->firm?->name,
            'prepared_on' => UkDate::format(now()),
            'matter_number' => $matter->matter_number,
            'name' => $matter->name,
            'status' => ucfirst(str_replace('_', ' ', (string) $matter->status)),
            'practice_area' => ucfirst(str_replace('_', ' ', (string) $matter->practice_area)),
            'fee_arrangement' => ucfirst(str_replace('_', ' ', (string) $matter->fee_arrangement)),
            'court' => $matter->court,
            'court_reference' => $matter->court_reference,
            'opened_on' => UkDate::format($matter->opened_at),
            'fee_earner' => $matter->responsibleUser?->full_name ?? 'Not set',
            'originator' => $matter->originatingUser?->full_name,
            'description' => $this->clip($matter->description, 500),
            'clients' => $clients->map(fn ($contact) => [
                'name' => $contact->full_name ?: $contact->name,
                'role' => $this->role($contact->pivot?->role),
            ])->all(),
            'other_parties' => $others->map(fn ($contact) => [
                'name' => $contact->full_name ?: $contact->name,
                'role' => $this->role($contact->pivot?->role),
            ])->all(),
            'deadline' => $matter->next_deadline ? UkDate::format($matter->next_deadline) : null,
            'next_step' => $matter->next_step,
            'dates' => $events->map(fn (CalendarEvent $event) => [
                'kind' => ($event->is_court_date || $event->type === 'court_date') ? 'Hearing' : ($event->type === 'deadline' ? 'Deadline' : 'Key date'),
                'when' => UkDate::format($event->start_at),
                'title' => $event->title,
            ])->all(),
            'retention_until' => $closure ? UkDate::format($closure->retention_until) : null,
            'tasks' => $tasks->take(6)->map(fn (Task $task) => [
                'title' => $task->title,
                'due' => $task->due_date ? UkDate::format($task->due_date) : null,
            ])->all(),
            'tasks_more' => max(0, $tasks->count() - 6),
            'money' => $money,
        ];
    }

    private function role(?string $role): string
    {
        $role = trim(str_replace('_', ' ', (string) $role));

        return $role === '' ? 'Contact' : ucfirst($role);
    }

    private function clip(?string $text, int $length): string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) $text) ?? '');
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return mb_substr($text, 0, $length - 1).'…';
    }
}
