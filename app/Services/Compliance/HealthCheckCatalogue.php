<?php

namespace App\Services\Compliance;

/**
 * The plain-English list of checks. The scanner is the part that decides
 * whether each one actually runs.
 */
class HealthCheckCatalogue
{
    public const AREAS = [
        'accounts' => 'Accounts',
        'deadlines' => 'Deadlines',
        'billing' => 'Billing',
        'compliance' => 'Compliance',
        'client_care' => 'Client care',
    ];

    public static function areaLabel(string $area): string
    {
        return self::AREAS[$area] ?? ucfirst($area);
    }

    /** @return array<string, mixed> */
    public static function forSettings(): array
    {
        return [
            'serious' => [
                ['key' => 'client_ledger_debit', 'area' => 'Accounts', 'label' => 'Client ledger overdrawn', 'detail' => 'A client ledger in debit. This cannot be switched off.'],
                ['key' => 'reconciliation_overdue', 'area' => 'Accounts', 'label' => 'Reconciliation overdue', 'detail' => 'No client account reconciliation in the last five weeks. The five weeks are fixed by the SRA Accounts Rules.'],
                ['key' => 'dormant_client_money', 'area' => 'Accounts', 'label' => 'Client money sitting still', 'detail' => 'Client money on a closed matter, or on a matter with no activity for a long time. This cannot be switched off. The number of days is set below.'],
                ['key' => 'key_date', 'area' => 'Deadlines', 'label' => 'Limitation or key date', 'detail' => 'A limitation date, matter deadline or hearing that is close or has been missed. This cannot be switched off. How many days ahead to warn is set below.'],
                ['key' => 'unbilled_client_transfer', 'area' => 'Accounts', 'label' => 'Client money moved without a bill', 'detail' => 'A transfer from the client account to the office account that does not match a bill already given to the client, or that is more than that bill. This cannot be switched off.'],
            ],
            'optional' => [
                ['key' => 'overdue_tasks', 'area' => 'Deadlines', 'label' => 'Overdue tasks', 'detail' => 'Ordinary tasks whose due date has passed. Key dates are covered by the serious check above.'],
                ['key' => 'unbilled_time', 'area' => 'Billing', 'label' => 'Old unbilled time', 'detail' => 'Billable time that has not been put on an invoice. How old it must be is set below.'],
            ],
            'unavailable' => [],
            'sra' => [
                ['key' => 'missing_aml', 'area' => 'Compliance', 'label' => 'ID or AML check missing', 'detail' => 'Imported open matters with no ID / AML check recorded.'],
                ['key' => 'client_care_unsent', 'area' => 'Client care', 'label' => 'Client care letter not sent', 'detail' => 'Imported open matters whose client care letter is missing or still waiting to be sent.'],
                ['key' => 'imported_sra_conflict', 'area' => 'Compliance', 'label' => 'Conflict check missing', 'detail' => 'Imported open matters with no conflict check on the file.'],
                ['key' => 'imported_sra_authority', 'area' => 'Client care', 'label' => 'Letter of authority missing', 'detail' => 'Imported open matters whose letter of authority is missing or still waiting to be sent.'],
            ],
        ];
    }
}
