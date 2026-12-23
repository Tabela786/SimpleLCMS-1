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
            default => null,
        };
    }
}
