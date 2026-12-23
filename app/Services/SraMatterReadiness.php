<?php

namespace App\Services;

use App\Models\ConflictCheck;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Support\Letters\LetterCatalogue;

/**
 * Plain-English SRA file-opening essentials for one matter.
 */
class SraMatterReadiness
{
    /**
     * @return array{
     *     conflict_recorded: bool,
     *     aml_recorded: bool,
     *     client_care_prepared: bool,
     *     authority_prepared: bool,
     *     missing: list<array{key: string, label: string, fix: string, href: string}>,
     *     imported: bool,
     *     import_source: string|null
     * }
     */
    public function forMatter(Matter $matter): array
    {
        $matter->loadMissing('contacts');
        $client = $matter->primaryClientContact();

        $conflict = ConflictCheck::where('firm_id', $matter->firm_id)
            ->where('matter_id', $matter->id)
            ->exists()
            || ($client && $client->conflict_check_cleared_at);

        $aml = $this->amlRecorded($client);

        $careLetter = MatterLetter::where('matter_id', $matter->id)
            ->where('kind', LetterCatalogue::KIND_CLIENT_CARE)
            ->first();
        $authorityLetter = MatterLetter::where('matter_id', $matter->id)
            ->where('kind', LetterCatalogue::KIND_AUTHORITY)
            ->first();
        $care = $careLetter && $careLetter->status !== MatterLetter::STATUS_DRAFT;
        $authority = $authorityLetter && $authorityLetter->status !== MatterLetter::STATUS_DRAFT;

        $missing = [];
        if (! $conflict) {
            $missing[] = [
                'key' => 'conflict',
                'label' => 'Conflict check',
                'fix' => 'Run a conflict check on this matter and keep the result on the file.',
                'href' => '/matters/'.$matter->id,
            ];
        }
        if (! $aml) {
            $missing[] = [
                'key' => 'aml',
                'label' => 'ID / AML check',
                'fix' => 'Record the ID and AML check for the client on this matter.',
                'href' => '/matters/'.$matter->id,
            ];
        }
        if (! $care) {
            $missing[] = [
                'key' => 'client_care',
                'label' => 'Client care letter',
                'fix' => $careLetter
                    ? 'Review the prepared client care letter and click Send. Nothing is emailed automatically.'
                    : 'Prepare the client care letter, then review it and click Send. Nothing is emailed automatically.',
                'href' => '/matters/'.$matter->id,
            ];
        }
        if (! $authority) {
            $missing[] = [
                'key' => 'authority',
                'label' => 'Letter of authority',
                'fix' => $authorityLetter
                    ? 'Review the prepared letter of authority and click Send. Nothing is emailed automatically.'
                    : 'Prepare the letter of authority, then review it and click Send. Nothing is emailed automatically.',
                'href' => '/matters/'.$matter->id,
            ];
        }

        return [
            'conflict_recorded' => (bool) $conflict,
            'aml_recorded' => $aml,
            'client_care_prepared' => $care,
            'authority_prepared' => $authority,
            'missing' => $missing,
            'imported' => filled($matter->imported_via),
            'import_source' => $matter->imported_via,
        ];
    }

    public function amlRecorded(?Contact $client): bool
    {
        if (! $client) {
            return false;
        }

        return in_array((string) $client->id_verification_status, ['verified', 'checked', 'clear'], true)
            || $client->id_verification_checked_at !== null;
    }
}
