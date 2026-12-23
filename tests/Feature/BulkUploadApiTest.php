<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Document;
use App\Models\FirmApiKey;
use App\Models\Matter;
use App\Services\FirmApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class BulkUploadApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_previews_without_saving_and_commit_creates_records(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $plain = app(FirmApiKeyService::class)->issue($admin, 'Migration bot')['plain'];

        $this->withToken($plain)->postJson('/api/v1/bulk-upload', [
            'dry_run' => true,
            'clients' => [[
                'first_name' => 'Jane',
                'last_name' => 'Smith',
                'email' => 'jane.smith@example.com',
            ]],
            'matters' => [[
                'name' => 'Dummy employment advice',
                'client_email' => 'jane.smith@example.com',
                'practice_area' => 'employment',
            ]],
        ])->assertOk()->assertJsonPath('dry_run', true);

        $this->assertSame(0, Contact::where('firm_id', $firm->id)->count());
        $this->assertSame(0, Matter::where('firm_id', $firm->id)->count());

        $this->withToken($plain)->postJson('/api/v1/bulk-upload', [
            'dry_run' => false,
            'clients' => [[
                'first_name' => 'Jane',
                'last_name' => 'Smith',
                'email' => 'jane.smith@example.com',
            ]],
            'matters' => [[
                'name' => 'Dummy employment advice',
                'client_email' => 'jane.smith@example.com',
                'practice_area' => 'employment',
            ]],
            'documents' => [[
                'filename' => 'example-note.txt',
                'matter_reference' => null,
                'content_base64' => base64_encode('Dummy file for Jane Smith'),
            ]],
        ])->assertOk();

        // Document without a matter reference fails safely; client and matter still land.
        $contact = Contact::where('firm_id', $firm->id)->where('email', 'jane.smith@example.com')->firstOrFail();
        $this->assertSame('CL-0001', $contact->reference);
        $this->assertSame('bulk_api', $contact->imported_via);
        $matter = Matter::where('firm_id', $firm->id)->where('name', 'Dummy employment advice')->firstOrFail();
        $this->assertSame('bulk_api', $matter->imported_via);
        $this->assertDatabaseHas('activity_log', ['description' => 'Imported client via bulk_api']);
        $this->assertDatabaseHas('activity_log', ['description' => 'Imported matter via bulk_api']);

        $this->withToken($plain)->postJson('/api/v1/bulk-upload', [
            'documents' => [[
                'filename' => 'example-note.txt',
                'matter_reference' => $matter->matter_number,
                'content_base64' => base64_encode('Dummy file for Jane Smith'),
            ]],
        ])->assertOk()->assertJsonPath('documents.0.action', 'created');

        $this->assertSame(1, Document::where('matter_id', $matter->id)->where('imported_via', 'bulk_api')->count());
    }

    public function test_firm_a_key_cannot_read_or_write_firm_b_data(): void
    {
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $foreign = Contact::factory()->forFirm($firmB)->create([
            'name' => 'Other Firm Client',
            'email' => 'other.firm@example.com',
            'reference' => 'CL-0099',
        ]);
        $foreignMatter = Matter::factory()->forFirm($firmB, $adminB)->create([
            'name' => 'Other firm matter',
            'matter_number' => 'OTH-0001',
        ]);

        $plainA = app(FirmApiKeyService::class)->issue($adminA, 'Firm A bot')['plain'];

        $this->withToken($plainA)->postJson('/api/v1/bulk-upload', [
            'clients' => [[
                'reference' => 'CL-0099',
                'first_name' => 'Hijack',
                'last_name' => 'Attempt',
                'email' => 'other.firm@example.com',
            ]],
            'matters' => [[
                'reference' => 'OTH-0001',
                'name' => 'Should not touch other firm',
                'client_reference' => 'CL-0099',
            ]],
            'documents' => [[
                'filename' => 'stolen.txt',
                'matter_reference' => 'OTH-0001',
                'content_base64' => base64_encode('nope'),
            ]],
        ])->assertOk();

        $this->assertSame('Other Firm Client', Contact::acrossAllFirms()->whereKey($foreign->id)->value('name'));
        $this->assertSame('Other firm matter', Matter::acrossAllFirms()->whereKey($foreignMatter->id)->value('name'));
        $this->assertSame($firmB->id, Contact::acrossAllFirms()->whereKey($foreign->id)->value('firm_id'));
        $this->assertSame(0, Contact::acrossAllFirms()->where('firm_id', $firmB->id)->where('name', 'Hijack Attempt')->count());
        $this->assertSame(0, Matter::acrossAllFirms()->where('firm_id', $firmB->id)->where('name', 'Should not touch other firm')->count());
        $this->assertSame(0, Document::acrossAllFirms()->where('firm_id', $firmB->id)->count());
        $this->assertSame(1, Contact::acrossAllFirms()->where('firm_id', $firmB->id)->count());
        $this->assertTrue(Contact::acrossAllFirms()->where('firm_id', $firmA->id)->where('email', 'other.firm@example.com')->exists());
    }

    public function test_revoked_key_is_refused_and_key_is_shown_once(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->post('/settings/import/api-keys', ['name' => 'Once only'])->assertRedirect();
        $plain = session('firm_api_key');
        $this->assertIsString($plain);
        $this->assertStringStartsWith('flk_', $plain);
        $this->assertSame(hash('sha256', $plain), FirmApiKey::where('firm_id', $firm->id)->value('key_hash'));

        $this->actingAsUser($admin)->get('/settings/import/guide')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('newApiKey', $plain));
        $this->actingAsUser($admin)->get('/settings/import/guide')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('newApiKey', null));

        $key = FirmApiKey::where('firm_id', $firm->id)->firstOrFail();
        $this->actingAsUser($admin)->delete("/settings/import/api-keys/{$key->id}")->assertRedirect();

        $this->withToken($plain)->postJson('/api/v1/bulk-upload', [
            'clients' => [['first_name' => 'No', 'last_name' => 'Access', 'email' => 'no.access@example.com']],
        ])->assertUnauthorized();
    }

    public function test_zip_preview_and_confirm_import_and_reject_zip_slip(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();

        $zipPath = tempnam(sys_get_temp_dir(), 'zip').'.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('Amina Khan/Dummy visa advice/passport-note.txt', 'Dummy passport note');
        $zip->close();

        $upload = new UploadedFile($zipPath, 'clients.zip', 'application/zip', null, true);
        $this->actingAsUser($admin)->post('/settings/import/zip', ['file' => $upload])->assertRedirect('/settings/import');
        $this->assertSame(0, Contact::where('firm_id', $firm->id)->count());

        $preview = session('zip_preview');
        $this->assertSame(1, $preview['counts']['clients']);
        $this->assertSame(1, $preview['counts']['documents']);

        $this->actingAsUser($admin)->post('/settings/import/zip/'.$preview['batch_id'].'/confirm', [
            'confirm' => true,
        ])->assertRedirect('/settings/import');

        $this->assertSame(1, Contact::where('firm_id', $firm->id)->count());
        $this->assertSame('zip_import', Contact::where('firm_id', $firm->id)->value('imported_via'));
        $this->assertSame(1, Matter::where('firm_id', $firm->id)->count());
        $this->assertSame(1, Document::where('firm_id', $firm->id)->where('imported_via', 'zip_import')->count());
        $this->assertDatabaseHas('activity_log', ['description' => 'Imported client via zip_import']);

        $slipPath = tempnam(sys_get_temp_dir(), 'slip').'.zip';
        $slip = new ZipArchive;
        $slip->open($slipPath, ZipArchive::CREATE);
        $slip->addFromString('../escape.txt', 'nope');
        $slip->close();
        $bad = new UploadedFile($slipPath, 'bad.zip', 'application/zip', null, true);
        $this->actingAsUser($admin)->post('/settings/import/zip', ['file' => $bad])
            ->assertSessionHasErrors('zip');
    }

    public function test_imported_open_matter_is_flagged_until_sra_items_are_recorded(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $plain = app(FirmApiKeyService::class)->issue($admin, 'Audit bot')['plain'];

        $this->withToken($plain)->postJson('/api/v1/bulk-upload', [
            'clients' => [[
                'first_name' => 'Priya',
                'last_name' => 'Shah',
                'email' => 'priya.shah@example.com',
            ]],
            'matters' => [[
                'name' => 'Dummy imported file',
                'client_email' => 'priya.shah@example.com',
                'practice_area' => 'civil_litigation',
            ]],
        ])->assertOk();

        $matter = Matter::where('name', 'Dummy imported file')->firstOrFail();

        $this->actingAsUser($admin)->get('/compliance')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('alerts', function ($rows) {
                $keys = collect($rows)->pluck('check_key');

                return $keys->contains('missing_aml')
                    && $keys->contains('imported_sra_conflict');
            }));

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sraReadiness.imported', true)
                ->where('sraReadiness.missing', fn ($missing) => collect($missing)->pluck('key')->contains('aml')));

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/aml", [
            'id_verification_status' => 'verified',
        ])->assertRedirect();

        $this->assertSame('verified', $matter->fresh()->primaryClientContact()?->id_verification_status);
    }
}
