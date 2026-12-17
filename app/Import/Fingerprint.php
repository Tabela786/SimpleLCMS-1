<?php

namespace App\Import;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\Matter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TrustEntry;

/**
 * A stable summary of the fields an import wrote, so a later undo can tell
 * whether anyone has changed the record since.
 */
class Fingerprint
{
    public static function make(array $data): string
    {
        return hash('sha256', json_encode(self::sort($data), JSON_THROW_ON_ERROR));
    }

    public static function contact(Contact $contact): string
    {
        return self::make([
            'reference' => $contact->reference,
            'type' => $contact->type,
            'prefix' => $contact->prefix,
            'first_name' => $contact->first_name,
            'middle_name' => $contact->middle_name,
            'last_name' => $contact->last_name,
            'name' => $contact->name,
            'email' => $contact->email,
            'email_secondary' => $contact->email_secondary,
            'phone' => $contact->phone,
            'phone_secondary' => $contact->phone_secondary,
            'company_number' => $contact->company_number,
            'contact_person_name' => $contact->contact_person_name,
            'contact_person_email' => $contact->contact_person_email,
            'contact_person_phone' => $contact->contact_person_phone,
            'source' => $contact->source,
            'dob' => $contact->dob,
            'address' => $contact->address ?? [],
        ]);
    }

    public static function matter(Matter $matter): string
    {
        return self::make([
            'matter_number' => $matter->matter_number,
            'name' => $matter->name,
            'description' => $matter->description,
            'status' => $matter->status,
            'priority' => $matter->priority,
            'practice_area' => $matter->practice_area,
            'fee_arrangement' => $matter->fee_arrangement,
            'responsible_user_id' => $matter->responsible_user_id,
            'court' => $matter->court,
            'court_reference' => $matter->court_reference,
            'opened_at' => $matter->opened_at?->format('Y-m-d'),
        ]);
    }

    public static function task(Task $task): string
    {
        return self::make([
            'title' => $task->title,
            'description' => $task->description,
            'due_date' => $task->due_date?->format('Y-m-d H:i'),
            'priority' => $task->priority,
            'status' => $task->status,
            'assignee_id' => $task->assignee_id,
            'matter_id' => $task->matter_id,
        ]);
    }

    public static function event(CalendarEvent $event): string
    {
        return self::make([
            'title' => $event->title,
            'type' => $event->type,
            'start_at' => $event->start_at?->format('Y-m-d H:i'),
            'matter_id' => $event->matter_id,
            'is_court_date' => (bool) $event->is_court_date,
        ]);
    }

    public static function time(TimeEntry $entry): string
    {
        return self::make([
            'date' => $entry->date?->format('Y-m-d'),
            'duration_minutes' => (int) $entry->duration_minutes,
            'rate' => number_format((float) $entry->rate, 2, '.', ''),
            'amount' => number_format((float) $entry->amount, 2, '.', ''),
            'description' => $entry->description,
            'activity_type' => $entry->activity_type,
            'billable' => (bool) $entry->billable,
            'user_id' => $entry->user_id,
            'matter_id' => $entry->matter_id,
        ]);
    }

    public static function transaction(FinancialTransaction $transaction): string
    {
        $legs = $transaction->postings
            ->map(fn ($posting) => $posting->account_type.'|'.$posting->entry_type.'|'.number_format((float) $posting->amount, 2, '.', ''))
            ->sort()
            ->values()
            ->all();

        return self::make([
            'date' => $transaction->transaction_date?->format('Y-m-d'),
            'reference' => $transaction->reference,
            'narrative' => $transaction->narrative,
            'type' => $transaction->transaction_type,
            'legs' => $legs,
        ]);
    }

    public static function trust(TrustEntry $entry): string
    {
        return self::make([
            'type' => $entry->type,
            'amount' => number_format((float) $entry->amount, 2, '.', ''),
            'date' => $entry->date?->format('Y-m-d'),
            'description' => $entry->description,
            'reference' => $entry->reference,
            'matter_id' => $entry->matter_id,
        ]);
    }

    private static function sort(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sort($value);
            }
        }
        ksort($data);

        return $data;
    }
}
