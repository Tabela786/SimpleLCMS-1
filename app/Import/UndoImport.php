<?php

namespace App\Import;

use App\Models\CalendarEvent;
use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\ImportBatch;
use App\Models\ImportBatchRecord;
use App\Models\ImportIdentity;
use App\Models\Matter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TrustEntry;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Removes only the records one import created, and only when they have not
 * been changed since. Anything edited, billed, or used by later work is left
 * in place and listed.
 */
class UndoImport
{
    /**
     * @return array{removed: int, kept: array<int, string>}
     */
    public function undo(ImportBatch $batch, User $user): array
    {
        if ($batch->dry_run || $batch->status !== 'completed' || $batch->undone_at !== null) {
            throw new \RuntimeException('This import cannot be undone.');
        }

        app(TenantContext::class)->set($batch->firm_id);

        $records = ImportBatchRecord::where('import_batch_id', $batch->id)
            ->where('firm_id', $batch->firm_id)
            ->get();

        $kept = [];
        $removable = [];
        $changedMatters = [];

        foreach ($records as $record) {
            $reason = $this->changedReason($record);
            if ($reason === 'gone') {
                continue;
            }
            if ($reason !== null) {
                $kept[] = $this->label($record).' was left in place because '.$reason.'.';
                if (in_array($record->record_type, ['financial_transaction', 'trust_entry'], true)) {
                    $changedMatters[$this->matterIdOf($record) ?? ''] = true;
                }

                continue;
            }
            $removable[] = $record;
        }

        $removable = array_values(array_filter($removable, function (ImportBatchRecord $record) use (&$kept, $changedMatters) {
            if (in_array($record->record_type, ['financial_transaction', 'trust_entry'], true)
                && isset($changedMatters[$this->matterIdOf($record) ?? ''])) {
                $kept[] = $this->label($record).' was left in place because the opening balance has been changed since the import.';

                return false;
            }

            return true;
        }));

        $ids = [];
        foreach ($removable as $record) {
            $ids[$record->record_type][] = $record->record_id;
        }

        $afterMatters = [];
        foreach ($removable as $record) {
            if ($record->record_type !== 'matter') {
                $afterMatters[] = $record;

                continue;
            }
            $block = $this->matterBlock($record->record_id, $ids);
            if ($block !== null) {
                $kept[] = $this->label($record).' was left in place because '.$block.'.';

                continue;
            }
            $afterMatters[] = $record;
        }

        $matterIds = [];
        foreach ($afterMatters as $record) {
            if ($record->record_type === 'matter') {
                $matterIds[] = $record->record_id;
            }
        }

        $final = [];
        foreach ($afterMatters as $record) {
            if ($record->record_type === 'contact') {
                $block = $this->contactBlock($record->record_id, $matterIds);
                if ($block !== null) {
                    $kept[] = $this->label($record).' was left in place because '.$block.'.';

                    continue;
                }
            }
            $final[] = $record;
        }

        $removed = 0;
        foreach (['time_entry', 'task', 'calendar_event', 'trust_entry', 'financial_transaction', 'matter', 'contact'] as $type) {
            foreach ($final as $record) {
                if ($record->record_type !== $type) {
                    continue;
                }
                try {
                    $this->deleteRecord($record);
                    ImportIdentity::where('firm_id', $batch->firm_id)
                        ->where('record_type', $record->record_type)
                        ->where('record_id', $record->record_id)
                        ->delete();
                    $record->delete();
                    $removed++;
                } catch (\Throwable $e) {
                    report($e);
                    $kept[] = $this->label($record).' was left in place because other records still rely on it.';
                }
            }
        }

        $batch->forceFill([
            'undone_at' => now(),
            'undone_by' => $user->id,
            'undo_notes' => array_values($kept),
        ])->save();

        activity('import')
            ->causedBy($user)
            ->performedOn($batch)
            ->withProperties(['removed' => $removed, 'kept' => count($kept)])
            ->log('Undid a data import');

        return ['removed' => $removed, 'kept' => array_values($kept)];
    }

