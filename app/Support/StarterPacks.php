<?php

namespace App\Support;

/**
 * Optional UK starter checklists. Staff choose a pack; nothing is added
 * unless they ask. Dates are counted from the day the pack is applied.
 */
class StarterPacks
{
    public const PACKS = [
        'immigration' => 'Immigration',
        'employment' => 'Employment',
        'family' => 'Family',
        'civil_litigation' => 'Civil Litigation',
        'housing' => 'Housing (Landlord / Tenant)',
        'wills_probate' => 'Wills and Probate',
        'driving_offences' => 'Driving Offences',
        'certification' => 'Certification of Documents',
    ];

    /**
     * @return array<string, array{label: string, tasks: list<array{title: string, days: int, priority: string}>, key_dates: list<array{title: string, days: int}>}>
     */
    public static function all(): array
    {
        return [
            'immigration' => [
                'label' => 'Immigration',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Collect passport, BRP and Home Office papers', 'days' => 7, 'priority' => 'medium'],
                    ['title' => 'Check visa or leave expiry and diary the key date', 'days' => 3, 'priority' => 'high'],
                    ['title' => 'Prepare the application pack for staff review', 'days' => 14, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'Leave or visa expiry — confirm with the client', 'days' => 30],
                    ['title' => 'Application filing target', 'days' => 21],
                ],
            ],
            'employment' => [
                'label' => 'Employment',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Request the contract, payslips and dismissal letter', 'days' => 5, 'priority' => 'medium'],
                    ['title' => 'Check ACAS early conciliation and tribunal time limits', 'days' => 3, 'priority' => 'high'],
                    ['title' => 'Prepare a chronology for the fee earner', 'days' => 10, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'ACAS early conciliation — check the deadline', 'days' => 14],
                    ['title' => 'Employment tribunal time limit — confirm the date', 'days' => 21],
                ],
            ],
            'family' => [
                'label' => 'Family',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Request marriage, birth and financial papers', 'days' => 7, 'priority' => 'medium'],
                    ['title' => 'Check any urgent hearing or safeguarding issue', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Prepare Form E or the first court papers for review', 'days' => 21, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'First hearing or MIAM — confirm the date', 'days' => 28],
                    ['title' => 'Financial disclosure target', 'days' => 35],
                ],
            ],
            'civil_litigation' => [
                'label' => 'Civil Litigation',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Confirm the limitation date and diary it', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Prepare a letter before claim for staff review', 'days' => 7, 'priority' => 'medium'],
                    ['title' => 'Collect contracts, invoices and key correspondence', 'days' => 10, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'Limitation date — confirm with the fee earner', 'days' => 30],
                    ['title' => 'Letter before claim — target send date', 'days' => 14],
                ],
            ],
            'housing' => [
                'label' => 'Housing (Landlord / Tenant)',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Review the tenancy agreement and any notices', 'days' => 3, 'priority' => 'high'],
                    ['title' => 'Check Section 8, Section 21 or disrepair limitation and compliance dates', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Give initial advice and prepare pre-action correspondence for review', 'days' => 7, 'priority' => 'medium'],
                    ['title' => 'Send a regular client update', 'days' => 14, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'Notice or possession date — confirm with the fee earner', 'days' => 14],
                    ['title' => 'Disrepair or limitation date — confirm and diary it', 'days' => 21],
                ],
            ],
            'wills_probate' => [
                'label' => 'Wills and Probate',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Take testamentary or estate instructions and check capacity', 'days' => 3, 'priority' => 'high'],
                    ['title' => 'Draft the will, or collate assets and liabilities', 'days' => 10, 'priority' => 'medium'],
                    ['title' => 'Complete the IHT and probate application checklist', 'days' => 14, 'priority' => 'medium'],
                    ['title' => 'Arrange execution or follow up the grant', 'days' => 21, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'Will execution or signing appointment', 'days' => 14],
                    ['title' => 'IHT or probate application target', 'days' => 28],
                ],
            ],
            'driving_offences' => [
                'label' => 'Driving Offences',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Send the letter of authority for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Review the NIP, SJPN or summons and the 28-day response deadline', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Request prosecution evidence and disclosure', 'days' => 5, 'priority' => 'high'],
                    ['title' => 'Prepare the plea, mitigation or exceptional hardship bundle', 'days' => 10, 'priority' => 'medium'],
                    ['title' => 'Prepare for the court hearing', 'days' => 14, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => '28-day response deadline — confirm the date', 'days' => 7],
                    ['title' => 'Court hearing — confirm the date', 'days' => 21],
                ],
            ],
            'certification' => [
                'label' => 'Certification of Documents',
                'tasks' => [
                    ['title' => 'Record the ID and AML check', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Send the client care letter for review', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Verify the original documents and client photo ID', 'days' => 1, 'priority' => 'high'],
                    ['title' => 'Check foreign, apostille or FCDO legalisation requirements', 'days' => 2, 'priority' => 'high'],
                    ['title' => 'Certify the copies and complete the firm certification register entry', 'days' => 3, 'priority' => 'medium'],
                    ['title' => 'Confirm dispatch or collection with the client', 'days' => 5, 'priority' => 'medium'],
                ],
                'key_dates' => [
                    ['title' => 'Certification appointment or collection date', 'days' => 3],
                    ['title' => 'Dispatch or legalisation follow-up', 'days' => 7],
                ],
            ],
        ];
    }

    public static function isPack(?string $key): bool
    {
        return is_string($key) && array_key_exists($key, self::PACKS);
    }

    /**
     * Map a matter practice area onto a starter pack, when one exists.
     */
    public static function forPracticeArea(?string $practiceArea): ?string
    {
        return match ($practiceArea) {
            'immigration' => 'immigration',
            'employment', 'discrimination' => 'employment',
            'family_law' => 'family',
            'civil_litigation', 'litigation' => 'civil_litigation',
            'wills_probate' => 'wills_probate',
            default => null,
        };
    }
}
