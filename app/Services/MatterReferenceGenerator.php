<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Builds a new matter reference from the firm's chosen format.
 * Existing matter numbers are never rewritten. Every candidate is unique
 * inside the firm, including numbers on soft-deleted files.
 */
class MatterReferenceGenerator
{
    public const DEFAULT_FORMAT = 'prefix_year_sequence';

    public const FORMATS = [
        'client_initials_random',
        'client_code_subnumber',
        'prefix_client_initials_sequence',
        'prefix_year_sequence',
        'fee_earner_client_initials_number',
    ];

    public function next(string $firmId, ?string $contactId = null, ?string $feeEarnerId = null): string
    {
        return DB::transaction(function () use ($firmId, $contactId, $feeEarnerId) {
            $firm = Firm::whereKey($firmId)->lockForUpdate()->firstOrFail();
            if (! filled($firm->matter_prefix)) {
                $firm->matter_prefix = $firm->matterReferencePrefix();
            }

            $format = $firm->matterReferenceFormat();
            $contact = $contactId
                ? Contact::where('firm_id', $firmId)->whereKey($contactId)->first()
                : null;
            $feeEarner = $feeEarnerId
                ? User::where('firm_id', $firmId)->whereKey($feeEarnerId)->first()
                : null;

            $candidate = match ($format) {
                'client_initials_random' => $this->uniqueRandom(
                    $firmId,
                    $this->clientInitials($contact).'-'
                ),
                'client_code_subnumber' => $this->clientCodeSubnumber($firm, $contact),
                'prefix_client_initials_sequence' => $this->uniqueSequence(
                    $firm,
                    $firm->matterReferencePrefix().'/'.$this->clientInitials($contact).'/',
                    4
                ),
                'fee_earner_client_initials_number' => $this->uniqueRandom(
                    $firmId,
                    $this->personInitials($feeEarner?->full_name).'/'.$this->clientInitials($contact).'/'
                ),
                default => $this->uniqueSequence(
                    $firm,
                    $firm->matterReferencePrefix().'-'.now()->format('Y').'-',
                    4
                ),
            };

            $firm->save();

            return $candidate;
        });
    }

    /**
     * @return list<array{value: string, label: string, preview: string}>
     */
    public static function options(?Firm $firm = null): array
    {
        $prefix = $firm?->matterReferencePrefix() ?: 'GAS';
        $year = now()->format('Y');

        return [
            [
                'value' => 'client_initials_random',
                'label' => 'Client initials and a unique 4-digit number',
                'preview' => 'JS-4829',
            ],
            [
                'value' => 'client_code_subnumber',
                'label' => 'Client code and matter sub-number',
                'preview' => 'SMI001/001',
            ],
            [
                'value' => 'prefix_client_initials_sequence',
                'label' => 'Firm prefix, client initials and sequence',
                'preview' => $prefix.'/JS/0001',
            ],
            [
                'value' => 'prefix_year_sequence',
                'label' => 'Firm prefix, year and sequence',
                'preview' => $prefix.'-'.$year.'-0001',
            ],
            [
                'value' => 'fee_earner_client_initials_number',
                'label' => 'Fee earner initials, client initials and number',
                'preview' => 'TA/JS/4829',
            ],
        ];
    }

    private function uniqueSequence(Firm $firm, string $stem, int $pad): string
    {
        $next = max(1, (int) $firm->matter_sequence + 1);
        $candidate = $stem.str_pad((string) $next, $pad, '0', STR_PAD_LEFT);

        while ($this->taken($firm->id, $candidate)) {
            $next++;
            $candidate = $stem.str_pad((string) $next, $pad, '0', STR_PAD_LEFT);
        }

        $firm->matter_sequence = $next;

        return $candidate;
    }

    private function uniqueRandom(string $firmId, string $stem): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $candidate = $stem.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            if (! $this->taken($firmId, $candidate)) {
                return $candidate;
            }
        }

        $next = 1;
        $candidate = $stem.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        while ($this->taken($firmId, $candidate)) {
            $next++;
            $candidate = $stem.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function clientCodeSubnumber(Firm $firm, ?Contact $contact): string
    {
        $code = $this->fileCodeFor($firm, $contact);
        $sub = 1;
        $candidate = $code.'/'.str_pad((string) $sub, 3, '0', STR_PAD_LEFT);

        while ($this->taken($firm->id, $candidate)) {
            $sub++;
            $candidate = $code.'/'.str_pad((string) $sub, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function fileCodeFor(Firm $firm, ?Contact $contact): string
    {
        if ($contact && filled($contact->file_code)) {
            return (string) $contact->file_code;
        }

        $letters = $this->clientCodeLetters($contact);
        $next = max(1, (int) $firm->client_code_sequence + 1);
        $candidate = $letters.str_pad((string) $next, 3, '0', STR_PAD_LEFT);

        while (Contact::withTrashed()->where('firm_id', $firm->id)->where('file_code', $candidate)->exists()) {
            $next++;
            $candidate = $letters.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        }

        $firm->client_code_sequence = $next;

        if ($contact) {
            $contact->file_code = $candidate;
            $contact->save();
        }

        return $candidate;
    }

    private function clientInitials(?Contact $contact): string
    {
        if (! $contact) {
            return 'XX';
        }

        $first = $this->firstLetter($contact->first_name ?: $contact->name);
        $last = $this->firstLetter($contact->last_name ?: $this->lastWord($contact->name));
        $initials = strtoupper($first.$last);

        return $initials !== '' ? $initials : 'XX';
    }

    private function personInitials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return 'XX';
        }
        if (count($parts) === 1) {
            return strtoupper(substr($this->lettersOnly($parts[0]).'X', 0, 2));
        }

        return strtoupper($this->firstLetter($parts[0]).$this->firstLetter($parts[count($parts) - 1])) ?: 'XX';
    }

    private function clientCodeLetters(?Contact $contact): string
    {
        $source = $contact?->last_name ?: $contact?->name ?: 'CLI';
        $letters = strtoupper(substr($this->lettersOnly($source), 0, 3));

        return str_pad($letters !== '' ? $letters : 'CLI', 3, 'X');
    }

    private function lastWord(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $parts === [] ? '' : $parts[count($parts) - 1];
    }

    private function firstLetter(?string $value): string
    {
        $letters = $this->lettersOnly((string) $value);

        return $letters === '' ? 'X' : strtoupper($letters[0]);
    }

    private function lettersOnly(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z]/', '', $value);
    }

    private function taken(string $firmId, string $candidate): bool
    {
        return Matter::withTrashed()
            ->where('firm_id', $firmId)
            ->where('matter_number', $candidate)
            ->exists();
    }
}