    private function changedReason(ImportBatchRecord $record): ?string
    {
        $model = $this->find($record);
        if ($model === null) {
            return 'gone';
        }

        if ($model instanceof TimeEntry && ($model->billed || $model->is_locked)) {
            return 'it has been billed or locked since the import';
        }

        if ($model instanceof FinancialTransaction
            && FinancialTransaction::where('firm_id', $record->firm_id)->where('reversal_of_id', $model->id)->exists()) {
            return 'it has been reversed';
        }

        $current = match (true) {
            $model instanceof Contact => Fingerprint::contact($model),
            $model instanceof Matter => Fingerprint::matter($model),
            $model instanceof Task => Fingerprint::task($model),
            $model instanceof CalendarEvent => Fingerprint::event($model),
            $model instanceof TimeEntry => Fingerprint::time($model),
            $model instanceof FinancialTransaction => Fingerprint::transaction($model->load('postings')),
            $model instanceof TrustEntry => Fingerprint::trust($model),
            default => null,
        };

        if ($current === null || ! hash_equals($record->fingerprint, $current)) {
            return 'it has been edited since the import';
        }

        return null;
    }

    /**
     * @param  array<string, array<int, string>>  $ids
     */
    private function matterBlock(string $id, array $ids): ?string
    {
        $matter = Matter::withTrashed()->find($id);
        if ($matter === null) {
            return null;
        }

        $checks = [
            ['timeEntries', 'time_entry', 'time has been recorded on it since the import'],
            ['tasks', 'task', 'a task on it has been added or changed since the import'],
            ['calendarEvents', 'calendar_event', 'a key date on it has been added or changed since the import'],
            ['documents', 'document', 'a document has been added since the import'],
            ['invoices', 'invoice', 'a bill has been raised since the import'],
            ['notes', 'note', 'a note has been added since the import'],
            ['expenses', 'expense', 'an expense has been added since the import'],
            ['trustEntries', 'trust_entry', 'the client ledger has been used since the import'],
        ];

        foreach ($checks as [$relation, $type, $reason]) {
            $query = $matter->{$relation}();
            if (in_array(SoftDeletes::class, class_uses_recursive($query->getModel()), true)) {
                $query->withTrashed();
            }
            $keep = $ids[$type] ?? [];
            if ($keep !== []) {
                $query->whereNotIn($query->getModel()->getQualifiedKeyName(), $keep);
            }
            if ($query->exists()) {
                return $reason;
            }
        }

        $transactions = FinancialTransaction::where('matter_id', $matter->id);
        $keep = $ids['financial_transaction'] ?? [];
        if ($keep !== []) {
            $transactions->whereNotIn('id', $keep);
        }
        if ($transactions->exists()) {
            return 'the client ledger has other entries';
        }

        return null;
    }

    /**
     * @param  array<int, string>  $mattersBeingRemoved
     */
    private function contactBlock(string $id, array $mattersBeingRemoved): ?string
    {
        $contact = Contact::withTrashed()->find($id);
        if ($contact === null) {
            return null;
        }

        $linked = $contact->matters()->pluck('matters.id');
        $outside = $linked->reject(fn ($matterId) => in_array((string) $matterId, $mattersBeingRemoved, true));

        return $outside->isNotEmpty()
            ? 'they are linked to a matter that was not part of this import'
            : null;
    }

    private function deleteRecord(ImportBatchRecord $record): void
    {
        $model = $this->find($record);
        if ($model === null) {
            return;
        }
        if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            $model->forceDelete();

            return;
        }
        $model->delete();
    }

    private function find(ImportBatchRecord $record): ?Model
    {
        $query = match ($record->record_type) {
            'contact' => Contact::withTrashed(),
            'matter' => Matter::withTrashed(),
            'task' => Task::withTrashed(),
            'calendar_event' => CalendarEvent::withTrashed(),
            'time_entry' => TimeEntry::withTrashed(),
            'financial_transaction' => FinancialTransaction::query(),
            'trust_entry' => TrustEntry::query(),
            default => null,
        };

        return $query?->where('firm_id', $record->firm_id)->find($record->record_id);
    }

    private function matterIdOf(ImportBatchRecord $record): ?string
    {
        $model = $this->find($record);

        return $model?->matter_id ?? null;
    }

    private function label(ImportBatchRecord $record): string
    {
        $model = $this->find($record);

        return match (true) {
            $model instanceof Contact => 'Client '.($model->reference ?: $model->name),
            $model instanceof Matter => 'Matter '.$model->matter_number,
            $model instanceof Task => 'Task '.$model->title,
            $model instanceof CalendarEvent => 'Key date '.$model->title,
            $model instanceof TimeEntry => 'Time entry on '.$model->date?->format('d.m.Y'),
            $model instanceof FinancialTransaction => 'Opening balance '.($model->reference ?: ''),
            $model instanceof TrustEntry => 'Opening balance on the client ledger',
            default => 'A record from this import',
        };
    }
}
