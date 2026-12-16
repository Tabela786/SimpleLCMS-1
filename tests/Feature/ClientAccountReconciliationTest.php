<?php

namespace Tests\Feature;

use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\ReconciliationCashItem;
use App\Models\ReconciliationMatch;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Support\BankStatementCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Client-account reconciliation on the existing reconciliation screen:
 * manual tick-off, optional CSV, three-way check, locked sign-off.
 */
class ClientAccountReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function ledger(string $firmId, string $userId): LedgerService
    {
        return new LedgerService($firmId, $userId);
    }

    private function lawyer($firm, bool $manage = false, bool $sign = false): User
    {
        $user = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($user, 'lawyer');
        if ($manage) {
            $this->grantFinances($user, true);
        }
        if ($sign) {
            $user->givePermissionTo('sign_reconciliation');
        }

        return $user->fresh();
    }

    private function receipt(LedgerService $svc, string $matterId, string $amount, string $reference, ?string $date = null): void
    {
        $svc->recordClientReceipt([
            'matter_id' => $matterId,
            'transaction_date' => $date ?? now()->toDateString(),
            'narrative' => 'Client money received',
            'reference' => $reference,
            'amount' => $amount,
        ]);
    }

    private function payment(LedgerService $svc, string $matterId, string $amount, string $reference): void
    {
        $svc->recordClientPayment([
            'matter_id' => $matterId,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Cheque payment',
            'reference' => $reference,
            'amount' => $amount,
        ]);
    }

    private function prepare(User $user, string $balance = '0.00'): string
    {
        $this->actingAsUser($user)
            ->post('/ledger/reconciliations/prepare', [
                'as_at_date' => now()->toDateString(),
                'paper_statement_balance' => $balance,
            ])
            ->assertRedirect();

        return BankReconciliation::where('workflow_status', 'draft')->value('id');
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'statement.csv',
            "Date,Description,Money In,Money Out,Balance\n".$body
        );
    }

    public function test_manual_reconciliation_without_a_file_can_be_signed_off(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $svc = $this->ledger($firm->id, $admin->id);
        $this->receipt($svc, $matter->id, '500.00', 'REF-1001');
        $this->payment($svc, $matter->id, '100.00', '100234');

        $id = $this->prepare($admin, '400.00');
        $items = ReconciliationCashItem::where('bank_reconciliation_id', $id)->get();
        $this->assertCount(2, $items);

        foreach ($items as $item) {
            $this->actingAsUser($admin)
                ->post("/ledger/reconciliations/{$id}/items/{$item->id}/tick", ['cleared' => 1])
                ->assertRedirect();
        }

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", [
                'name' => 'Malik Khan',
                'comment' => 'Agreed. No difference.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $record = BankReconciliation::find($id);
        $this->assertSame('signed_off', $record->workflow_status);
        $this->assertSame('balanced', $record->status);
        $this->assertSame('400.00', $record->adjusted_bank_balance);
        $this->assertSame('400.00', $record->system_cash_sheet_balance);
        $this->assertSame('400.00', $record->aggregate_client_ledger_balance);
        $this->assertSame('0.00', $record->bank_cash_difference);
        $this->assertSame('0.00', $record->cash_ledger_difference);
        $this->assertSame('Malik Khan', $record->sign_off_name);
        $this->assertNotNull($record->signed_off_at);
        Mail::assertNothingSent();

        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_prepared', 'subject_id' => $id]);
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_item_ticked', 'subject_id' => $id]);
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_signed_off', 'subject_id' => $id]);
    }

    public function test_unticked_item_needs_a_reason_and_sign_off_then_locks_the_record(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $svc = $this->ledger($firm->id, $admin->id);
        $this->receipt($svc, $matter->id, '500.00', 'REF-1001');
        $this->payment($svc, $matter->id, '100.00', '100234');

        // Bank still shows £500 because the £100 cheque has not cleared.
        $id = $this->prepare($admin, '500.00');
        $receipt = ReconciliationCashItem::where('bank_reconciliation_id', $id)->where('entry_type', 'debit')->first();
        $cheque = ReconciliationCashItem::where('bank_reconciliation_id', $id)->where('entry_type', 'credit')->first();
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/items/{$receipt->id}/tick", ['cleared' => 1]);

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'Trying early'])
            ->assertSessionHasErrors('sign_off');
        $this->assertSame('draft', BankReconciliation::find($id)->workflow_status);

        $this->actingAsUser($admin)
            ->put("/ledger/reconciliations/{$id}/items/{$cheque->id}/explanation", [
                'explanation' => 'Cheque 100234 not yet cleared.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'Cheque outstanding.'])
            ->assertSessionHasNoErrors();

        $record = BankReconciliation::find($id);
        $this->assertSame('signed_off', $record->workflow_status);
        $this->assertSame('0.00', $record->bank_cash_difference);
        // Statement £500, less the unticked £100 cheque, comes back to the £400 cash book.
        $this->assertSame('500.00', $record->paper_statement_balance);
        $this->assertSame('400.00', $record->adjusted_bank_balance);

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/items/{$cheque->id}/tick", ['cleared' => 1])
            ->assertSessionHasErrors('reconciliation');
        $this->actingAsUser($admin)
            ->put("/ledger/reconciliations/{$id}", [
                'as_at_date' => now()->toDateString(),
                'paper_statement_balance' => '1.00',
            ])
            ->assertSessionHasErrors('reconciliation');
        $this->assertSame('500.00', BankReconciliation::find($id)->paper_statement_balance);
    }

    public function test_planted_difference_is_shown_and_blocks_sign_off_until_explained(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($this->ledger($firm->id, $admin->id), $matter->id, '400.00', 'REF-9');

        $id = $this->prepare($admin, '390.00');
        $item = ReconciliationCashItem::where('bank_reconciliation_id', $id)->first();
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/items/{$item->id}/tick", ['cleared' => 1]);

        $this->actingAsUser($admin)->get("/ledger/reconciliations/{$id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('reconciliation.bank_cash_difference', '-10.00')
                ->where('reconciliation.cash_ledger_difference', '0.00')
                ->where('reconciliation.sign_off_blockers', fn ($blockers) => collect($blockers)->contains(
                    fn ($line) => str_contains($line, 'does not equal the cash book')
                )));

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'Not yet'])
            ->assertSessionHasErrors('sign_off');

        $this->actingAsUser($admin)->put("/ledger/reconciliations/{$id}/differences", [
            'bank_difference_explanation' => '£10 bank charge not yet in the cash book.',
        ])->assertSessionHasNoErrors();

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'Difference explained.'])
            ->assertSessionHasNoErrors();

        $record = BankReconciliation::find($id);
        $this->assertSame('signed_off', $record->workflow_status);
        $this->assertSame('discrepancy_found', $record->status);
        $this->assertSame('-10.00', $record->bank_cash_difference);
    }

    public function test_overdrawn_client_ledger_is_flagged(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $txn = $this->ledger($firm->id, $admin->id)->recordClientReceipt([
            'matter_id' => $matter->id,
            'transaction_date' => now()->toDateString(),
            'narrative' => 'Receipt',
            'reference' => 'REF-1',
            'amount' => '100.00',
        ]);
        LedgerPosting::create([
            'firm_id' => $firm->id,
            'transaction_id' => $txn->id,
            'matter_id' => $matter->id,
            'account_type' => 'matter_client',
            'entry_type' => 'debit',
            'amount' => '150.00',
            'value_date' => now()->toDateString(),
        ]);

        $id = $this->prepare($admin, '100.00');

        $this->actingAsUser($admin)->get("/ledger/reconciliations/{$id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('reconciliation.overdrawn.0.balance', '-50.00')
                ->where('reconciliation.sign_off_blockers', fn ($blockers) => collect($blockers)->contains(
                    fn ($line) => str_contains($line, 'overdrawn')
                )));
    }

    public function test_dummy_csv_matches_and_can_be_undone_and_a_repeat_is_refused(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($this->ledger($firm->id, $admin->id), $matter->id, '500.00', 'REF-1001');

        $id = $this->prepare($admin, '500.00');
        $date = now()->format('d.m.Y');
        $file = $this->csv("{$date},BACS receipt REF-1001 A. Example,500.00,,500.00\n");

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/statement", ['statement' => $file])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $item = ReconciliationCashItem::where('bank_reconciliation_id', $id)->first();
        $this->assertTrue($item->fresh()->cleared);
        $this->assertSame(1, BankStatementLine::where('bank_reconciliation_id', $id)->count());
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_statement_uploaded', 'subject_id' => $id]);
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_auto_matched', 'subject_id' => $id]);

        $match = ReconciliationMatch::where('bank_reconciliation_id', $id)->first();
        $this->actingAsUser($admin)
            ->delete("/ledger/reconciliations/{$id}/matches/{$match->id}")
            ->assertRedirect();
        $this->assertFalse($item->fresh()->cleared);
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_unmatched', 'subject_id' => $id]);

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/statement", [
                'statement' => $this->csv("{$date},BACS receipt REF-1001 A. Example,500.00,,500.00\n"),
            ])
            ->assertSessionHasErrors('statement');

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/statement", [
                'statement' => UploadedFile::fake()->create('statement.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            ])
            ->assertSessionHasErrors('statement');
    }

    public function test_a_split_payment_can_be_matched_by_hand(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matterA = Matter::factory()->forFirm($firm, $admin)->create();
        $matterB = Matter::factory()->forFirm($firm, $admin)->create();
        $svc = $this->ledger($firm->id, $admin->id);
        $this->receipt($svc, $matterA->id, '100.00', 'PART-A');
        $this->receipt($svc, $matterB->id, '200.00', 'PART-B');

        $id = $this->prepare($admin, '300.00');
        $date = now()->format('d.m.Y');
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/statement", [
            'statement' => $this->csv("{$date},One bank receipt covering two matters,300.00,,300.00\n"),
        ])->assertSessionHasNoErrors();

        $line = BankStatementLine::where('bank_reconciliation_id', $id)->first();
        $items = ReconciliationCashItem::where('bank_reconciliation_id', $id)->orderBy('amount')->get();
        $this->assertFalse((bool) $items[0]->cleared);

        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/matches", [
            'statement_line_id' => $line->id,
            'cash_item_id' => $items[0]->id,
            'amount' => '100.00',
        ])->assertSessionHasNoErrors();
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/matches", [
            'statement_line_id' => $line->id,
            'cash_item_id' => $items[1]->id,
            'amount' => '200.00',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($items[0]->fresh()->cleared);
        $this->assertTrue($items[1]->fresh()->cleared);
        $this->assertDatabaseHas('activity_log', ['description' => 'reconciliation_matched', 'subject_id' => $id]);

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'Split receipt agreed.'])
            ->assertSessionHasNoErrors();
        $this->assertSame('balanced', BankReconciliation::find($id)->status);
    }

    public function test_shipped_dummy_file_reads_dates_amounts_and_balances(): void
    {
        $contents = (string) file_get_contents(resource_path('samples/metro-bank-client-account-dummy.csv'));
        $table = BankStatementCsv::table($contents);
        $mapping = BankStatementCsv::guessMapping($table['headers']);
        $this->assertNotNull($mapping);
        $parsed = BankStatementCsv::mapRows($table['rows'], $mapping, '2026-12-16');

        $this->assertCount(4, $parsed['lines']);
        $this->assertSame('2026-12-01', $parsed['lines'][0]['line_date']);
        $this->assertSame('1500.00', $parsed['lines'][0]['money_in']);
        $this->assertSame('250.00', $parsed['lines'][1]['money_out']);
        $this->assertSame('1558.50', $parsed['closing_balance']);
        $this->assertSame([], $parsed['warnings']);
    }

    public function test_permissions_separate_view_prepare_and_sign_off(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($this->ledger($firm->id, $admin->id), $matter->id, '20.00', 'REF-20');
        $id = $this->prepare($admin, '20.00');
        $item = ReconciliationCashItem::where('bank_reconciliation_id', $id)->first();
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/items/{$item->id}/tick", ['cleared' => 1]);

        $stranger = $this->lawyer($firm);
        $this->actingAsUser($stranger)->get('/ledger/reconciliations')->assertForbidden();
        $this->actingAsUser($stranger)->get("/ledger/reconciliations/{$id}")->assertForbidden();
        $this->actingAsUser($stranger)->post('/ledger/reconciliations/prepare', [
            'as_at_date' => now()->toDateString(),
            'paper_statement_balance' => '0',
        ])->assertForbidden();

        $viewer = $this->lawyer($firm);
        $this->grantFinances($viewer);
        $viewer = $viewer->fresh();
        $this->actingAsUser($viewer)->get("/ledger/reconciliations/{$id}")->assertOk();
        $this->actingAsUser($viewer)->post("/ledger/reconciliations/{$id}/items/{$item->id}/tick", ['cleared' => 0])->assertForbidden();
        $this->actingAsUser($viewer)->post("/ledger/reconciliations/{$id}/sign-off", [
            'name' => 'Viewer', 'comment' => 'No',
        ])->assertForbidden();

        $bookkeeper = $this->lawyer($firm, true);
        $this->actingAsUser($bookkeeper)->post("/ledger/reconciliations/{$id}/sign-off", [
            'name' => 'Bookkeeper', 'comment' => 'I prepared it',
        ])->assertForbidden();

        $cofa = $this->lawyer($firm, false, true);
        $this->grantFinances($cofa);
        $cofa = $cofa->fresh();
        $this->actingAsUser($cofa)->post('/ledger/reconciliations/prepare', [
            'as_at_date' => now()->toDateString(),
            'paper_statement_balance' => '20',
        ])->assertForbidden();
        $this->actingAsUser($cofa)->post("/ledger/reconciliations/{$id}/sign-off", [
            'name' => 'The COFA', 'comment' => 'Signed.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('The COFA', BankReconciliation::find($id)->sign_off_name);
    }

    public function test_another_firm_cannot_see_or_change_the_reconciliation(): void
    {
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $id = $this->prepare($adminA, '0.00');

        $this->actingAsUser($adminB)->get("/ledger/reconciliations/{$id}")->assertNotFound();
        $this->actingAsUser($adminB)->post("/ledger/reconciliations/{$id}/sign-off", [
            'name' => 'Intruder', 'comment' => 'No',
        ])->assertNotFound();
        $this->actingAsUser($adminB)->get('/ledger/reconciliations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('reconciliations.data', []));
        $this->assertSame(0, BankReconciliation::where('firm_id', $firmB->id)->count());
    }

    public function test_cleared_items_do_not_come_back_on_the_next_reconciliation(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $svc = $this->ledger($firm->id, $admin->id);
        $this->receipt($svc, $matter->id, '80.00', 'OLD');
        $this->receipt($svc, $matter->id, '20.00', 'OPEN');

        // The £20 receipt is not on the statement, so the bank shows £80.
        $id = $this->prepare($admin, '80.00');
        $old = ReconciliationCashItem::where('bank_reconciliation_id', $id)->where('reference', 'OLD')->first();
        $open = ReconciliationCashItem::where('bank_reconciliation_id', $id)->where('reference', 'OPEN')->first();
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/items/{$old->id}/tick", ['cleared' => 1]);
        $this->actingAsUser($admin)->put("/ledger/reconciliations/{$id}/items/{$open->id}/explanation", [
            'explanation' => 'Still to appear on the statement.',
        ]);
        $this->actingAsUser($admin)->post("/ledger/reconciliations/{$id}/sign-off", [
            'name' => 'Malik Khan', 'comment' => 'One item still open.',
        ])->assertSessionHasNoErrors();

        $this->receipt($svc, $matter->id, '5.00', 'NEW');
        $next = $this->prepare($admin, '25.00');
        $references = ReconciliationCashItem::where('bank_reconciliation_id', $next)->pluck('reference')->all();
        $this->assertNotContains('OLD', $references);
        $this->assertContains('OPEN', $references);
        $this->assertContains('NEW', $references);
    }

    public function test_quick_balance_check_still_works_and_cannot_be_edited_as_a_sign_off(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->receipt($this->ledger($firm->id, $admin->id), $matter->id, '700.00', 'REF-7');

        $this->actingAsUser($admin)
            ->post('/ledger/reconciliations', [
                'as_at_date' => now()->toDateString(),
                'paper_statement_balance' => '700.00',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $record = BankReconciliation::where('workflow_status', 'snapshot')->first();
        $this->assertNotNull($record);
        $this->assertSame('balanced', $record->status);

        $this->actingAsUser($admin)
            ->post("/ledger/reconciliations/{$record->id}/sign-off", ['name' => 'Malik Khan', 'comment' => 'No'])
            ->assertSessionHasErrors('reconciliation');
        $this->assertNull($record->fresh()->signed_off_at);
    }

    public function test_overdue_warning_shows_only_to_people_who_can_see_accounts(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $staff = $this->lawyer($firm);

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'reconciliationNotice',
                fn ($notice) => is_string($notice) && str_contains($notice, 'has not been signed off')
            ));
        $this->actingAsUser($staff)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('reconciliationNotice', null));

        BankReconciliation::create([
            'firm_id' => $firm->id,
            'as_at_date' => now()->subDays(40)->toDateString(),
            'reconciliation_date' => now()->subDays(36)->toDateString(),
            'paper_statement_balance' => '0.00',
            'system_cash_sheet_balance' => '0.00',
            'aggregate_client_ledger_balance' => '0.00',
            'discrepancy' => '0.00',
            'status' => 'balanced',
            'workflow_status' => 'signed_off',
            'performed_by' => $admin->id,
            'signed_off_by' => $admin->id,
            'signed_off_at' => now()->startOfDay()->subDays(36),
            'sign_off_name' => 'Malik Khan',
            'sign_off_comment' => 'Old sign-off',
        ]);

        $this->actingAsUser($admin)->get('/ledger/reconciliations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'attention',
                fn ($notice) => is_string($notice) && str_contains($notice, 'overdue')
            ));

        BankReconciliation::query()->update(['signed_off_at' => now()->startOfDay()->subDays(35)]);
        $this->actingAsUser($admin)->get('/ledger/reconciliations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('attention', null));
    }

    public function test_pdf_downloads_for_a_reconciliation(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $id = $this->prepare($admin, '0.00');

        $response = $this->actingAsUser($admin)->get("/ledger/reconciliations/{$id}/pdf");
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}
