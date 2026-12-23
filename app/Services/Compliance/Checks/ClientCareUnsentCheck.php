<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Services\Compliance\Finding;
use App\Support\Letters\LetterCatalogue;

class ClientCareUnsentCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $findings = [];

        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->whereNotNull('imported_via')
            ->each(function (Matter $matter) use (&$findings) {
                $letter = MatterLetter::where('matter_id', $matter->id)
                    ->where('kind', LetterCatalogue::KIND_CLIENT_CARE)
                    ->first();
                if ($letter && $letter->status !== MatterLetter::STATUS_DRAFT) {
                    return;
                }
                $findings[] = new Finding(
                    checkKey: 'client_care_unsent',
                    area: 'client_care',
                    severity: 'attention',
                    fingerprint: 'client_care_unsent:'.$matter->id,
                    matterId: $matter->id,
                    title: 'Client care letter not sent',
                    reason: $letter
                        ? 'The client care letter for matter '.$matter->matter_number.' is prepared and waiting for a member of staff to review it and click Send.'
                        : 'Matter '.$matter->matter_number.' has no client care letter on the file.',
                    suggestedFix: 'Open the matter, review the client care letter, and click Send. Nothing is emailed automatically.',
                );
            });

        return $findings;
    }
}
