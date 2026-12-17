<?php

namespace App\Import;

use App\Exceptions\SraComplianceException;
use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\Firm;
use App\Models\ImportBatch;
use App\Models\ImportBatchRecord;
use App\Models\ImportIdentity;
use App\Models\ImportRowResult;
use App\Models\Matter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Checks a file or a list of records, and (unless this is a test run) saves
 * the rows that are valid. The same rules are used for spreadsheets and the API.
 */
class Engine
{
    /** @var array<int, array<string, mixed>> */
    private array $buffer = [];

    private int $previews = 0;

    private int $problems = 0;

    private bool $keepAll = false;

    public function run(ImportBatch $batch, string $mode, ?array $rows = null): void
    {
        app(TenantContext::class)->set($batch->firm_id);
        $this->buffer = [];
        $this->previews = 0;
        $this->problems = 0;
        $this->keepAll = $batch->source === 'api';

        $batch->rowResults()->delete();
        $batch->forceFill([
            'status' => $mode === 'import' ? 'importing' : 'validating',
            'dry_run' => $mode === 'dry_run',
            'processed_rows' => 0,
            'created_count' => 0,
            'updated_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'failure_reason' => null,
            'started_at' => now(),
            'completed_at' => null,
        ])->save();

        if ($batch->source === 'spreadsheet') {
            $missing = Schema::missingMappings($batch->type, $batch->column_map ?? []);
            if ($missing !== []) {
                $batch->forceFill([
                    'status' => 'failed',
                    'failure_reason' => 'Map a column for '.implode(', ', $missing).' before continuing.',
                    'completed_at' => now(),
                ])->save();

                return;
            }
        }

        $seen = [];
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'processed' => 0];
        $chunk = max(1, (int) config('import.chunk_size'));

        $consume = function (int $line, array $raw) use ($batch, $mode, &$seen, &$counts): void {
            $parsed = $this->parse($batch, $raw);
            $result = $this->plan($batch, $line, $parsed, $seen);
            if ($mode === 'import' && in_array($result['status'], ['created', 'updated'], true)) {
                try {
                    $result = DB::transaction(fn () => $this->apply($batch, $result));
                } catch (SraComplianceException $e) {
                    $result = $this->fail($line, $e->getMessage());
                } catch (\Throwable $e) {
                    report($e);
                    $result = $this->fail($line, 'this row could not be saved. Check the values and try again.');
                }
            }
            $counts[$result['status']]++;
            $counts['processed']++;
            $this->remember($batch, $result);
            if ($mode === 'import') {
                foreach ($result['records'] as $record) {
                    ImportBatchRecord::create([
                        'import_batch_id' => $batch->id,
                        'firm_id' => $batch->firm_id,
                        'record_type' => $record['type'],
                        'record_id' => $record['id'],
                        'fingerprint' => $record['fingerprint'],
                    ]);
                }
            }
        };

        if ($rows !== null) {
            $batch->forceFill(['total_rows' => count($rows)])->save();
            $pending = [];
            $line = 0;
            foreach ($rows as $row) {
                $line++;
                $pending[] = [$line, is_array($row) ? $row : []];
                if (count($pending) >= $chunk) {
                    $this->flushChunk($batch, $pending, $consume, $counts);
                    $pending = [];
                }
            }
            if ($pending !== []) {
                $this->flushChunk($batch, $pending, $consume, $counts);
            }
        } else {
            $path = Storage::disk('local')->path((string) $batch->stored_path);
            if ($batch->stored_path === null || ! is_file($path)) {
                $batch->forceFill([
                    'status' => 'failed',
                    'failure_reason' => 'The uploaded file is no longer available. Upload it again.',
                    'completed_at' => now(),
                ])->save();

                return;
            }
            $batch->forceFill(['total_rows' => $this->countDataRows($path)])->save();
            $pending = [];
            $headerSeen = false;
            foreach (Spreadsheet::rows($path) as $number => $values) {
                if (Spreadsheet::isEmpty($values) || Spreadsheet::isNote($values)) {
                    continue;
                }
                if (! $headerSeen) {
                    $headerSeen = true;

                    continue;
                }
                $pending[] = [$number, $values];
                if (count($pending) >= $chunk) {
                    $this->flushChunk($batch, $pending, $consume, $counts);
                    $pending = [];
                }
            }
            if ($pending !== []) {
                $this->flushChunk($batch, $pending, $consume, $counts);
            }
        }

        $this->flushBuffer();
        $user = User::find($batch->user_id);
        $batch->forceFill([
            'status' => $mode === 'validate' ? 'validated' : 'completed',
            'processed_rows' => $counts['processed'],
            'created_count' => $counts['created'],
            'updated_count' => $counts['updated'],
            'skipped_count' => $counts['skipped'],
            'failed_count' => $counts['failed'],
            'completed_at' => now(),
        ])->save();

