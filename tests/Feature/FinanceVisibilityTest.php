<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Firm-wide finance is Partner, COFA and Accounts (view_finances).
 * Anyone working on a matter can raise a draft and see that matter's money.
 * They cannot see another matter's money or the firm finance screens.
 */
class FinanceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $firmFinanceRoutes = [
        '/billing',
        '/billing/month-end',
        '/billing/chasers',
        '/transactions',
        '/accounts',
        '/ledger/cash-sheet',
        '/ledger/reconciliations',
        '/ledger/awaiting-approval',
        '/compliance/report',
    ];

    public function test_roles_exist_for_each_firm_and_hold_view_finances(): void
    {
        [$firm] = $this->createFirmAndAdmin();

        foreach (['partner', 'cofa', 'accounts'] as $name) {
            $this->assertDatabaseHas('roles', [
                'name' => $name,
                'firm_id' => $firm->id,
                'guard_name' => 'web',
            ]);
            $user = $this->financeUser($firm, $name);
            $this->assertTrue($user->canViewFinances());
            $this->assertTrue($user->hasPermissionTo('view_finances'));
        }

        $lawyer = $this->financeUser($firm, 'lawyer');
        $this->assertFalse($lawyer->canViewFinances());
        $this->assertFalse($lawyer->hasPermissionTo('approve_invoices'));
    }

    public function test_an_employee_can_raise_a_draft_and_see_money_only_on_their_own_matter(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = $this->financeUser($firm, 'lawyer');
        $lawyer->givePermissionTo('view_all_matters');

        $own = Matter::factory()->forFirm($firm, $lawyer)->create(['name' => 'Own file']);
        $this->assignToMatter($lawyer, $own);
        $other = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Someone else']);
        $this->assignToMatter($admin, $other);

        $this->actingAsUser($lawyer)->post('/billing', [
            'matter_id' => $own->id,
            'invoice_number' => 'IGNORED',
            'due_date' => now()->addDays(14)->toDateString(),
            'vat_rate' => 20,
            'line_items' => [[
                'description' => 'Advice',
                'quantity' => 1,
                'unit_rate' => 250,
            ]],
        ])->assertRedirect();

        $draft = Invoice::where('matter_id', $own->id)->first();
        $this->assertNotNull($draft);
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->invoice_number);

        $this->actingAsUser($lawyer)->post('/billing', [
            'matter_id' => $other->id,
            'invoice_number' => 'IGNORED',
            'due_date' => now()->addDays(14)->toDateString(),
            'vat_rate' => 20,
            'line_items' => [[
                'description' => 'Not theirs',
                'quantity' => 1,
                'unit_rate' => 250,
            ]],
        ])->assertForbidden();

        $this->actingAsUser($lawyer)->post("/billing/{$draft->id}/approve")->assertForbidden();

        $this->actingAsUser($lawyer)->get("/matters/{$own->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('viewFinancial', true)
                ->has('ledgerBalances.client')
                ->has('ledgerBalances.office')
                ->where('matter.invoices.0.id', $draft->id));

        $this->actingAsUser($lawyer)->get("/matters/{$own->id}/summary")
            ->assertOk()
            ->assertSee('Client ledger');

        $this->actingAsUser($lawyer)->get("/matters/{$other->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('viewFinancial', false)
                ->where('ledgerBalances', null)
                ->missing('matter.invoices'));

        $this->actingAsUser($lawyer)->get("/matters/{$other->id}/summary")
            ->assertOk()
            ->assertDontSee('Client ledger');

        $otherInvoice = Invoice::factory()->forMatter($other)->create([
            'firm_id' => $firm->id,
            'status' => 'draft',
            'total' => 900,
        ]);
        $this->actingAsUser($lawyer)->get("/billing/{$otherInvoice->id}")->assertForbidden();
        $this->actingAsUser($lawyer)->get("/billing/{$draft->id}")->assertOk();
    }

    public function test_an_employee_cannot_open_firm_wide_finance_and_the_dashboard_hides_money(): void
    {
        [$firm] = $this->createFirmAndAdmin();
        $lawyer = $this->financeUser($firm, 'lawyer');

        foreach ($this->firmFinanceRoutes as $url) {
            $this->actingAsUser($lawyer)->get($url)->assertForbidden();
        }

        $this->actingAsUser($lawyer)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('viewFinancial', false)
                ->missing('stats.total_invoiced')
                ->missing('stats.outstanding_invoices')
                ->where('reconciliationNotice', null)
                ->where('awaitingClientPayments', 0));
    }

    public function test_partner_cofa_and_accounts_can_open_firm_wide_finance(): void
    {
        [$firm] = $this->createFirmAndAdmin();

        foreach (['partner', 'cofa', 'accounts'] as $role) {
            $user = $this->financeUser($firm, $role);
            foreach ($this->firmFinanceRoutes as $url) {
                $this->actingAsUser($user)->get($url)->assertOk();
            }
            $this->actingAsUser($user)->get('/dashboard')
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('viewFinancial', true)
                    ->has('stats.total_invoiced'));
        }
    }

    private function financeUser(mixed $firm, string $role): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => $role]);
        $this->assignFirmRole($user, $role);

        return $user;
    }
}
