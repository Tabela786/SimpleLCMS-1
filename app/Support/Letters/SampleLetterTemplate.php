<?php

namespace App\Support\Letters;

/**
 * The one dummy template for each letter kind.
 *
 * It is not stored against a firm. It is used only when that firm has not
 * uploaded its own file for the matter type (and has no default). The first
 * line is fixed so staff can see at once that it is not their wording.
 */
class SampleLetterTemplate
{
    public static function writeToTemp(string $kind): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sample-letter');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary letter file.');
        }

        $docx = $path.'.docx';
        @unlink($path);

        $title = $kind === LetterCatalogue::KIND_AUTHORITY
            ? 'Letter of authority (sample)'
            : 'Client care letter (sample)';

        LetterDocx::writeLines([
            LetterCatalogue::SAMPLE_BANNER,
            $title,
            'Date: ${date}',
            'Firm: ${firm_name}',
            'SRA number: ${sra_number}',
            'Firm address: ${firm_address}',
            'Firm phone: ${firm_phone}',
            'Firm email: ${firm_email}',
            'Dear ${client_name},',
            'Matter: ${matter_name}',
            'Reference: ${matter_reference}',
            'Type: ${matter_type}',
            'Fee earner: ${fee_earner_name}',
            'Client reference: ${client_reference}',
            'Client address: ${client_address}',
            'Client email: ${client_email}',
            'Client phone: ${client_phone}',
            'This sample is for demonstration and testing only. Upload your firm’s own Word template and this sample will no longer be used. Your template is filled in exactly as you uploaded it.',
        ], $docx);

        return $docx;
    }
}