        if ($mode !== 'validate' && $user) {
            $verb = $mode === 'dry_run' ? 'Ran a test import' : 'Completed a data import';
            activity('import')
                ->causedBy($user)
                ->performedOn($batch)
                ->withProperties([
                    'type' => $batch->type,
                    'file' => $batch->original_filename,
                    'dry_run' => $mode === 'dry_run',
                    'created' => $counts['created'],
                    'updated' => $counts['updated'],
                    'skipped' => $counts['skipped'],
                    'failed' => $counts['failed'],
                ])
                ->log($verb);
        }
    }

    private function countDataRows(string $path): int
    {
        $count = 0;
        $headerSeen = false;
        foreach (Spreadsheet::rows($path) as $values) {
            if (Spreadsheet::isEmpty($values) || Spreadsheet::isNote($values)) {
                continue;
            }
            if (! $headerSeen) {
                $headerSeen = true;

                continue;
            }
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<int, array{0: int, 1: array<mixed>}>  $pending
     * @param  callable(int, array<mixed>): void  $consume
     * @param  array<string, int>  $counts
     */
    private function flushChunk(ImportBatch $batch, array $pending, callable $consume, array &$counts): void
    {
        foreach ($pending as [$line, $raw]) {
            $consume($line, $raw);
        }
        $this->flushBuffer();
        $batch->forceFill([
            'processed_rows' => $counts['processed'],
            'created_count' => $counts['created'],
            'updated_count' => $counts['updated'],
            'skipped_count' => $counts['skipped'],
            'failed_count' => $counts['failed'],
        ])->save();
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, ?string>
     */
    private function parse(ImportBatch $batch, array $raw): array
    {
        $fields = Schema::fields($batch->type);
        $out = array_fill_keys(array_keys($fields), null);

        if ($batch->source === 'api') {
            foreach ($fields as $key => $field) {
                if (! array_key_exists($key, $raw)) {
                    continue;
                }
                $out[$key] = $this->cellString($raw[$key], $field['kind']);
            }

            return $out;
        }

        $headers = $batch->headers ?? [];
        $map = $batch->column_map ?? [];
        foreach ($headers as $index => $header) {
            $field = $map[$header] ?? 'ignore';
            if (! is_string($field) || $field === 'ignore' || ! array_key_exists($field, $out)) {
                continue;
            }
            $out[$field] = $this->cellString($raw[$index] ?? null, $fields[$field]['kind']);
        }

        return $out;
    }

    private function cellString(mixed $value, string $kind): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $kind === 'time' ? $value->format('H:i') : $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
            if ($kind === 'date') {
                $date = Dates::fromExcelSerial($number);
                if ($date) {
                    return $date->format('Y-m-d H:i:s');
                }
            }
            if ($kind === 'time' && $number >= 0 && $number < 1) {
                $seconds = (int) round($number * 86400);

                return sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
            }
            if (is_float($value) && floor($value) != $value) {
                return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
            }

            return (string) (int) $value;
        }

        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function plan(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        return match ($batch->type) {
            'contacts' => $this->planContact($batch, $line, $row, $seen),
            'matters' => $this->planMatter($batch, $line, $row, $seen),
            'tasks' => $this->planTask($batch, $line, $row, $seen),
            'time_entries' => $this->planTime($batch, $line, $row, $seen),
            'opening_balances' => $this->planOpening($batch, $line, $row, $seen),
            default => $this->fail($line, 'this import type is not recognised.'),
        };
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function apply(ImportBatch $batch, array $result): array
    {
        $result['records'] = match ($batch->type) {
            'contacts' => $this->applyContact($batch, $result),
            'matters' => $this->applyMatter($batch, $result),
            'tasks' => $this->applyTask($batch, $result),
            'time_entries' => $this->applyTime($batch, $result),
            'opening_balances' => $this->applyOpening($batch, $result),
            default => [],
        };

        return $result;
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function planContact(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        $reference = $this->limit($row['reference'], 100);
        $email = $row['email'] !== null ? strtolower($row['email']) : null;
        if ($reference === null && $email === null) {
            return $this->fail($line, 'each client needs a reference or an email address.');
        }
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail($line, 'the email address '.$row['email'].' is not valid.');
        }
        if ($row['email_secondary'] !== null && ! filter_var($row['email_secondary'], FILTER_VALIDATE_EMAIL)) {
            return $this->fail($line, 'the secondary email address is not valid.');
        }
        if ($row['contact_person_email'] !== null && ! filter_var($row['contact_person_email'], FILTER_VALIDATE_EMAIL)) {
            return $this->fail($line, 'the contact person email address is not valid.');
        }
        $type = $this->contactType($row['type']);
        if ($type === null) {
            return $this->fail($line, 'type must be individual or company.');
        }
        if ($type === 'company' && $row['company_name'] === null) {
            return $this->fail($line, 'a company needs a company name.');
        }
        if ($type !== 'company' && $row['first_name'] === null && $row['last_name'] === null) {
            return $this->fail($line, 'an individual needs a first name or a last name.');
        }
        if ($row['date_of_birth'] !== null && Dates::parse($row['date_of_birth']) === null) {
            return $this->fail($line, 'date of birth must be a date like 16.12.2026.');
        }
        if ($clash = $this->clash($seen, $line, array_filter([
            $reference ? 'contact:reference:'.strtolower($reference) : null,
            $email ? 'contact:email:'.$email : null,
        ]))) {
            return $clash;
        }

        $existing = $this->findContact($batch->firm_id, $reference, $email);
        if (is_string($existing)) {
            return $this->fail($line, $existing);
        }

        $this->markSeen($seen, $line, array_filter([
            $reference ? 'contact:reference:'.strtolower($reference) : null,
            $email ? 'contact:email:'.$email : null,
        ]));

        $row['reference'] = $reference;
        $payload = $this->contactPayload($row, $type);
        $label = $payload['name'].($reference ? ' ('.$reference.')' : '');
        if ($existing) {
            if ($existing->trashed() && $batch->duplicate_mode !== 'update') {
                return $this->skip($line, 'client '.$this->who($reference, $email).' matches a client that was previously removed, so this row was skipped.');
            }
            if ($batch->duplicate_mode !== 'update') {
                return $this->skip($line, 'client '.$this->who($reference, $email).' already exists, so this row was skipped.');
            }

            return $this->ok('updated', $line, $label.' would be updated.', ['id' => $existing->id, 'payload' => $payload]);
        }

        return $this->ok('created', $line, $label, ['payload' => $payload]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{type: string, id: string, fingerprint: string}>
     */
    private function applyContact(ImportBatch $batch, array $result): array
    {
        $payload = $result['work']['payload'];
        if (isset($result['work']['id'])) {
            $contact = Contact::withTrashed()->where('firm_id', $batch->firm_id)->findOrFail($result['work']['id']);
            if ($contact->trashed()) {
                $contact->restore();
            }
            if (isset($payload['address'])) {
                $payload['address'] = array_merge($contact->address ?? [], $payload['address']);
            }
            $contact->fill($payload)->save();
            if (! empty($payload['reference'])) {
                $this->rememberIdentity($batch->firm_id, 'contact', $payload['reference'], 'contact', $contact->id);
            }

            return [];
        }

        $contact = new Contact($payload);
        $contact->firm_id = $batch->firm_id;
        $contact->save();
        if ($contact->reference) {
            $this->rememberIdentity($batch->firm_id, 'contact', $contact->reference, 'contact', $contact->id);
        }

        return [['type' => 'contact', 'id' => $contact->id, 'fingerprint' => Fingerprint::contact($contact->fresh())]];
    }

    /**
     * @param  array<string, ?string>  $row
     * @return array<string, mixed>
     */
    private function contactPayload(array $row, string $type): array
    {
        $payload = ['type' => $type];
        foreach (['prefix', 'first_name', 'middle_name', 'last_name', 'email', 'email_secondary', 'phone', 'phone_secondary', 'company_number', 'contact_person_name', 'contact_person_email', 'contact_person_phone', 'source', 'reference'] as $key) {
            if ($row[$key] !== null) {
                $payload[$key] = $key === 'email' ? strtolower($row[$key]) : $row[$key];
            }
        }
        if ($type === 'company') {
            $payload['name'] = (string) $row['company_name'];
        } else {
            $payload['name'] = trim(implode(' ', array_filter([
                $row['prefix'], $row['first_name'], $row['middle_name'], $row['last_name'],
            ])));
        }
        if ($row['date_of_birth'] !== null) {
            $payload['dob'] = Dates::parse($row['date_of_birth'])?->toDateString();
        }
        $address = array_filter([
            'line1' => $row['address_line1'],
            'line2' => $row['address_line2'],
            'city' => $row['city'],
            'county' => $row['county'],
            'postcode' => $row['postcode'],
            'country' => $row['country'],
        ], fn ($value) => $value !== null && $value !== '');
        if ($address !== []) {
            $payload['address'] = $address;
        }

        return $payload;
    }

    private function findContact(string $firmId, ?string $reference, ?string $email): Contact|string|null
    {
        $byRef = $reference
            ? Contact::withTrashed()->where('firm_id', $firmId)->whereRaw('LOWER(reference) = ?', [strtolower($reference)])->first()
            : null;
        $byEmail = null;
        if ($email) {
            $matches = Contact::withTrashed()->where('firm_id', $firmId)->whereRaw('LOWER(email) = ?', [strtolower($email)])->limit(2)->get();
            if ($matches->count() > 1 && $byRef === null) {
                return 'email '.$email.' matches more than one client. Use the client reference instead.';
            }
            $byEmail = $matches->first();
        }
        if ($byRef && $byEmail && $byRef->id !== $byEmail->id) {
            return 'reference '.$reference.' and email '.$email.' belong to different clients.';
        }

        return $byRef ?? $byEmail;
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function planMatter(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        $reference = $this->limit($row['reference'], 100);
        if ($reference === null) {
            return $this->fail($line, 'a matter reference is required.');
        }
        if ($row['name'] === null) {
            return $this->fail($line, 'a matter name is required.');
        }
        if (mb_strlen($row['name']) > 255) {
            return $this->fail($line, 'the matter name is too long.');
        }
        if ($row['client_reference'] === null) {
            return $this->fail($line, 'a client reference is required.');
        }
        $practice = $this->practice($row['matter_type']);
        if ($practice === null) {
            return $this->fail($line, 'matter type '.$this->show($row['matter_type']).' is not recognised.');
        }
        $status = $row['status'] === null ? 'open' : $this->matterStatus($row['status']);
        if ($status === null) {
            return $this->fail($line, 'status '.$this->show($row['status']).' is not recognised.');
        }
        $opened = Dates::parse($row['open_date']);
        if ($opened === null) {
            return $this->fail($line, 'open date must be a date like 01.03.2026.');
        }
        $deadline = null;
        if ($row['deadline'] !== null) {
            $deadline = Dates::parse($row['deadline']);
            if ($deadline === null) {
                return $this->fail($line, 'deadline must be a date like 15.04.2026.');
            }
        }
        $fee = $row['fee_arrangement'] === null ? 'hourly_rate' : $this->feeArrangement($row['fee_arrangement']);
        if ($fee === null) {
            return $this->fail($line, 'fee arrangement '.$this->show($row['fee_arrangement']).' is not recognised.');
        }
        $priority = $row['priority'] === null ? 'medium' : $this->choice($row['priority'], ['low', 'medium', 'high']);
        if ($priority === null) {
            return $this->fail($line, 'priority must be low, medium or high.');
        }
        $earner = $this->firmUser($batch->firm_id, (string) $row['fee_earner_email']);
        if ($earner === null) {
            return $this->fail($line, 'fee earner '.$this->show($row['fee_earner_email']).' was not found in your firm.');
        }
        $client = Contact::where('firm_id', $batch->firm_id)->whereRaw('LOWER(reference) = ?', [strtolower((string) $row['client_reference'])])->first();
        if ($client === null) {
            return $this->fail($line, 'client reference '.$row['client_reference'].' not found. Import clients first.');
        }
        if ($clash = $this->clash($seen, $line, ['matter:'.strtolower($reference)])) {
            return $clash;
        }
        $this->markSeen($seen, $line, ['matter:'.strtolower($reference)]);

        $existing = Matter::withTrashed()->where('firm_id', $batch->firm_id)->whereRaw('LOWER(matter_number) = ?', [strtolower($reference)])->first();
        $work = [
            'reference' => $reference,
            'name' => $row['name'],
            'description' => $row['description'],
            'status' => $status,
            'priority' => $priority,
            'practice' => $practice,
            'fee' => $fee,
            'user_id' => $earner->id,
            'client_id' => $client->id,
            'opened' => $opened->toDateString(),
            'deadline' => $deadline?->toDateString(),
            'court' => $row['court'],
            'court_reference' => $row['court_reference'],
            'status_given' => $row['status'] !== null,
            'priority_given' => $row['priority'] !== null,
            'fee_given' => $row['fee_arrangement'] !== null,
        ];
        $summary = $row['name'].' ('.$reference.')';
        if ($existing) {
            if ($batch->duplicate_mode !== 'update') {
                return $this->skip($line, 'matter reference '.$reference.' already exists, so this row was skipped.');
            }
            $work['id'] = $existing->id;

            return $this->ok('updated', $line, $summary.' would be updated.', $work);
        }

        return $this->ok('created', $line, $summary, $work);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{type: string, id: string, fingerprint: string}>
     */
    private function applyMatter(ImportBatch $batch, array $result): array
    {
        $work = $result['work'];
        $creating = ! isset($work['id']);
        $matter = $creating
            ? new Matter(['firm_id' => $batch->firm_id, 'matter_number' => $work['reference']])
            : Matter::withTrashed()->where('firm_id', $batch->firm_id)->findOrFail($work['id']);
        if (! $creating && $matter->trashed()) {
            $matter->restore();
        }
        $matter->name = $work['name'];
        if ($work['description'] !== null) {
            $matter->description = $work['description'];
        }
        if ($creating || $work['status_given']) {
            $matter->status = $work['status'];
            $matter->closed_at = in_array($work['status'], Matter::CLOSED_STATUSES, true) ? ($matter->closed_at ?? now()) : null;
        }
        if ($creating || $work['priority_given']) {
            $matter->priority = $work['priority'];
        }
        $matter->practice_area = $work['practice'];
        if ($creating || $work['fee_given']) {
            $matter->fee_arrangement = $work['fee'];
        }
        $matter->responsible_user_id = $work['user_id'];
        if ($creating) {
            $matter->opened_at = Carbon::parse($work['opened'])->startOfDay();
        } else {
            $matter->opened_at = Carbon::parse($work['opened'])->startOfDay();
        }
        if ($work['court'] !== null) {
            $matter->court = $work['court'];
        }
        if ($work['court_reference'] !== null) {
            $matter->court_reference = $work['court_reference'];
        }
        if ($work['deadline']) {
            $matter->deadline = $work['deadline'];
        }
        $matter->firm_id = $batch->firm_id;
        $matter->save();
        $matter->assignees()->syncWithoutDetaching([$work['user_id']]);
        if (! $matter->contacts()->where('contacts.id', $work['client_id'])->exists()) {
            $matter->contacts()->attach($work['client_id'], ['role' => 'client']);
        }
        $this->rememberIdentity($batch->firm_id, 'matter', $matter->matter_number, 'matter', $matter->id);

        $records = [];
        if ($creating) {
            $records[] = ['type' => 'matter', 'id' => $matter->id, 'fingerprint' => Fingerprint::matter($matter->fresh())];
        }
        if ($work['deadline']) {
            $due = Carbon::parse($work['deadline'])->setTime(16, 0);
            $title = 'Deadline — '.$matter->name;
            $task = $matter->tasks()->where('title', $title)->first();
            if ($task && ! $creating) {
                if ($batch->duplicate_mode === 'update') {
                    $task->due_date = $due;
                    $task->save();
                }
            } elseif ($task === null) {
                $task = Task::create([
                    'firm_id' => $batch->firm_id,
                    'matter_id' => $matter->id,
                    'created_by_id' => $batch->user_id,
                    'title' => $title,
                    'priority' => 'high',
                    'status' => 'todo',
                    'due_date' => $due,
                ]);
                $records[] = ['type' => 'task', 'id' => $task->id, 'fingerprint' => Fingerprint::task($task)];
            }
        }

        return $records;
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function planTask(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        $kind = $this->taskKind($row['kind']);
        if ($kind === null) {
            return $this->fail($line, 'kind must be task or key_date.');
        }
        if ($row['title'] === null) {
            return $this->fail($line, 'a title is required.');
        }
        $matter = $this->findMatter($batch->firm_id, $row['matter_reference']);
        if ($matter === null) {
            return $this->fail($line, 'matter reference '.$this->show($row['matter_reference']).' not found.');
        }
        $date = null;
        if ($row['date'] !== null) {
            $date = Dates::parse($row['date']);
            if ($date === null) {
                return $this->fail($line, 'the date must be written like 16.12.2026.');
            }
        }
        if ($kind === 'key_date' && $date === null) {
            return $this->fail($line, 'a key date needs a date.');
        }
        $time = null;
        if ($row['time'] !== null) {
            $time = Dates::time($row['time']);
            if ($time === null) {
                return $this->fail($line, 'the time must be written like 16:00.');
            }
        }
        $assignee = null;
        if ($row['assignee_email'] !== null) {
            $assignee = $this->firmUser($batch->firm_id, $row['assignee_email']);
            if ($assignee === null) {
                return $this->fail($line, 'assignee '.$row['assignee_email'].' was not found in your firm.');
            }
        }
        $reference = $this->limit($row['reference'], 100);
        $seenKey = $reference
            ? $kind.':ref:'.strtolower($reference)
            : $kind.':'.$matter->id.':'.strtolower($row['title']).':'.($date?->toDateString() ?? '');
        if ($clash = $this->clash($seen, $line, [$seenKey])) {
            return $clash;
        }

        $existing = null;
        if ($reference) {
            $identity = $this->identity($batch->firm_id, $kind, $reference);
            if ($identity) {
                $existing = $kind === 'task'
                    ? Task::withTrashed()->where('firm_id', $batch->firm_id)->find($identity->record_id)
                    : CalendarEvent::withTrashed()->where('firm_id', $batch->firm_id)->find($identity->record_id);
            }
        }
        if ($existing === null && $kind === 'task') {
            $existing = Task::where('firm_id', $batch->firm_id)->where('matter_id', $matter->id)->where('title', $row['title'])
                ->when($date, fn ($q) => $q->whereDate('due_date', $date->toDateString()), fn ($q) => $q->whereNull('due_date'))
                ->first();
        }
        if ($existing === null && $kind === 'key_date') {
            $existing = CalendarEvent::where('firm_id', $batch->firm_id)->where('matter_id', $matter->id)->where('title', $row['title'])
                ->whereDate('start_at', $date->toDateString())
                ->first();
        }

        $priority = $row['priority'] === null ? 'medium' : $this->choice($row['priority'], ['low', 'medium', 'high']);
        if ($kind === 'task' && $priority === null) {
            return $this->fail($line, 'priority must be low, medium or high.');
        }
        $status = $row['status'] === null ? 'todo' : $this->taskStatus($row['status']);
        if ($kind === 'task' && $status === null) {
            return $this->fail($line, 'status must be todo, in progress, review or done.');
        }
        $keyType = 'deadline';
        if ($kind === 'key_date') {
            $keyType = $row['key_date_type'] === null ? 'deadline' : $this->keyDateType($row['key_date_type']);
            if ($keyType === null) {
                return $this->fail($line, 'key date type '.$this->show($row['key_date_type']).' is not recognised.');
            }
        }

        $this->markSeen($seen, $line, [$seenKey]);
        $work = [
            'kind' => $kind,
            'reference' => $reference,
            'matter_id' => $matter->id,
            'title' => $row['title'],
            'description' => $row['description'],
            'date' => $date?->toDateString(),
            'time' => $time ?? ($kind === 'key_date' ? '16:00' : null),
            'priority' => $priority,
            'status' => $status,
            'assignee_id' => $assignee?->id,
            'key_type' => $keyType,
        ];
        if ($existing) {
            if ($batch->duplicate_mode !== 'update') {
                return $this->skip($line, ($kind === 'task' ? 'task' : 'key date').' '.$row['title'].' already exists on '.$matter->matter_number.', so this row was skipped.');
            }
            $work['id'] = $existing->id;

            return $this->ok('updated', $line, $row['title'].' would be updated.', $work);
        }

        return $this->ok('created', $line, $row['title'].' on '.$matter->matter_number, $work);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{type: string, id: string, fingerprint: string}>
     */
    private function applyTask(ImportBatch $batch, array $result): array
    {
        $work = $result['work'];
        $creating = ! isset($work['id']);
        if ($work['kind'] === 'task') {
            $due = $work['date']
                ? Carbon::parse($work['date'].' '.($work['time'] ?? '16:00'))
                : null;
            if ($creating) {
                $task = Task::create([
                    'firm_id' => $batch->firm_id,
                    'matter_id' => $work['matter_id'],
                    'created_by_id' => $batch->user_id,
                    'assignee_id' => $work['assignee_id'],
                    'title' => $work['title'],
                    'description' => $work['description'],
                    'due_date' => $due,
                    'priority' => $work['priority'],
                    'status' => $work['status'],
                    'completed_at' => $work['status'] === 'done' ? now() : null,
                ]);
            } else {
                $task = Task::withTrashed()->where('firm_id', $batch->firm_id)->findOrFail($work['id']);
                if ($task->trashed()) {
                    $task->restore();
                }
                $task->fill([
                    'title' => $work['title'],
                    'description' => $work['description'] ?? $task->description,
                    'due_date' => $due,
                    'priority' => $work['priority'],
                    'status' => $work['status'],
                    'assignee_id' => $work['assignee_id'] ?? $task->assignee_id,
                    'completed_at' => $work['status'] === 'done' ? ($task->completed_at ?? now()) : null,
                ])->save();
            }
            if ($work['reference']) {
                $this->rememberIdentity($batch->firm_id, 'task', $work['reference'], 'task', $task->id);
            }

            return $creating ? [['type' => 'task', 'id' => $task->id, 'fingerprint' => Fingerprint::task($task->fresh())]] : [];
        }

        $start = Carbon::parse($work['date'].' '.$work['time']);
        $attributes = [
            'title' => $work['title'],
            'type' => $work['key_type'],
            'start_at' => $start,
            'end_at' => $start->copy()->addHour(),
            'is_court_date' => $work['key_type'] === 'court_date',
            'matter_id' => $work['matter_id'],
        ];
        if ($creating) {
            $event = CalendarEvent::create([
                ...$attributes,
                'firm_id' => $batch->firm_id,
                'created_by_id' => $batch->user_id,
            ]);
        } else {
            $event = CalendarEvent::withTrashed()->where('firm_id', $batch->firm_id)->findOrFail($work['id']);
            if ($event->trashed()) {
                $event->restore();
            }
            $event->fill($attributes)->save();
        }
        if ($work['reference']) {
            $this->rememberIdentity($batch->firm_id, 'key_date', $work['reference'], 'calendar_event', $event->id);
        }

        return $creating ? [['type' => 'calendar_event', 'id' => $event->id, 'fingerprint' => Fingerprint::event($event->fresh())]] : [];
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function planTime(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        $matter = $this->findMatter($batch->firm_id, $row['matter_reference']);
        if ($matter === null) {
            return $this->fail($line, 'matter reference '.$this->show($row['matter_reference']).' not found.');
        }
        $user = $this->firmUser($batch->firm_id, (string) $row['user_email']);
        if ($user === null) {
            return $this->fail($line, 'user '.$this->show($row['user_email']).' was not found in your firm.');
        }
        $date = Dates::parse($row['date']);
        if ($date === null) {
            return $this->fail($line, 'the date must be written like 02.03.2026.');
        }
        if ($row['duration_minutes'] !== null) {
            if (! preg_match('/^\d+$/', $row['duration_minutes'])) {
                return $this->fail($line, 'duration in minutes must be a whole number.');
            }
            $minutes = (int) $row['duration_minutes'];
        } elseif ($row['duration_hours'] !== null && is_numeric($row['duration_hours'])) {
            $minutes = (int) round((float) $row['duration_hours'] * 60);
        } else {
            return $this->fail($line, 'give the duration in minutes or in hours.');
        }
        if ($minutes < 1) {
            return $this->fail($line, 'the duration must be at least one minute.');
        }
        if ($row['rate'] !== null) {
            $rate = Dates::money($row['rate']);
            if ($rate === null || bccomp($rate, '0', 2) <= 0) {
                return $this->fail($line, 'the hourly rate must be a positive number of pounds.');
            }
        } else {
            $firm = Firm::findOrFail($batch->firm_id);
            $fallback = $user->rate_per_hour ?? $firm->default_hourly_rate;
            if ($fallback === null || bccomp((string) $fallback, '0', 2) <= 0) {
                return $this->fail($line, 'no hourly rate is set for '.$user->email.', and the file did not give one.');
            }
            $rate = number_format((float) $fallback, 2, '.', '');
        }
        $activity = $row['activity_type'] === null ? 'other' : $this->activity($row['activity_type']);
        if ($activity === null) {
            return $this->fail($line, 'activity '.$this->show($row['activity_type']).' is not recognised.');
        }
        $billable = $row['billable'] === null ? true : $this->yesNo($row['billable']);
        if ($billable === null) {
            return $this->fail($line, 'billable must be yes or no.');
        }
        $reference = $this->limit($row['reference'], 100);
        $seenKey = $reference
            ? 'time:ref:'.strtolower($reference)
            : 'time:'.$matter->id.':'.$user->id.':'.$date->toDateString().':'.$minutes.':'.strtolower((string) $row['description']);
        if ($clash = $this->clash($seen, $line, [$seenKey])) {
            return $clash;
        }

        $existing = null;
        if ($reference) {
            $identity = $this->identity($batch->firm_id, 'time_entry', $reference);
            if ($identity) {
                $existing = TimeEntry::withTrashed()->where('firm_id', $batch->firm_id)->find($identity->record_id);
            }
        }
        if ($existing === null) {
            $existing = TimeEntry::where('firm_id', $batch->firm_id)
                ->where('matter_id', $matter->id)
                ->where('user_id', $user->id)
                ->whereDate('date', $date->toDateString())
                ->where('duration_minutes', $minutes)
                ->where('description', $row['description'])
                ->first();
        }
        $this->markSeen($seen, $line, [$seenKey]);
        $amount = number_format(((float) $minutes / 60) * (float) $rate, 2, '.', '');
        $work = [
            'reference' => $reference,
            'matter_id' => $matter->id,
            'user_id' => $user->id,
            'date' => $date->toDateString(),
            'minutes' => $minutes,
            'rate' => $rate,
            'amount' => $amount,
            'description' => $row['description'],
            'activity' => $activity,
            'billable' => $billable,
        ];
        if ($existing) {
            if ($existing->billed || $existing->is_locked) {
                return $this->skip($line, 'this time entry is already on a bill or locked, so it was left unchanged.');
            }
            if ($batch->duplicate_mode !== 'update') {
                return $this->skip($line, 'this time entry already exists, so this row was skipped.');
            }
            $work['id'] = $existing->id;

            return $this->ok('updated', $line, 'Time on '.$matter->matter_number.' would be updated.', $work);
        }

        return $this->ok('created', $line, $minutes.' minutes on '.$matter->matter_number, $work);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{type: string, id: string, fingerprint: string}>
     */
    private function applyTime(ImportBatch $batch, array $result): array
    {
        $work = $result['work'];
        $attributes = [
            'matter_id' => $work['matter_id'],
            'user_id' => $work['user_id'],
            'date' => $work['date'],
            'duration_minutes' => $work['minutes'],
            'rate' => $work['rate'],
            'amount' => $work['amount'],
            'description' => $work['description'],
            'activity_type' => $work['activity'],
            'billable' => $work['billable'],
            'billed' => false,
            'is_locked' => false,
        ];
        if (isset($work['id'])) {
            $entry = TimeEntry::withTrashed()->where('firm_id', $batch->firm_id)->findOrFail($work['id']);
            if ($entry->billed || $entry->is_locked) {
                return [];
            }
            if ($entry->trashed()) {
                $entry->restore();
            }
            $entry->fill($attributes)->save();
            if ($work['reference']) {
                $this->rememberIdentity($batch->firm_id, 'time_entry', $work['reference'], 'time_entry', $entry->id);
            }

            return [];
        }

        $entry = new TimeEntry($attributes);
        $entry->firm_id = $batch->firm_id;
        $entry->save();
        if ($work['reference']) {
            $this->rememberIdentity($batch->firm_id, 'time_entry', $work['reference'], 'time_entry', $entry->id);
        }

        return [['type' => 'time_entry', 'id' => $entry->id, 'fingerprint' => Fingerprint::time($entry->fresh())]];
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, int>  $seen
     * @return array<string, mixed>
     */
    private function planOpening(ImportBatch $batch, int $line, array $row, array &$seen): array
    {
        $matter = $this->findMatter($batch->firm_id, $row['matter_reference']);
        if ($matter === null) {
            return $this->fail($line, 'matter reference '.$this->show($row['matter_reference']).' not found.');
        }
        $date = Dates::parse($row['date']);
        if ($date === null) {
            return $this->fail($line, 'the date must be written like 01.03.2026.');
        }
        $amount = Dates::money($row['amount']);
        if ($amount === null) {
            return $this->fail($line, 'the amount must be a number of pounds, for example 1500.00.');
        }
        if (bccomp($amount, '0', 2) < 0) {
            return $this->fail($line, 'the amount must be the money held for the client, which is a positive number. Existing ledger entries are never changed.');
        }
        if (bccomp($amount, '0', 2) === 0) {
            return $this->skip($line, 'the opening balance is zero, so no ledger entry was added.');
        }
        $seenKey = 'opening:'.$matter->id;
        if ($clash = $this->clash($seen, $line, [$seenKey])) {
            return $clash;
        }
        $exists = FinancialTransaction::where('firm_id', $batch->firm_id)
            ->where('matter_id', $matter->id)
            ->where('narrative', 'like', 'Opening balance%')
            ->exists();
        if ($exists) {
            $this->markSeen($seen, $line, [$seenKey]);

            return $this->skip($line, 'an opening balance already exists for '.$matter->matter_number.'. Existing ledger entries are never changed.');
        }
        $this->markSeen($seen, $line, [$seenKey]);
        $narrative = $row['narrative'] ?: 'Opening balance (imported)';
        $reference = $this->limit($row['reference'], 100) ?: 'OPENING-'.$matter->matter_number;

        return $this->ok('created', $line, 'Opening balance of £'.$amount.' on '.$matter->matter_number, [
            'matter_id' => $matter->id,
            'date' => $date->toDateString(),
            'amount' => $amount,
            'narrative' => $narrative,
            'reference' => $reference,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{type: string, id: string, fingerprint: string}>
     */
    private function applyOpening(ImportBatch $batch, array $result): array
    {
        $work = $result['work'];
        $already = FinancialTransaction::where('firm_id', $batch->firm_id)
            ->where('matter_id', $work['matter_id'])
            ->where('narrative', 'like', 'Opening balance%')
            ->exists();
        if ($already) {
            return [];
        }

        $posted = (new LedgerService($batch->firm_id, $batch->user_id))->recordOpeningBalance([
            'matter_id' => $work['matter_id'],
            'transaction_date' => $work['date'],
            'narrative' => $work['narrative'],
            'reference' => $work['reference'],
            'amount' => $work['amount'],
        ]);

        return [
            ['type' => 'financial_transaction', 'id' => $posted['transaction']->id, 'fingerprint' => Fingerprint::transaction($posted['transaction'])],
            ['type' => 'trust_entry', 'id' => $posted['trust']->id, 'fingerprint' => Fingerprint::trust($posted['trust'])],
        ];
    }

    private function findMatter(string $firmId, ?string $reference): ?Matter
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        return Matter::where('firm_id', $firmId)->whereRaw('LOWER(matter_number) = ?', [strtolower($reference)])->first();
    }

    private function firmUser(string $firmId, string $email): ?User
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        return User::where('firm_id', $firmId)->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function identity(string $firmId, string $kind, string $reference): ?ImportIdentity
    {
        return ImportIdentity::where('firm_id', $firmId)->where('kind', $kind)->where('reference', $reference)->first();
    }

    private function rememberIdentity(string $firmId, string $kind, string $reference, string $type, string $id): void
    {
        ImportIdentity::updateOrCreate(
            ['firm_id' => $firmId, 'kind' => $kind, 'reference' => $reference],
            ['record_type' => $type, 'record_id' => $id],
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function remember(ImportBatch $batch, array $result): void
    {
        $status = $result['status'];
        if (in_array($status, ['created', 'updated'], true)) {
            if (! $this->keepAll && $this->previews >= (int) config('import.preview_rows')) {
                return;
            }
            $this->previews++;
            $stored = $this->keepAll ? $status : 'preview';
            $message = $result['summary'] ?: $result['message'];
        } else {
            if (! $this->keepAll && $this->problems >= (int) config('import.error_list_limit')) {
                return;
            }
            $this->problems++;
            $stored = $status;
            $message = $result['message'];
        }

        $this->buffer[] = [
            'import_batch_id' => $batch->id,
            'firm_id' => $batch->firm_id,
            'row_number' => $result['row'],
            'status' => $stored,
            'message' => $message,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (count($this->buffer) >= 200) {
            $this->flushBuffer();
        }
    }

    private function flushBuffer(): void
    {
        if ($this->buffer === []) {
            return;
        }
        ImportRowResult::insert($this->buffer);
        $this->buffer = [];
    }

    /**
     * @param  array<string, int>  $seen
     * @param  array<int, string>  $keys
     */
    private function clash(array $seen, int $line, array $keys): ?array
    {
        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                return $this->fail($line, 'this row repeats a reference already used on row '.$seen[$key].'.');
            }
        }

        return null;
    }

    /**
     * @param  array<string, int>  $seen
     * @param  array<int, string>  $keys
     */
    private function markSeen(array &$seen, int $line, array $keys): void
    {
        foreach ($keys as $key) {
            $seen[$key] = $line;
        }
    }

    /**
     * @param  array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function ok(string $status, int $line, string $summary, array $work): array
    {
        return [
            'status' => $status,
            'row' => $line,
            'message' => 'Row '.$line.': '.$summary,
            'summary' => $summary,
            'records' => [],
            'work' => $work,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fail(int $line, string $reason): array
    {
        return [
            'status' => 'failed',
            'row' => $line,
            'message' => 'Row '.$line.': '.rtrim($reason, '.').'.',
            'summary' => '',
            'records' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function skip(int $line, string $reason): array
    {
        return [
            'status' => 'skipped',
            'row' => $line,
            'message' => 'Row '.$line.': '.rtrim($reason, '.').'.',
            'summary' => '',
            'records' => [],
        ];
    }

    private function limit(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private function show(?string $value): string
    {
        return $value === null || $value === '' ? '(blank)' : $value;
    }

    private function who(?string $reference, ?string $email): string
    {
        return $reference ?: (string) $email;
    }

    private function contactType(?string $value): ?string
    {
        $key = strtolower(trim((string) $value));

        return match ($key) {
            'individual', 'person', 'client' => 'individual',
            'company', 'organisation', 'organization', 'business' => 'company',
            'other', 'other party', 'other_party' => 'other_party',
            default => null,
        };
    }

    private function practice(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $key = strtolower(trim(str_replace(['_', '-'], ' ', $value)));
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;
        $map = [
            'conveyancing' => 'conveyancing',
            'family' => 'family_law',
            'family law' => 'family_law',
            'litigation' => 'litigation',
            'employment' => 'employment',
            'wills' => 'wills_probate',
            'wills and probate' => 'wills_probate',
            'wills probate' => 'wills_probate',
            'probate' => 'wills_probate',
            'corporate' => 'corporate',
            'immigration' => 'immigration',
            'criminal' => 'criminal',
            'personal injury' => 'personal_injury',
            'discrimination' => 'discrimination',
            'civil litigation' => 'civil_litigation',
            'custom' => 'custom',
        ];

        return $map[$key] ?? null;
    }

    private function matterStatus(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));

        return in_array($key, Matter::ALL_STATUSES, true) ? $key : null;
    }

    private function feeArrangement(string $value): ?string
    {
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));

        return match ($key) {
            'hourly', 'hourly_rate' => 'hourly_rate',
            'fixed', 'fixed_fee' => 'fixed_fee',
            'contingency' => 'contingency',
            'retainer' => 'retainer',
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function choice(string $value, array $allowed): ?string
    {
        $key = strtolower(trim($value));

        return in_array($key, $allowed, true) ? $key : null;
    }

    private function taskKind(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return 'task';
        }
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));

        return match ($key) {
            'task' => 'task',
            'key_date', 'keydate', 'deadline' => 'key_date',
            default => null,
        };
    }

    private function taskStatus(string $value): ?string
    {
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));

        return match ($key) {
            'todo', 'to_do' => 'todo',
            'in_progress' => 'in_progress',
            'review' => 'review',
            'done', 'complete', 'completed' => 'done',
            default => null,
        };
    }

    private function keyDateType(string $value): ?string
    {
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));
        $allowed = ['appointment', 'court_date', 'deadline', 'file_review', 'consultation', 'other'];

        return in_array($key, $allowed, true) ? $key : null;
    }

    private function activity(string $value): ?string
    {
        $key = str_replace([' ', '-'], '_', strtolower(trim($value)));
        $allowed = ['advising', 'drafting', 'research', 'court_attendance', 'travel', 'telephone', 'correspondence', 'meeting', 'other'];

        return in_array($key, $allowed, true) ? $key : null;
    }

    private function yesNo(string $value): ?bool
    {
        $key = strtolower(trim($value));

        return match ($key) {
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => null,
        };
    }
}
