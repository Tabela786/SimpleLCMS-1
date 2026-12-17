<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\FinancialTransaction;
use App\Models\ImportBatch;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TrustEntry;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DataImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_templates_download_with_headers_instructions_and_dummy_rows(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $xlsx = $this->actingAsUser($admin)->get('/settings/import/templates/contacts?format=xlsx');
        $xlsx->assertOk();
        $xlsx->assertDownload('clients-template.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $xlsx->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
                if (count($rows) >= 4) {
                    break;
                }
            }
            $sheets[$sheet->getName()] = $rows;
        }
        $reader->close();
        @unlink($path);

        $this->assertArrayHasKey('Data', $sheets);
        $this->assertArrayHasKey('Instructions', $sheets);
        $this->assertSame('reference', $sheets['Data'][0][0]);
        $this->assertStringStartsWith('#', (string) $sheets['Data'][1][0]);
        $this->assertContains('CLI-0001', $sheets['Data'][2]);
        $instructionText = strtolower(implode(' ', array_map(
            fn (array $row) => implode(' ', array_map('strval', $row)),
            $sheets['Instructions'],
        )));
        $this->assertStringContainsString('made up', $instructionText);

        $csv = $this->actingAsUser($admin)->get('/settings/import/templates/matters?format=csv');
        $csv->assertOk();
        $csv->assertDownload('matters-template.csv');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('client_reference', $body);
        $this->assertStringContainsString('# Delete this row', $body);
        $this->assertStringContainsString('MAT-0045', $body);

        $this->actingAsUser($admin)->get('/settings/import/templates/tasks?format=csv')->assertOk();
        $this->actingAsUser($admin)->get('/settings/import/templates/time_entries?format=csv')->assertOk();
        $this->actingAsUser($admin)->get('/settings/import/templates/opening_balances?format=csv')->assertOk();
    }

    public function test_validation_errors_are_reported_per_row(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        Matter::factory()->forFirm($firm, $admin)->create(['matter_number' => 'MAT-0001']);

        $csv = "matter_reference,title\n".str_repeat("\n", 10)."MAT-0045,Nowhere\n";
        $batch = $this->upload($admin, 'tasks', $csv);
        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/check")->assertRedirect();

        $batch->refresh();
        $this->assertSame(0, Task::where('firm_id', $firm->id)->count());
        $message = $batch->rowResults()->where('status', 'failed')->value('message');
        $this->assertSame('Row 12: matter reference MAT-0045 not found.', $message);
    }

    public function test_dry_run_saves_nothing_and_import_stays_inside_the_firm(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$other, $otherAdmin] = $this->createFirmAndAdmin();
        $csv = "reference,type,first_name,last_name,email\n# example\nCLI-0001,individual,Jane,Smith,jane.smith@example.com\n";

        $batch = $this->upload($admin, 'contacts', $csv);
        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/run", ['dry_run' => true])->assertRedirect();

        $batch->refresh();
        $this->assertTrue($batch->dry_run);
        $this->assertSame(1, $batch->created_count);
        $this->assertSame(0, Contact::where('firm_id', $firm->id)->count());
        $this->assertSame(0, $batch->records()->count());

        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/run", ['confirm' => true])->assertRedirect();
        $batch->refresh();
        $this->assertFalse($batch->dry_run);
        $this->assertSame(1, Contact::where('firm_id', $firm->id)->count());
        $this->assertSame(0, Contact::where('firm_id', $other->id)->count());
        $this->assertDatabaseHas('contacts', [
            'firm_id' => $firm->id,
            'reference' => 'CLI-0001',
            'email' => 'jane.smith@example.com',
        ]);
        $this->assertDatabaseHas('activity_log', ['description' => 'Completed a data import']);

        $this->actingAsUser($otherAdmin)->get('/settings/import')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('batches', fn ($rows) => collect($rows)->pluck('id')->doesntContain($batch->id)));
        $this->actingAsUser($otherAdmin)->get("/settings/import/{$batch->id}")->assertNotFound();
    }

    public function test_duplicates_are_skipped_by_default_and_nothing_is_deleted(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $csv = "reference,type,first_name,last_name,email\nCLI-0001,individual,Jane,Smith,jane.smith@example.com\n";
        $first = $this->upload($admin, 'contacts', $csv);
        $this->actingAsUser($admin)->post("/settings/import/{$first->id}/run", ['confirm' => true]);

        $second = $this->upload($admin, 'contacts', $csv);
        $this->actingAsUser($admin)->post("/settings/import/{$second->id}/run", ['confirm' => true]);
        $second->refresh();

        $this->assertSame(1, Contact::where('firm_id', $firm->id)->count());
        $this->assertSame(0, $second->created_count);
        $this->assertSame(1, $second->skipped_count);
        $this->assertStringContainsString('already exists', (string) $second->rowResults()->value('message'));
    }

    public function test_undo_removes_only_unchanged_records_from_that_batch(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $csv = implode("\n", [
            'reference,type,first_name,last_name,email',
            'CLI-0001,individual,Jane,Smith,jane.smith@example.com',
            'CLI-0002,individual,John,Smith,john.smith@example.com',
        ]);
        $batch = $this->upload($admin, 'contacts', $csv);
        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/run", ['confirm' => true]);

        $changed = Contact::where('reference', 'CLI-0001')->firstOrFail();
        $changed->first_name = 'Janet';
        $changed->save();

        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/undo")->assertRedirect();

        $this->assertNotNull(Contact::where('reference', 'CLI-0001')->first());
        $this->assertNull(Contact::withTrashed()->where('reference', 'CLI-0002')->first());
        $batch->refresh();
        $this->assertNotNull($batch->undone_at);
        $this->assertNotEmpty($batch->undo_notes);
        $this->assertStringContainsString('CLI-0001', $batch->undo_notes[0]);
    }

    public function test_opening_balances_never_modify_existing_ledger_entries(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['matter_number' => 'MAT-0045']);
        $existing = (new LedgerService($firm->id, $admin->id))->recordClientReceipt([
            'matter_id' => $matter->id,
            'transaction_date' => '2026-01-15',
            'narrative' => 'Client receipt already on the ledger',
            'reference' => 'BACS-1',
            'amount' => '80.00',
        ]);
        $before = [
            'narrative' => $existing->narrative,
            'reference' => $existing->reference,
            'updated_at' => $existing->fresh()->updated_at?->toJSON(),
        ];
        $postingBefore = LedgerPosting::where('transaction_id', $existing->id)->orderBy('account_type')->get()
            ->map(fn ($posting) => [$posting->account_type, $posting->entry_type, (string) $posting->amount, (string) $posting->balance_after])
            ->all();
        $trustBefore = TrustEntry::where('reference', 'BACS-1')->firstOrFail()->only(['amount', 'description', 'balance_after']);

        $csv = "matter_reference,date,amount,narrative\nMAT-0045,01.03.2026,1500.00,Brought forward\n";
        $batch = $this->upload($admin, 'opening_balances', $csv, 'update');
        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/run", ['confirm' => true]);

        $existing->refresh();
        $this->assertSame($before['narrative'], $existing->narrative);
        $this->assertSame($before['reference'], $existing->reference);
        $this->assertSame($before['updated_at'], $existing->updated_at?->toJSON());
        $postingAfter = LedgerPosting::where('transaction_id', $existing->id)->orderBy('account_type')->get()
            ->map(fn ($posting) => [$posting->account_type, $posting->entry_type, (string) $posting->amount, (string) $posting->balance_after])
            ->all();
        $this->assertSame($postingBefore, $postingAfter);
        $this->assertSame($trustBefore, TrustEntry::where('reference', 'BACS-1')->firstOrFail()->only(['amount', 'description', 'balance_after']));

        $opening = FinancialTransaction::where('matter_id', $matter->id)->where('id', '!=', $existing->id)->firstOrFail();
        $this->assertStringStartsWith('Opening balance', $opening->narrative);
        $this->assertSame(2, LedgerPosting::where('transaction_id', $opening->id)->count());

        $again = $this->upload($admin, 'opening_balances', $csv, 'update');
        $this->actingAsUser($admin)->post("/settings/import/{$again->id}/run", ['confirm' => true]);
        $again->refresh();
        $this->assertSame(0, $again->created_count);
        $this->assertSame(1, $again->skipped_count);
        $this->assertSame(2, FinancialTransaction::where('matter_id', $matter->id)->count());
        $this->assertStringContainsString('never changed', (string) $again->rowResults()->value('message'));
    }

    public function test_revoked_token_is_refused_and_another_firms_token_cannot_see_or_change_its_data(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$other, $otherAdmin] = $this->createFirmAndAdmin();
        Contact::factory()->forFirm($other)->create(['reference' => 'CLI-0001', 'email' => 'other@example.com', 'name' => 'Other Firm Client']);

        $plain = null;
        $this->actingAsUser($admin)->post('/settings/import/tokens', ['name' => 'Old system'])->assertRedirect('/settings/import/guide');
        $this->actingAsUser($admin)->get('/settings/import/guide')->assertInertia(function ($page) use (&$plain) {
            $page->where('newToken', function ($value) use (&$plain) {
                $plain = $value;

                return is_string($value) && strlen($value) > 20;
            });
        });

        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->postJson('/api/v1/import/contacts', [
            'dry_run' => true,
            'records' => [[
                'reference' => 'CLI-0001',
                'type' => 'individual',
                'first_name' => 'Jane',
                'last_name' => 'Smith',
                'email' => 'jane.smith@example.com',
            ]],
        ])->assertOk()->assertJsonPath('dry_run', true)->assertJsonPath('created', 1);
        $this->assertSame(0, Contact::acrossAllFirms()->where('firm_id', $firm->id)->count());
        $this->assertSame('Other Firm Client', Contact::acrossAllFirms()->where('firm_id', $other->id)->where('reference', 'CLI-0001')->value('name'));

        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->postJson('/api/v1/import/contacts', [
            'records' => [[
                'reference' => 'CLI-0009',
                'type' => 'individual',
                'first_name' => 'Jane',
                'last_name' => 'Smith',
                'email' => 'jane.smith@example.com',
            ]],
        ])->assertOk()->assertJsonPath('created', 1);

        $this->assertSame(1, Contact::acrossAllFirms()->where('firm_id', $firm->id)->count());
        $this->assertSame(1, Contact::acrossAllFirms()->where('firm_id', $other->id)->count());
        $this->assertSame($firm->id, Contact::acrossAllFirms()->where('reference', 'CLI-0009')->value('firm_id'));

        $batch = ImportBatch::where('firm_id', $firm->id)->where('source', 'api')->latest('created_at')->firstOrFail();
        $this->actingAsUser($otherAdmin)->get("/settings/import/{$batch->id}")->assertNotFound();

        $tokenId = $admin->fresh()->tokens()->firstOrFail()->id;
        $this->actingAsUser($admin)->delete("/settings/import/tokens/{$tokenId}")
            ->assertRedirect('/settings/import/guide');
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->postJson('/api/v1/import/contacts', [
            'records' => [[
                'reference' => 'CLI-0010',
                'type' => 'individual',
                'first_name' => 'No',
                'last_name' => 'Entry',
                'email' => 'no.entry@example.com',
            ]],
        ])->assertUnauthorized();
        $this->assertNull(Contact::acrossAllFirms()->where('reference', 'CLI-0010')->first());
    }

    public function test_non_admin_cannot_import_and_opening_balances_need_the_accounts_permission(): void
    {
        [$firm, $lawyer] = $this->createFirmAndUser();
        $this->actingAsUser($lawyer)->get('/settings/import')->assertForbidden();
        $this->actingAsUser($lawyer)->post('/settings/import/tokens', ['name' => 'Nope'])->assertForbidden();
        $this->actingAsUser($lawyer)->get('/settings/import/templates/contacts?format=csv')->assertForbidden();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $role = Role::where('name', 'firm_admin')->whereNull('firm_id')->firstOrFail();
        $role->revokePermissionTo('manage_finances');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAsUser($admin->fresh())->get('/settings/import/templates/opening_balances?format=csv')->assertForbidden();
        $this->actingAsUser($admin->fresh())->get('/settings/import/templates/contacts?format=csv')->assertOk();
    }

    public function test_manual_mapping_dates_time_amount_and_chunking(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $earner = User::factory()->forFirm($firm)->create([
            'email' => 'fee.earner@example.com',
            'rate_per_hour' => 200,
        ]);

        $csv = "Client code,Kind,Given name,Family name,Email address\nCLI-0001,individual,Jane,Smith,jane.smith@example.com\n";
        $batch = $this->upload($admin, 'contacts', $csv);
        $this->actingAsUser($admin)->put("/settings/import/{$batch->id}/map", [
            'duplicate_mode' => 'skip',
            'column_map' => [
                'Client code' => 'reference',
                'Kind' => 'type',
                'Given name' => 'first_name',
                'Family name' => 'last_name',
                'Email address' => 'email',
            ],
        ])->assertRedirect();
        $this->actingAsUser($admin)->post("/settings/import/{$batch->id}/run", ['confirm' => true]);
        $this->assertDatabaseHas('contacts', ['firm_id' => $firm->id, 'reference' => 'CLI-0001']);

        $matters = implode("\n", [
            'reference,name,client_reference,matter_type,fee_earner_email,open_date',
            'MAT-0001,First file,CLI-0001,family law,fee.earner@example.com,01.03.2026',
            'MAT-0002,Second file,CLI-0001,conveyancing,fee.earner@example.com,02/04/2026',
            'MAT-0003,Third file,CLI-0001,litigation,fee.earner@example.com,2026-05-03',
        ]);
        $matterBatch = $this->upload($admin, 'matters', $matters);
        $this->actingAsUser($admin)->post("/settings/import/{$matterBatch->id}/run", ['confirm' => true]);
        $this->assertSame('2026-03-01', Matter::where('matter_number', 'MAT-0001')->firstOrFail()->opened_at?->toDateString());
        $this->assertSame('2026-04-02', Matter::where('matter_number', 'MAT-0002')->firstOrFail()->opened_at?->toDateString());
        $this->assertSame('2026-05-03', Matter::where('matter_number', 'MAT-0003')->firstOrFail()->opened_at?->toDateString());
        $this->assertSame('family_law', Matter::where('matter_number', 'MAT-0001')->value('practice_area'));
        $this->assertTrue(Matter::where('matter_number', 'MAT-0001')->firstOrFail()->contacts()->where('reference', 'CLI-0001')->exists());

        config(['import.chunk_size' => 2]);
        $lines = ['reference,type,first_name,last_name,email'];
        for ($i = 1; $i <= 5; $i++) {
            $lines[] = "CLI-100{$i},individual,Person,{$i},person{$i}@example.com";
        }
        $chunk = $this->upload($admin, 'contacts', implode("\n", $lines));
        $this->actingAsUser($admin)->post("/settings/import/{$chunk->id}/run", ['confirm' => true]);
        $chunk->refresh();
        $this->assertSame(5, $chunk->created_count);
        $this->assertSame(5, Contact::where('firm_id', $firm->id)->where('reference', 'like', 'CLI-100%')->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))->postJson('/api/v1/import/time-entries', [
            'records' => [[
                'matter_reference' => 'MAT-0001',
                'user_email' => $earner->email,
                'date' => '02.03.2026',
                'duration_minutes' => 60,
                'description' => 'Review of an example contract',
                'amount' => '1.00',
            ]],
        ])->assertOk()->assertJsonPath('failed', 0);

        $entry = TimeEntry::where('matter_id', Matter::where('matter_number', 'MAT-0001')->value('id'))->firstOrFail();
        $this->assertSame('200.00', number_format((float) $entry->amount, 2, '.', ''));
        $this->assertSame(60, (int) $entry->duration_minutes);
        $this->assertNotSame('1.00', number_format((float) $entry->amount, 2, '.', ''));
    }

    public function test_uploaded_files_are_private_and_removed_after_the_retention_period(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $batch = $this->upload($admin, 'contacts', "reference,type,first_name,last_name,email\nCLI-0001,individual,Jane,Smith,jane.smith@example.com\n");

        $this->assertNotNull($batch->stored_path);
        $this->assertStringStartsWith('imports/'.$firm->id.'/', $batch->stored_path);
        Storage::disk('local')->assertExists($batch->stored_path);
        $this->assertFalse(Storage::disk('public')->exists($batch->stored_path));

        $path = $batch->stored_path;
        $this->travel(31)->days();
        $this->artisan('app:purge-import-files')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertNull($batch->fresh()->stored_path);
        $this->assertNotNull($batch->fresh());
    }

    private function upload(User $admin, string $type, string $csv, string $mode = 'skip'): ImportBatch
    {
        $file = UploadedFile::fake()->createWithContent($type.'.csv', $csv);
        $this->actingAsUser($admin)->post('/settings/import', [
            'type' => $type,
            'duplicate_mode' => $mode,
            'file' => $file,
        ])->assertRedirect();

        return ImportBatch::where('firm_id', $admin->firm_id)->latest('created_at')->firstOrFail();
    }

    private function token(User $admin): string
    {
        return $admin->createToken('Test import', ['import'])->plainTextToken;
    }
}
