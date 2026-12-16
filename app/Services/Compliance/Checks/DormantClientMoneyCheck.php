<?php

namespace App\Services\Compliance\Checks;

use App\Models\CalendarEvent;
use App\Models\Document;
use App\Models\FinancialTransaction;
use App\Models\Firm;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\Note;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Services\Compliance\Finding;
use App\Services\Compliance\Money;
use App\Services\Compliance\UkDate;
use Illuminate\Support\Carbon;

class DormantClientMoneyCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $rows = LedgerPosting::query()
            ->where('firm_id', $firm->id)
            ->where('account_type', 'matter_client')
            ->groupBy('matter_id')
            ->selectRaw("matter_id, SUM(CASE WHEN entry_type = 'credit' THEN amount ELSE -amount END) as balance")
            ->get();

        $held = [];
        foreach ($rows as $row) {
            $balance = Money::of($row->balance);
            if (bccomp($balance, '0', 2) > 0) {
                $held[$row->matter_id] = $balance;
            }
        }

        if ($held === []) {
            return [];
        }

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', array_keys($held))
            ->get()
            ->keyBy('id');

        $quietAfter = (int) $settings['thresholds']['dormant_days'];
        $cutoff = Carbon::now('Europe/London')->startOfDay()->subDays($quietAfter);
        $activity = $this->lastActivity($firm->id, $matters->keys()->all());

        $findings = [];
        foreach ($matters as $matter) {
            $closed = $matter->trashed() || $matter->isClosed();
            $last = $activity[$matter->id] ?? null;
            if (! $closed && $last && $last->copy()->timezone('Europe/London')->startOfDay()->gte($cutoff)) {
                continue;
            }

            $since = $last ? UkDate::format($last) : 'the matter was opened';
            if ($closed) {
                $reason = 'Matter '.$matter->matter_number.' is closed and still holds client money. Client money should not be left on a finished file.';
                $fix = 'Return the balance to the client, or deal with it under the firm\'s residual-balance process, and record that on the ledger.';
            } else {
                $reason = 'Matter '.$matter->matter_number.' still holds client money and nothing has been recorded on the file since '.$since.'.';
                $fix = 'Check why the money is still held. If the matter is quiet, return what is due to the client or move the file on.';
            }

            $findings[] = new Finding(
                checkKey: 'dormant_client_money',
                area: 'accounts',
                severity: 'serious',
                fingerprint: 'dormant_client_money:'.$matter->id,
                matterId: $matter->id,
                title: $closed ? 'Client money left on a closed matter' : 'Client money held with no recent activity',
                reason: $reason,
                suggestedFix: $fix,
                amount: $held[$matter->id],
                meta: ['last_activity' => $last ? UkDate::format($last) : null],
            );
        }

        return $findings;
    }

    /**
     * @param  list<string>  $matterIds
     * @return array<string, Carbon>
     */
    private function lastActivity(string $firmId, array $matterIds): array
    {
        $best = [];
        $consider = function (string $matterId, mixed $at) use (&$best): void {
            if (! $at) {
                return;
            }
            $moment = Carbon::parse($at);
            if (! isset($best[$matterId]) || $moment->gt($best[$matterId])) {
                $best[$matterId] = $moment;
            }
        };

        foreach (Matter::withTrashed()->where('firm_id', $firmId)->whereIn('id', $matterIds)->get(['id', 'opened_at', 'updated_at']) as $matter) {
            $consider($matter->id, $matter->opened_at);
            $consider($matter->id, $matter->updated_at);
        }

        $this->fold(Note::class, $firmId, $matterIds, 'created_at', $consider);
        $this->fold(Document::class, $firmId, $matterIds, 'created_at', $consider);
        $this->fold(Task::class, $firmId, $matterIds, 'updated_at', $consider);
        $this->fold(CalendarEvent::class, $firmId, $matterIds, 'updated_at', $consider);
        $this->fold(TimeEntry::class, $firmId, $matterIds, 'date', $consider);
        $this->fold(TimeEntry::class, $firmId, $matterIds, 'created_at', $consider);
        $this->fold(FinancialTransaction::class, $firmId, $matterIds, 'transaction_date', $consider);
        $this->fold(FinancialTransaction::class, $firmId, $matterIds, 'created_at', $consider);

        return $best;
    }

    /**
     * @param  class-string  $model
     * @param  list<string>  $matterIds
     */
    private function fold(string $model, string $firmId, array $matterIds, string $column, callable $consider): void
    {
        if (! preg_match('/^[a-z_]+$/', $column)) {
            return;
        }

        $rows = $model::query()
            ->where('firm_id', $firmId)
            ->whereIn('matter_id', $matterIds)
            ->groupBy('matter_id')
            ->selectRaw('matter_id, MAX('.$column.') as last_at')
            ->get();

        foreach ($rows as $row) {
            $consider((string) $row->matter_id, $row->last_at);
        }
    }
}
