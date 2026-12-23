<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Document;
use App\Models\Expense;
use App\Models\FinancialTransaction;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\MatterVisit;
use App\Models\Note;
use App\Models\Payment;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TrustEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection as SupportCollection;
use Spatie\Activitylog\Models\Activity;

/**
 * What changed on a matter since this person last opened it.
 *
 * The list is built from the activity log (and the records that log points
 * at). The first opening records a visit and shows nothing, even when the
 * file already has a history. Money lines are left out unless the user may
 * view finances.
 */
class MatterSinceLastLook
{
    private const LIST_LIMIT = 30;

    /** Hand-written log lines that repeat a model event already counted. */
    private const MANUAL_NOISE = [
        'viewed_closed_matter',
        'assignees_updated',
        'note_added',
        'note_updated',
        'note_deleted',
        'expense_added',
        'expense_updated',
        'expense_deleted',
        'time_logged',
        'checked_out',
        'uploaded',
        'ledger_entry_posted',
        'ledger_entry_reversed',
    ];

    /**
     * @return array{count: int, looked_on: string, items: array<int, array{label: string}>}|null
     */
    public function forVisit(Matter $matter, User $user): ?array
    {
        $visit = MatterVisit::query()
            ->where('user_id', $user->id)
            ->where('matter_id', $matter->id)
            ->first();

        $watermark = (int) (Activity::query()->max('id') ?? 0);
        $summary = null;

        if ($visit !== null) {
            $items = $this->changesSince(
                $matter,
                (int) $visit->last_activity_id,
                $watermark,
                $user->canViewFinances(),
            );

            if ($items !== []) {
                $shown = array_slice($items, 0, self::LIST_LIMIT);
                if (count($items) > self::LIST_LIMIT) {
                    $shown[] = ['label' => 'And '.(count($items) - self::LIST_LIMIT).' more'];
                }

                $summary = [
                    'count' => count($items),
                    'looked_on' => $visit->last_viewed_at
                        ->timezone(config('app.timezone') ?: 'Europe/London')
                        ->format('d.m.Y'),
                    'items' => $shown,
                ];
            }
        }

        MatterVisit::query()->updateOrCreate(
            ['user_id' => $user->id, 'matter_id' => $matter->id],
            [
                'firm_id' => $matter->firm_id,
                'last_viewed_at' => now(),
                'last_activity_id' => $watermark,
            ],
        );

        return $summary;
    }

    /**
     * @return array<int, array{label: string}>
     */
    private function changesSince(Matter $matter, int $afterId, int $watermark, bool $includeMoney): array
    {
        if ($watermark <= $afterId) {
            return [];
        }

        $notes = $this->related(Note::class, 'matter_id', $matter->id);
        $documents = $this->related(Document::class, 'matter_id', $matter->id);
        $tasks = $this->related(Task::class, 'matter_id', $matter->id);
        $timeEntries = $this->related(TimeEntry::class, 'matter_id', $matter->id);
        $expenses = $this->related(Expense::class, 'matter_id', $matter->id);
        $events = $this->related(CalendarEvent::class, 'matter_id', $matter->id);
        $invoices = $this->related(Invoice::class, 'matter_id', $matter->id);
        $trust = $this->related(TrustEntry::class, 'matter_id', $matter->id);
        $ledger = $this->related(FinancialTransaction::class, 'matter_id', $matter->id);
        $payments = $invoices->isEmpty()
            ? new Collection
            : Payment::query()->whereIn('invoice_id', $invoices->modelKeys())->get()->keyBy('id');

        $groups = [
            $this->morph(Note::class) => $notes->modelKeys(),
            $this->morph(Document::class) => $documents->modelKeys(),
            $this->morph(Task::class) => $tasks->modelKeys(),
            $this->morph(TimeEntry::class) => $timeEntries->modelKeys(),
            $this->morph(Expense::class) => $expenses->modelKeys(),
            $this->morph(CalendarEvent::class) => $events->modelKeys(),
            $this->morph(Invoice::class) => $invoices->modelKeys(),
            $this->morph(Payment::class) => $payments->modelKeys(),
            $this->morph(TrustEntry::class) => $trust->modelKeys(),
            $this->morph(FinancialTransaction::class) => $ledger->modelKeys(),
        ];

        $activities = Activity::query()
            ->where('id', '>', $afterId)
            ->where('id', '<=', $watermark)
            ->where(function ($query) use ($matter, $groups) {
                $query->where(function ($query) use ($matter) {
                    $query->where('subject_type', $this->morph(Matter::class))
                        ->where('subject_id', $matter->id);
                });

                foreach ($groups as $type => $ids) {
                    if ($ids === []) {
                        continue;
                    }
                    $query->orWhere(function ($query) use ($type, $ids) {
                        $query->where('subject_type', $type)->whereIn('subject_id', $ids);
                    });
                }
            })
            ->orderByDesc('id')
            ->limit(400)
            ->get();

        $context = [
            'notes' => $notes,
            'documents' => $documents,
            'tasks' => $tasks,
            'timeEntries' => $timeEntries,
            'expenses' => $expenses,
            'events' => $events,
            'invoices' => $invoices,
            'payments' => $payments,
            'trust' => $trust,
            'ledger' => $ledger,
        ];

        $seen = [];
        $items = [];

        foreach ($activities as $activity) {
            foreach ($this->classify($activity, $context) as $line) {
                if (! $includeMoney && $line['category'] === 'money') {
                    continue;
                }
                if (isset($seen[$line['key']])) {
                    continue;
                }
                $seen[$line['key']] = true;
                $items[] = ['label' => $line['label']];
            }
        }

        return $items;
    }

