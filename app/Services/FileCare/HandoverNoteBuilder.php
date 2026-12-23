<?php

namespace App\Services\FileCare;

use App\Models\CalendarEvent;
use App\Models\Matter;
use App\Models\MatterHandover;
use App\Models\Note;
use App\Models\Task;
use App\Models\User;
use App\Support\UkDate;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Builds a short handover note from what is already on the file.
 * Rule-based: no external service, same inputs always produce the same note.
 */
class HandoverNoteBuilder
{
    private const ACTIVITY_LABELS = [
        'created' => 'Matter opened',
        'updated' => 'Matter details updated',
        'note_added' => 'Note added',
        'note_updated' => 'Note updated',
        'note_deleted' => 'Note removed',
        'time_logged' => 'Time recorded',
        'expense_added' => 'Disbursement added',
        'expense_updated' => 'Disbursement updated',
        'expense_deleted' => 'Disbursement removed',
        'uploaded' => 'Document filed',
        'deleted' => 'Record removed',
        'assignees_updated' => 'People on the file changed',
        'matter_closed' => 'File closed',
        'file_review_recorded' => 'Supervision review recorded',
        'handover_prepared' => 'Handover note prepared',
    ];

    public function prepare(Matter $matter, ?string $fromUserId, string $toUserId, User $actor): ?MatterHandover
    {
        if ($fromUserId === null || $fromUserId === '' || $fromUserId === $toUserId || $toUserId === '') {
            return null;
        }

        $from = User::where('firm_id', $matter->firm_id)->find($fromUserId);
        $to = User::where('firm_id', $matter->firm_id)->find($toUserId);
        if ($to === null) {
            return null;
        }

        $handover = MatterHandover::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'from_user_id' => $from?->id,
            'to_user_id' => $to->id,
            'prepared_by_id' => $actor->id,
            'body' => $this->summarise($matter, $from, $to),
            'status' => 'pending',
        ]);

        activity()
            ->causedBy($actor)
            ->performedOn($matter)
            ->withProperties([
                'handover_id' => $handover->id,
                'from_user_id' => $from?->id,
                'to_user_id' => $to->id,
            ])
            ->log('handover_prepared');

        return $handover;
    }

    public function summarise(Matter $matter, ?User $from, User $to): string
    {
        $matter->loadMissing(['contacts', 'responsibleUser']);

        $lines = [];
        $lines[] = 'Handover note';
        $lines[] = 'From: '.($from?->full_name ?? 'Previous fee earner');
        $lines[] = 'To: '.$to->full_name;
        $lines[] = 'Prepared: '.UkDate::format(now());
        $lines[] = '';
        $lines[] = 'Matter '.$matter->matter_number.': '.$matter->name;
        $lines[] = 'Status: '.$this->words((string) $matter->status);
        $lines[] = 'Practice area: '.$this->words((string) $matter->practice_area);
        $client = $matter->client_names;
        $lines[] = 'Client: '.($client ?: 'Not recorded');
        if (filled($matter->court) || filled($matter->court_reference)) {
            $lines[] = 'Court: '.trim(($matter->court ?: '').($matter->court_reference ? ' ('.$matter->court_reference.')' : ''));
        }
        $lines[] = '';
        $lines[] = 'What the file is about';
        $lines[] = $this->clip($matter->description, 400) ?: 'No description recorded.';
        $lines[] = '';
        $lines[] = 'Recent notes';
        $lines = array_merge($lines, $this->noteLines($matter));
        $lines[] = '';
        $lines[] = 'Open tasks';
        $lines = array_merge($lines, $this->taskLines($matter));
        $lines[] = '';
        $lines[] = 'Key dates';
        $lines = array_merge($lines, $this->dateLines($matter));
        $lines[] = '';
        $lines[] = 'Recent activity';
        $lines = array_merge($lines, $this->activityLines($matter));

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function noteLines(Matter $matter): array
    {
        $notes = Note::where('matter_id', $matter->id)->latest('logged_at')->limit(5)->get();
        if ($notes->isEmpty()) {
            return ['No notes on the file.'];
        }

        return $notes->map(function (Note $note) {
            return '- '.UkDate::format($note->logged_at ?? $note->created_at).' — '.$this->clip($note->body, 180);
        })->all();
    }

    /**
     * @return list<string>
     */
    private function taskLines(Matter $matter): array
    {
        $tasks = Task::where('matter_id', $matter->id)
            ->whereIn('status', ['todo', 'in_progress'])
            ->whereNull('completed_at')
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->limit(8)
            ->get();

        if ($tasks->isEmpty()) {
            return ['No open tasks.'];
        }

        return $tasks->map(function (Task $task) {
            $due = $task->due_date ? ' (due '.UkDate::format($task->due_date).')' : '';

            return '- '.$task->title.$due;
        })->all();
    }

    /**
     * @return list<string>
     */
    private function dateLines(Matter $matter): array
    {
        $lines = [];
        $deadline = $matter->next_deadline;
        if ($deadline) {
            $lines[] = '- Deadline: '.UkDate::format($deadline).($matter->next_step ? ' — '.$matter->next_step : '');
        }

        $events = CalendarEvent::where('matter_id', $matter->id)
            ->where('start_at', '>=', now()->startOfDay())
            ->orderBy('start_at')
            ->limit(5)
            ->get();

        foreach ($events as $event) {
            $kind = $event->is_court_date || $event->type === 'court_date' ? 'Hearing' : ($event->type === 'deadline' ? 'Deadline' : 'Key date');
            $lines[] = '- '.$kind.': '.UkDate::format($event->start_at).' — '.$event->title;
        }

        return $lines === [] ? ['No key dates recorded.'] : $lines;
    }

    /**
     * @return list<string>
     */
    private function activityLines(Matter $matter): array
    {
        $rows = Activity::query()
            ->where('subject_type', Matter::class)
            ->where('subject_id', $matter->id)
            ->latest()
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return ['No recent activity.'];
        }

        return $rows->map(function (Activity $row) {
            $label = self::ACTIVITY_LABELS[$row->description] ?? $this->words((string) $row->description);

            return '- '.UkDate::format($row->created_at).' — '.$label;
        })->all();
    }

    private function words(string $value): string
    {
        $value = trim(str_replace('_', ' ', $value));

        return $value === '' ? 'Not recorded' : Str::ucfirst($value);
    }

    private function clip(?string $text, int $length): string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) $text) ?? '');
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return mb_substr($text, 0, $length - 1).'…';
    }
}
