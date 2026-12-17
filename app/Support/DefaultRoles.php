<?php

namespace App\Support;

/**
 * Canonical permission sets for the built-in roles.
 *
 * Single definition used by the seeder, the test harness and firm
 * provisioning, so a fresh install, a new firm and the test suite all agree
 * on what the default lawyer can do. Custom roles carry any subset of the
 * vocabulary; the built-ins below are the starting point, not a ceiling.
 */
class DefaultRoles
{
    /** Day-to-day case work on assigned matters. No firm-wide money, no deletes, no admin. */
    public const LAWYER_PERMISSIONS = [
        'view_dashboard',
        'view_matters', 'create_matters', 'edit_matters',
        'view_contacts', 'create_contacts', 'edit_contacts',
        'view_time_entries', 'create_time_entries', 'edit_time_entries',
        'create_expenses', 'edit_expenses', 'delete_expenses',
        'view_documents', 'upload_documents',
        'send_letters',
        'view_calendar', 'create_events', 'edit_events',
        'view_tasks', 'create_tasks', 'edit_tasks',
        'post_ledger',
    ];

    /**
     * Firm-wide finance. Granted to Partner, COFA and Accounts.
     * The existing name is view_finances (plural). A second view_finance
     * permission would duplicate it, so these roles receive this one.
     * Finer grants (approve invoices, sign off, approve client payments)
     * sit on top and are not implied by view alone.
     */
    public const PARTNER_PERMISSIONS = [
        ...self::LAWYER_PERMISSIONS,
        'view_finances',
        'manage_finances',
        'approve_invoices',
        'approve_client_account_payments',
        'sign_reconciliation',
        'manage_supervision',
        'conflicts.clear',
        'view_reports',
    ];

    public const COFA_PERMISSIONS = [
        ...self::LAWYER_PERMISSIONS,
        'view_finances',
        'manage_finances',
        'approve_client_account_payments',
        'sign_reconciliation',
        'view_reports',
    ];

    /** Accounts staff work in the finance screens. They are not fee earners by default. */
    public const ACCOUNTS_PERMISSIONS = [
        'view_dashboard',
        'view_matters',
        'view_contacts',
        'view_time_entries',
        'view_documents',
        'view_calendar',
        'view_tasks',
        'view_finances',
        'manage_finances',
        'approve_invoices',
        'approve_client_account_payments',
        'sign_reconciliation',
        'post_ledger',
        'transfer_client_funds',
        'view_reports',
        'export_data',
    ];

    /**
     * Per-firm roles. The shared lawyer row stays a template; each firm
     * gets its own copy of every name here.
     *
     * @return array<string, array{description: string, permissions: list<string>}>
     */
    public static function firmRoles(): array
    {
        return [
            'lawyer' => [
                'description' => 'Lawyer. Can open every matter in the firm. Sees money and raises draft invoices only on matters they are assigned to.',
                'permissions' => self::LAWYER_PERMISSIONS,
            ],
            'partner' => [
                'description' => 'Partner. Case work plus firm-wide finance.',
                'permissions' => self::PARTNER_PERMISSIONS,
            ],
            'cofa' => [
                'description' => 'COFA. Case work plus firm-wide finance, including client-account sign-off.',
                'permissions' => self::COFA_PERMISSIONS,
            ],
            'accounts' => [
                'description' => 'Accounts. Firm-wide finance. Not a fee-earner role.',
                'permissions' => self::ACCOUNTS_PERMISSIONS,
            ],
        ];
    }
}