    /**
     * @param  array<string, Collection<string, Model>|SupportCollection<string, Model>>  $context
     * @return array<int, array{key: string, label: string, category: string}>
     */
    private function classify(Activity $activity, array $context): array
    {
        $event = $activity->event;
        $event = $event instanceof \BackedEnum ? $event->value : (string) $event;

        if ($event === '' && in_array((string) $activity->description, self::MANUAL_NOISE, true)) {
            return [];
        }

        $action = in_array($event, ['created', 'updated', 'deleted', 'restored'], true)
            ? $event
            : (string) $activity->description;

        $id = (string) $activity->subject_id;
        $attrs = $this->attributes($activity);

        if ($this->is($activity, Matter::class)) {
            if ($action !== 'updated') {
                return [];
            }
            $lines = [];
            if (array_key_exists('opened_at', $attrs)) {
                $lines[] = $this->line('dates', 'matter-opened-'.$activity->id, 'Opened date changed');
            }
            if (array_key_exists('closed_at', $attrs)) {
                $lines[] = $this->line('dates', 'matter-closed-'.$activity->id, 'Closed date changed');
            }

            return $lines;
        }

        if ($this->is($activity, Note::class) && $action === 'created') {
            $note = $context['notes']->get($id);
            $type = (string) ($attrs['type'] ?? $note?->type ?? 'note');
            $body = (string) ($attrs['body'] ?? $note?->body ?? '');
            if ($type === 'email_log') {
                return [$this->line('emails', 'note-'.$id, $this->labelled('Email logged', $body))];
            }

            return [$this->line('notes', 'note-'.$id, $this->labelled('New note', $body))];
        }

        if ($this->is($activity, Document::class)) {
            $document = $context['documents']->get($id);
            $name = (string) ($attrs['name'] ?? $document?->name ?? '');
            if ($action === 'created') {
                return [$this->line('documents', 'document-'.$id.'-added', $this->labelled('Document added', $name))];
            }
            if ($action === 'deleted') {
                return [$this->line('documents', 'document-'.$id.'-removed', $this->labelled('Document removed', $name))];
            }

            return [];
        }

        if ($this->is($activity, Task::class)) {
            $task = $context['tasks']->get($id);
            $title = (string) ($attrs['title'] ?? $task?->title ?? '');
            $lines = [];
            if ($action === 'created') {
                $lines[] = $this->line('tasks', 'task-'.$id.'-added', $this->labelled('Task added', $title));
            }
            if ($action === 'updated' && $this->taskCompleted($attrs)) {
                $lines[] = $this->line('tasks', 'task-'.$id.'-done', $this->labelled('Task completed', $title !== '' ? $title : (string) ($task?->title ?? '')));
            }
            if ($action === 'updated' && array_key_exists('due_date', $attrs)) {
                $lines[] = $this->line('dates', 'task-'.$id.'-due', $this->labelled('Key date changed', $title !== '' ? $title : (string) ($task?->title ?? '')));
            }

            return $lines;
        }

        if ($this->is($activity, CalendarEvent::class)) {
            $eventModel = $context['events']->get($id);
            $title = (string) ($attrs['title'] ?? $eventModel?->title ?? '');
            $hearing = $eventModel
                ? ((bool) $eventModel->is_court_date || $eventModel->type === 'court_date')
                : (($attrs['is_court_date'] ?? false) || ($attrs['type'] ?? '') === 'court_date');
            if ($action === 'created') {
                $label = $hearing ? 'Hearing date added' : $this->labelled('Key date added', $title);

                return [$this->line('dates', 'event-'.$id.'-added', $label)];
            }
            if ($action === 'deleted') {
                $label = $hearing ? 'Hearing date removed' : $this->labelled('Key date removed', $title);

                return [$this->line('dates', 'event-'.$id.'-removed', $label)];
            }
            if ($action === 'updated' && $this->hasAnyKey($attrs, ['start_at', 'end_at', 'title', 'is_court_date'])) {
                $label = $hearing ? 'Hearing date changed' : $this->labelled('Key date changed', $title);

                return [$this->line('dates', 'event-'.$id.'-changed', $label)];
            }

            return [];
        }

        if ($this->is($activity, TimeEntry::class)) {
            if ($action === 'created') {
                return [$this->line('time', 'time-'.$id.'-added', 'Time entry added')];
            }
            if ($action === 'updated' && $this->hasAnyKey($attrs, ['description', 'duration_minutes', 'date'])) {
                return [$this->line('time', 'time-'.$id.'-updated', 'Time entry updated')];
            }

            return [];
        }

        if ($this->is($activity, Invoice::class) && $activity->description === 'invoice_emailed') {
            $sentTo = $this->clip((string) data_get($activity->properties, 'sent_to', ''));

            return [$this->line('emails', 'invoice-email-'.$activity->id, $sentTo !== '' ? 'Email sent to '.$sentTo : 'Email sent')];
        }

        if ($this->is($activity, Expense::class)) {
            $expense = $context['expenses']->get($id);
            $detail = (string) ($attrs['description'] ?? $expense?->description ?? '');
            if ($action === 'created') {
                return [$this->line('money', 'expense-'.$id.'-added', $this->labelled('Disbursement added', $detail))];
            }
            if ($action === 'updated') {
                return [$this->line('money', 'expense-'.$id.'-updated', $this->labelled('Disbursement updated', $detail !== '' ? $detail : (string) ($expense?->description ?? '')))];
            }
            if ($action === 'deleted') {
                return [$this->line('money', 'expense-'.$id.'-removed', $this->labelled('Disbursement removed', $detail !== '' ? $detail : (string) ($expense?->description ?? '')))];
            }

            return [];
        }

        if ($this->is($activity, Invoice::class) && $action === 'created') {
            $invoice = $context['invoices']->get($id);
            $number = (string) ($attrs['invoice_number'] ?? $invoice?->invoice_number ?? '');

            return [$this->line('money', 'invoice-'.$id, $this->labelled('Invoice created', $number))];
        }

        if ($this->is($activity, Payment::class) || $activity->description === 'payment_recorded') {
            return [$this->line('money', 'payment-'.$id, 'Payment recorded')];
        }

        if ($this->is($activity, TrustEntry::class) && $action === 'created') {
            return [$this->line('money', 'trust-'.$id, 'Client account entry added')];
        }

        if ($this->is($activity, FinancialTransaction::class) && $action === 'created') {
            $row = $context['ledger']->get($id);
            $label = ($row?->transaction_type ?? $attrs['transaction_type'] ?? '') === 'reversal'
                ? 'Ledger entry reversed'
                : 'Ledger entry added';

            return [$this->line('money', 'ledger-'.$id, $label)];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function taskCompleted(array $attrs): bool
    {
        if (($attrs['status'] ?? null) === 'done') {
            return true;
        }

        return array_key_exists('completed_at', $attrs) && $attrs['completed_at'] !== null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @param  array<int, string>  $keys
     */
    private function hasAnyKey(array $attrs, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $attrs)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Activity $activity): array
    {
        $bag = $this->asArray($activity->attribute_changes);
        $attributes = $bag['attributes'] ?? null;
        if (! is_array($attributes) || $attributes === []) {
            $old = $bag['old'] ?? null;

            return is_array($old) ? $old : [];
        }

        return $attributes;
    }

    private function asArray(mixed $value): array
    {
        if ($value instanceof SupportCollection) {
            $value = $value->toArray();
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @return array{key: string, label: string, category: string}
     */
    private function line(string $category, string $key, string $label): array
    {
        return ['category' => $category, 'key' => $key, 'label' => $label];
    }

    private function labelled(string $lead, ?string $detail): string
    {
        $detail = $this->clip($detail);

        return $detail === '' ? $lead : $lead.': '.$detail;
    }

    private function clip(?string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > 80) {
            return rtrim(mb_substr($value, 0, 77)).'…';
        }

        return $value;
    }

    private function is(Activity $activity, string $class): bool
    {
        return ltrim((string) $activity->subject_type, '\\') === ltrim($this->morph($class), '\\');
    }

    private function morph(string $class): string
    {
        return (new $class)->getMorphClass();
    }

    /**
     * @return Collection<string, Model>
     */
    private function related(string $class, string $column, string $id): Collection
    {
        $query = $class::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }

        return $query->where($column, $id)->get()->keyBy('id');
    }
}
