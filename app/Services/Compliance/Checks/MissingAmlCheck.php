<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Services\Compliance\Finding;
use App\Services\SraMatterReadiness;

class MissingAmlCheck implements Check
{
    public function find(Firm $firm, array $settings): array
    {
        $sra = app(SraMatterReadiness::class);
        $findings = [];

        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->whereNotNull('imported_via')
            ->with('contacts')
            ->each(function (Matter $matter) use ($sra, &$findings) {
                $ready = $sra->forMatter($matter);
                if ($ready['aml_recorded']) {
                    return;
                }
                $findings[] = new Finding(
                    checkKey: 'missing_aml',
                    area: 'compliance',
                    severity: 'attention',
                    fingerprint: 'missing_aml:'.$matter->id,
                    matterId: $matter->id,
                    title: 'ID or AML check missing',
                    reason: 'Matter '.$matter->matter_number.' has no ID / AML check recorded for the client.',
                    suggestedFix: 'Open the matter and record the ID / AML check.',
                );
            });

        return $findings;
    }
}
