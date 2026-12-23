<?php

namespace App\Support;

use App\Models\Matter;
use App\Support\Letters\LetterCatalogue;

/**
 * Client and matter details shown on invoices and letters before Send.
 * Firm letter templates are not rewritten here; this only gathers the
 * values staff should already be able to review.
 */
class DocumentPartyDetails
{
    /**
     * @return array{
     *     client_name: string,
     *     client_reference: string,
     *     client_address: string,
     *     client_email: string,
     *     client_phone: string,
     *     matter_name: string,
     *     matter_reference: string,
     *     practice_area: string,
     *     fee_earner_name: string,
     *     date: string
     * }
     */
    public static function forMatter(Matter $matter): array
    {
        $values = LetterCatalogue::mergeValues($matter);

        return [
            'client_name' => $values['client_name'],
            'client_reference' => $values['client_reference'],
            'client_address' => $values['client_address'],
            'client_email' => $values['client_email'],
            'client_phone' => $values['client_phone'],
            'matter_name' => $values['matter_name'],
            'matter_reference' => $values['matter_reference'],
            'practice_area' => $values['matter_type'],
            'fee_earner_name' => $values['fee_earner_name'],
            'date' => $values['date'],
        ];
    }
}
