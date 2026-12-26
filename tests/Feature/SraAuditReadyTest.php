<?php

namespace Tests\Feature;

use App\Models\BankReconciliation;
use App\Models\ComplianceRegisterEntry;
use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\Firm;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\User;
use App\Services\SraAuditReady\SraAuditReadyDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use ZipArchive;

class SraAuditReadyTest extends TestCase
{
    use RefreshDatabase;

    public function test_addon_defaults_off_and_only_super_admin_can_toggle_it(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->assertFalse((bool) $firm->fresh()->sra_audit_ready_enabled);

        $this->actingAsUser($admin)
            ->put("/superadmin/firms/{$firm->id}/sra-audit-ready", ['enabled' => true])
            ->assertForbidden();

        $super = $this->superAdmin();
        $this->actingAsUser($super)
            ->put("/superadmin/firms/{$firm->id}/sra-audit-ready", ['enabled' => true])
            ->assertRedirect();

        $this->assertTrue((bool) $firm->fresh()->sra_audit_ready_enabled);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'sra_audit_ready_enabled',
            'subject_id' => $firm->id,
        ]);

        $this->actingAsUser($super)
            ->get("/superadmin/firms/{$firm->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('SuperAdmin/Firms/Show')
                ->where('firm.sra_audit_ready_enabled', true));
    }

    public function test_addon_routes_are_hidden_and_forbidden_when_switched_off(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->matter($firm, $admin);

        $this->actingAsUser($admin)->get('/compliance')->assertOk();
        $this->actingAsUser($admin)->get('/compliance/sra-audit-ready')->assertForbidden();
        $this->actingAsUser($admin)->get('/compliance/registers')->assertForbidden();
        $this->actingAsUser($admin)->post('/compliance/sra-audit-ready/export')->assertForbidden();

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Matters/Show')
                ->where('sraStageGuidance', null)
                ->where('auth.user.can_view_sra_audit_ready', false));
    }

    public function test_oversight_roles_can_open_the_dashboard_when_the_addon_is_on(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->enableAddon($firm);

        foreach (['partner', 'cofa', 'accounts'] as $role) {
            $user = $this->roleUser($firm, $role);
            $this->actingAsUser($user)->get('/compliance/sra-audit-ready')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('Compliance/SraAuditReady'));
        }

        $lawyer = $this->roleUser($firm, 'lawyer');
        $this->actingAsUser($lawyer)->get('/compliance/sra-audit-ready')->assertForbidden();
        $this->actingAsUser($admin)->get('/compliance/sra-audit-ready')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Compliance/SraAuditReady')
                ->has('dashboard.items')
                ->has('dashboard.overall')
                ->where('dashboard.honest_note', fn ($note) => str_contains($note, 'does not guarantee SRA compliance')));
    }

    public function test_dashboard_still_returns_full_checklist_for_the_show_more_panel(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->enableAddon($firm);
        $this->matter($firm, $admin);

        $this->actingAsUser($admin)->get('/compliance/sra-audit-ready')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Compliance/SraAuditReady')
                ->has('dashboard.items', 12)
                ->has('dashboard.items.0.tip')
                ->has('dashboard.items.0.citation')
                ->has('dashboard.items.0.rule_url'));
    }

    public function test_live_checklist_flags_reconciliations_residuals_overdrawn_and_file_gaps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'Europe/London'));
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->enableAddon($firm);

        $open = $this->matter($firm, $admin, ['name' => 'Open dummy file', 'opened_at' => now()->subDays(20)]);
        $closed = $this->matter($firm, $admin, ['name' => 'Closed dummy file', 'status' => 'closed', 'closed_at' => now()]);
        $imported = $this->matter($firm, $admin, [
            'name' => 'Imported dummy file',
            'imported_via' => 'bulk_api',
            'imported_at' => now(),
        ]);

        $this->reconcile($firm, $admin, now()->subDays(36));
        $this->posting($firm, $admin, $closed, 'credit', '125.00');
        $this->posting($firm, $admin, $open, 'debit', '40.00');

        $dashboard = app(SraAuditReadyDashboard::class)->build($firm->fresh());
        $byKey = collect($dashboard['items'])->keyBy('key');

        $this->assertSame('red', $dashboard['overall']);
        $this->assertSame('red', $byKey['reconciliations']['status']);
        $this->assertSame('red', $byKey['residual_balances']['status']);
        $this->assertGreaterThan(0, $byKey['residual_balances']['count']);
        $this->assertSame('red', $byKey['overdrawn_ledgers']['status']);
        $this->assertSame('red', $byKey['conflict_checks']['status']);
        $this->assertSame('red', $byKey['aml_cdd']['status']);
        $this->assertSame('amber', $byKey['engagement_letters']['status']);
        $this->assertSame('red', $byKey['file_reviews']['status']);
        $this->assertSame('red', $byKey['imported_matters']['status']);
        $this->assertTrue(collect($byKey['imported_matters']['records'])->contains(
            fn ($row) => str_contains($row['label'], $imported->matter_number)
        ));
        $this->assertStringContainsString('rule 8.3', $byKey['reconciliations']['citation']);
        $this->assertSame('https://www.sra.org.uk/solicitors/standards-regulations/accounts-rules/', $byKey['reconciliations']['rule_url']);

        $this->actingAsUser($admin)->get('/compliance/sra-audit-ready')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('dashboard.overall', 'red')
                ->where('auth.user.can_view_sra_audit_ready', true));

        Carbon::setTestNow();
    }

    public function test_reconciliation_between_28_and_35_days_is_amber(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'Europe/London'));
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->enableAddon($firm);
        $this->matter($firm, $admin);
        $this->reconcile($firm, $admin, now()->subDays(30));

        $item = collect(app(SraAuditReadyDashboard::class)->build($firm)['items'])->firstWhere('key', 'reconciliations');
        $this->assertSame('amber', $item['status']);

        Carbon::setTestNow();
    }

    public function test_registers_can_be_recorded_resolved_signed_off_and_audited(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->enableAddon($firm);
        $matter = $this->matter($firm, $admin);

        $this->actingAsUser($admin)->post('/compliance/registers', [
            'type' => 'breach',
            'title' => 'Dummy client account breach',
            'details' => 'A dummy shortage was identified and replaced.',
            'occurred_on' => '2026-12-01',
            'matter_id' => $matter->id,
        ])->assertRedirect();

        $entry = ComplianceRegisterEntry::where('firm_id', $firm->id)->firstOrFail();
        $this->assertSame('open', $entry->status);
        $this->assertDatabaseHas('activity_log', ['description' => 'compliance_register_recorded', 'subject_id' => $entry->id]);

        $this->actingAsUser($admin)->post("/compliance/registers/{$entry->id}/resolve", [
            'resolution_notes' => 'Shortage replaced on the client account.',
        ])->assertRedirect();
        $this->assertSame('resolved', $entry->fresh()->status);

        $this->actingAsUser($admin)->post("/compliance/registers/{$entry->id}/sign-off", [
            'sign_off_name' => 'Alex Cofa',
            'resolution_notes' => 'COFA reviewed and signed off.',
        ])->assertRedirect();
        $this->assertSame('signed_off', $entry->fresh()->status);
        $this->assertDatabaseHas('activity_log', ['description' => 'compliance_register_signed_off', 'subject_id' => $entry->id]);

        foreach (['complaint', 'undertaking'] as $type) {
            $this->actingAsUser($admin)->post('/compliance/registers', [
                'type' => $type,
                'title' => 'Dummy '.$type,
                'details' => 'Dummy register details for '.$type,
                'occurred_on' => '2026-12-02',
            ])->assertRedirect();
        }

        $this->actingAsUser($admin)->get('/compliance/registers?type=complaint')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Compliance/Registers')
                ->where('type', 'complaint')
                ->where('counts.breach', 1)
                ->where('counts.complaint', 1)
                ->where('counts.undertaking', 1));
    }

    public function test_stage_guidance_is_shown_only_when_the_addon_is_on(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->matter($firm, $admin, ['opened_at' => now()->subDay()]);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sraStageGuidance', null));

        $this->enableAddon($firm);
        $admin->unsetRelation('firm');

        $this->actingAsUser($admin->fresh())->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sraStageGuidance.stage', 'Intake')
                ->has('sraStageGuidance.items'));
    }

    public function test_audit_pack_zip_contains_pdf_csvs_and_is_logged(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['sra_number' => '998877']);
        $this->enableAddon($firm);
        $contact = Contact::factory()->forFirm($firm)->create(['reference' => 'CL-0001', 'last_name' => 'Khan']);
        $matter = $this->matter($firm, $admin);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $this->reconcile($firm, $admin, now()->subDays(10));
        ComplianceRegisterEntry::create([
            'firm_id' => $firm->id,
            'type' => 'complaint',
            'title' => 'Dummy complaint',
            'details' => 'Dummy complaint details',
            'status' => 'open',
            'recorded_by' => $admin->id,
            'occurred_on' => now()->toDateString(),
        ]);

        $response = $this->actingAsUser($admin)->post('/compliance/sra-audit-ready/export', [
            'from' => now()->subYear()->toDateString(),
            'to' => now()->toDateString(),
        ]);
        $response->assertOk();
        $this->assertStringContainsString('application/zip', (string) $response->headers->get('content-type'));

        $tmp = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        foreach ([
            '00-SRA-Audit-Ready-Summary.pdf',
            '01-matters-compliance-checklist.csv',
            '02-client-account-reconciliations.csv',
            '03-client-balances-and-residuals.csv',
            '04-breaches-complaints-undertakings.csv',
            '05-audit-trail.csv',
        ] as $name) {
            $this->assertNotFalse($zip->locateName($name), $name.' missing from the pack');
        }
        $pdf = $zip->getFromName('00-SRA-Audit-Ready-Summary.pdf');
        $this->assertNotFalse($pdf);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(100, strlen($pdf));

        $mattersCsv = $zip->getFromName('01-matters-compliance-checklist.csv');
        $this->assertStringContainsString('client_ref,matter_ref,matter_name,status,stage,import_source,conflict_check,aml_id,client_care_letter,letter_of_authority,file_review,last_client_update_at,client_update_status,missing_items', $mattersCsv);
        $this->assertStringContainsString($matter->matter_number, $mattersCsv);

        $reconCsv = $zip->getFromName('02-client-account-reconciliations.csv');
        $this->assertStringContainsString('reconciliation_date,as_at_date,bank_statement_balance', $reconCsv);

        $balancesCsv = $zip->getFromName('03-client-balances-and-residuals.csv');
        $this->assertStringContainsString('overdrawn,residual_on_closed_or_dormant', $balancesCsv);

        $registerCsv = $zip->getFromName('04-breaches-complaints-undertakings.csv');
        $this->assertStringContainsString('Dummy complaint', $registerCsv);

        $auditCsv = $zip->getFromName('05-audit-trail.csv');
        $this->assertStringContainsString('when,who,event,subject_type,subject_id', $auditCsv);
        $zip->close();

        $this->assertDatabaseHas('activity_log', [
            'description' => 'sra_audit_pack_exported',
            'subject_id' => $firm->id,
        ]);
    }

    public function test_firm_a_cannot_see_or_export_firm_b_audit_ready_data(): void
    {
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $this->enableAddon($firmA);
        $this->enableAddon($firmB);

        $entryB = ComplianceRegisterEntry::create([
            'firm_id' => $firmB->id,
            'type' => 'breach',
            'title' => 'Firm B secret breach',
            'details' => 'Must not leak',
            'status' => 'open',
            'recorded_by' => $adminB->id,
            'occurred_on' => now()->toDateString(),
        ]);

        $this->actingAsUser($adminA)->get('/compliance/registers')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('entries', fn ($rows) => collect($rows)->pluck('title')->doesntContain('Firm B secret breach')));

        $this->actingAsUser($adminA)->post("/compliance/registers/{$entryB->id}/resolve", [
            'resolution_notes' => 'Trying to resolve another firm entry',
        ])->assertNotFound();

        $response = $this->actingAsUser($adminA)->post('/compliance/sra-audit-ready/export', [
            'from' => now()->subYear()->toDateString(),
            'to' => now()->toDateString(),
        ]);
        $response->assertOk();
        $tmp = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($tmp);
        $this->assertStringNotContainsString('Firm B secret breach', (string) $zip->getFromName('04-breaches-complaints-undertakings.csv'));
        $zip->close();
    }

    private function enableAddon(Firm $firm): void
    {
        $firm->forceFill(['sra_audit_ready_enabled' => true])->save();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'firm_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function roleUser(Firm $firm, string $role): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => $role]);
        $this->assignFirmRole($user, $role);

        return $user;
    }

    private function matter(Firm $firm, User $user, array $attrs = []): Matter
    {
        $matter = Matter::factory()->forFirm($firm, $user)->create($attrs);
        $this->assignToMatter($user, $matter);

        return $matter;
    }

    private function reconcile(Firm $firm, User $user, ?Carbon $when = null): void
    {
        $when ??= now();
        BankReconciliation::create([
            'firm_id' => $firm->id,
            'as_at_date' => $when->toDateString(),
            'reconciliation_date' => $when->toDateString(),
            'paper_statement_balance' => 0,
            'system_cash_sheet_balance' => 0,
            'aggregate_client_ledger_balance' => 0,
            'discrepancy' => 0,
            'status' => 'balanced',
            'workflow_status' => 'signed_off',
            'signed_off_at' => $when,
            'signed_off_by' => $user->id,
            'sign_off_name' => $user->full_name,
            'performed_by' => $user->id,
        ]);
    }

    private function posting(Firm $firm, User $user, Matter $matter, string $entry, string $amount): void
    {
        $tx = FinancialTransaction::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Dummy posting',
            'reference' => 'TEST',
            'transaction_type' => $entry === 'credit' ? 'client_receipt' : 'client_payment',
            'created_by' => $user->id,
        ]);
        LedgerPosting::create([
            'firm_id' => $firm->id,
            'transaction_id' => $tx->id,
            'matter_id' => $matter->id,
            'account_type' => 'matter_client',
            'entry_type' => $entry,
            'amount' => $amount,
            'value_date' => now()->toDateString(),
        ]);
    }
}
