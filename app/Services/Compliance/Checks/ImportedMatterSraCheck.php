<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Services\Compliance\Finding;
use App\Services\SraMatterReadiness;

class ImportedMatterSraCheck implements Check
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
            ->orderBy('opened_at')
            ->each(function (Matter $matter) use ($sra, &$findings) {
                $ready = $sra->forMatter($matter);
                foreach ($ready['missing'] as $item) {
                    if (in_array($item['key'], ['aml', 'client_care'], true)) {
                        continue;
                    }
                    if ($item['key'] === 'authority') {
                        $letter = \App\Models\MatterLetter::where('matter_id', $matter->id)
                            ->where('kind', \App\Support\Letters\LetterCatalogue::KIND_AUTHORITY)
                            ->first();
                        if ($letter && $letter->status !== \App\Models\MatterLetter::STATUS_DRAFT) {
                            continue;
                        }
                    }
                    $source = $matter->imported_via === 'zip_import' ? 'ZIP import' : 'bulk upload';
                    $findings[] = new Finding(
                        checkKey: 'imported_sra_'.$item['key'],
                        area: $item['key'] === 'client_care' || $item['key'] === 'authority' ? 'client_care' : 'compliance',
                        severity: 'attention',
                        fingerprint: 'imported_sra:'.$matter->id.':'.$item['key'],
                        matterId: $matter->id,
                        title: $item['label'].' missing on an imported matter',
                        reason: 'Matter '.$matter->matter_number.' was brought in by '.$source.' and still has no '.$item['label'].' recorded. The file is not SRA audit ready until this is on the record.',
                        suggestedFix: $item['fix'].' Open the matter to put it right.',
                    );
                }
            });

        return $findings;
    }
}
