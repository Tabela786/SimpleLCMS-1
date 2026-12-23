<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Firm;
use Illuminate\Support\Facades\DB;

/**
 * Sequential client references, unique inside one firm, for example CL-0001.
 * A contact that already has a reference (from import or an earlier save)
 * keeps it. Soft-deleted contacts still occupy their number.
 */
class ClientReferenceGenerator
{
    public function next(string $firmId): string
    {
        return DB::transaction(function () use ($firmId) {
            $firm = Firm::whereKey($firmId)->lockForUpdate()->firstOrFail();
            $next = max(1, (int) $firm->client_sequence + 1);
            $candidate = $this->format($next);

            while ($this->taken($firmId, $candidate)) {
                $next++;
                $candidate = $this->format($next);
            }

            $firm->client_sequence = $next;
            $firm->save();

            return $candidate;
        });
    }

    public function assignIfMissing(Contact $contact): void
    {
        if (filled($contact->reference) || ! $contact->firm_id) {
            return;
        }

        $contact->reference = $this->next($contact->firm_id);
    }

    /**
     * Give every contact with a blank reference a CL- number, oldest first
     * within each firm, without changing any other field.
     */
    public function backfillMissing(): void
    {
        $firmIds = Contact::withTrashed()
            ->where(function ($query) {
                $query->whereNull('reference')->orWhere('reference', '');
            })
            ->distinct()
            ->pluck('firm_id')
            ->filter();

        foreach ($firmIds as $firmId) {
            $contacts = Contact::withTrashed()
                ->where('firm_id', $firmId)
                ->where(function ($query) {
                    $query->whereNull('reference')->orWhere('reference', '');
                })
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id', 'firm_id', 'reference']);

            foreach ($contacts as $contact) {
                $contact->reference = $this->next((string) $firmId);
                $contact->saveQuietly();
            }
        }
    }

    public function format(int $sequence): string
    {
        return 'CL-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function taken(string $firmId, string $candidate): bool
    {
        return Contact::withTrashed()
            ->where('firm_id', $firmId)
            ->where('reference', $candidate)
            ->exists();
    }
}
