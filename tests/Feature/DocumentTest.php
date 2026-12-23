<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Matter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_upload_document(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create('contract.pdf', 100, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
            'folder' => 'Contracts',
            'is_client_visible' => false,
        ])->assertRedirect();

        $this->assertDatabaseHas('documents', [
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'folder' => 'Contracts',
            // Normal filenames pass through byte-identical.
            'name' => 'contract.pdf',
            'original_name' => 'contract.pdf',
        ]);
    }

    public function test_can_upload_document_with_apostrophe_in_filename(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create("Adviser's Certificate.pdf", 444, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
        ])->assertSessionHasNoErrors();

        // Upload succeeds; the stored display name folds the straight
        // apostrophe to a typographic lookalike (still human-readable,
        // transport-safe), while the extension and size are untouched.
        $document = Document::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('Adviser’s Certificate.pdf', $document->original_name);
        $this->assertSame('Adviser’s Certificate.pdf', $document->name);
        $this->assertSame('application/pdf', $document->mime_type);
        $this->assertStringEndsWith('.pdf', $document->original_name);
        Storage::disk('local')->assertExists($document->s3_key);
    }

    public function test_can_upload_evidence_video(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create('VID-20260929-WA0002.mp4', 15 * 1024, 'video/mp4');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
        ])->assertSessionHasNoErrors();

        $document = Document::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('video/mp4', $document->mime_type);
        Storage::disk('local')->assertExists($document->s3_key);
    }

    public function test_matter_id_is_required_for_upload(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();

        $file = UploadedFile::fake()->create('doc.pdf', 50, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
        ])->assertSessionHasErrors('matter_id');
    }

    public function test_file_size_limit_enforced(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        // Over the 100 MB limit: rejected.
        $oversized = UploadedFile::fake()->create('huge.pdf', 150 * 1024, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $oversized,
            'matter_id' => $matter->id,
        ])->assertSessionHasErrors('file');

        // A 43 MB bundle (previously rejected at 20 MB) now uploads.
        $bundle = UploadedFile::fake()->create('bundle.pdf', 43 * 1024, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $bundle,
            'matter_id' => $matter->id,
        ])->assertSessionHasNoErrors();
    }

    public function test_can_delete_document(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $doc = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'test.pdf',
            'original_name' => 'test.pdf',
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        $this->actingAsUser($user)->delete("/documents/{$doc->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('documents', ['id' => $doc->id]);
    }

    public function test_documents_index_can_search_by_file_name(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $make = fn (string $name) => Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => $name,
            'original_name' => $name,
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);
        $match = $make('engagement-letter.pdf');
        $make('attendance-note.pdf');

        $this->actingAsUser($user)->get('/documents?search=engagement')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 1)
                ->where('documents.data.0.id', $match->id)
                ->where('filters.search', 'engagement'));
    }

    public function test_documents_index_can_search_by_original_filename(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $match = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Signed retainer',
            'original_name' => 'retainer-scan.pdf',
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 1,
        ]);
        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Attendance note',
            'original_name' => 'attendance-note.pdf',
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 1,
        ]);

        $this->actingAsUser($user)->get('/documents?search=retainer-scan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 1)
                ->where('documents.data.0.id', $match->id));
    }

    public function test_documents_index_can_search_by_folder_name(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create(['name' => 'Smith v Jones']);

        $inFolder = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Client care letter',
            'original_name' => 'care.docx',
            'folder' => 'Smith v Jones/Letters',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 2,
        ]);
        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Court bundle',
            'original_name' => 'bundle.pdf',
            'folder' => 'Smith v Jones/Court',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 1,
        ]);

        $this->actingAsUser($user)->get('/documents?search=Letters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 0)
                ->has('matching_folders', 1)
                ->where('matching_folders.0.path', 'Smith v Jones/Letters')
                ->where('matching_folders.0.name', 'Letters')
                ->where('matching_folders.0.document_count', 1)
                ->where('matching_folders.0.matter_name', 'Smith v Jones'));

        $this->actingAsUser($user)->get('/documents?search=v2')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 1)
                ->where('documents.data.0.id', $inFolder->id));
    }

    public function test_folder_search_still_lists_a_file_whose_own_name_matches(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create(['name' => 'Smith v Jones']);

        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Client care letter',
            'original_name' => 'care.docx',
            'folder' => 'Smith v Jones/Letters',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 1,
        ]);
        $named = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Letters schedule',
            'original_name' => 'schedule.pdf',
            'folder' => 'Smith v Jones/Court',
            'is_client_visible' => false,
            'is_signed' => false,
            'version' => 1,
        ]);

        $this->actingAsUser($user)->get('/documents?search=Letters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 1)
                ->where('documents.data.0.id', $named->id)
                ->has('matching_folders', 1)
                ->where('matching_folders.0.path', 'Smith v Jones/Letters'));
    }

    public function test_document_search_never_returns_another_firms_files(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $user)->create();
        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $user->id,
            'name' => 'Own letter',
            'original_name' => 'own.pdf',
            'folder' => 'Letters',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        [$otherFirm, $otherUser] = $this->createFirmAndAdmin();
        $otherMatter = Matter::factory()->forFirm($otherFirm, $otherUser)->create();
        Document::create([
            'firm_id' => $otherFirm->id,
            'matter_id' => $otherMatter->id,
            'uploaded_by_id' => $otherUser->id,
            'name' => 'Other firm letter',
            'original_name' => 'other.pdf',
            'folder' => 'Letters',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        $this->actingAsUser($user)->get('/documents?search=Letters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('documents.total', 0)
                ->has('matching_folders', 1)
                ->where('matching_folders.0.path', 'Letters')
                ->where('matching_folders.0.matter_name', $matter->name));
    }

    public function test_cannot_upload_to_other_firms_matter(): void
    {
        Storage::fake('local');
        [$firm,  $user] = $this->createFirmAndUser();
        [$firm2, $user2] = $this->createFirmAndUser();
        $matter2 = Matter::factory()->forFirm($firm2, $user2)->create();

        $file = UploadedFile::fake()->create('doc.pdf', 50, 'application/pdf');

        // The matter_id rule is firm-scoped, so another firm's matter is not
        // a valid value -- and the BelongsToFirm scope means it is not
        // visible either. Both fail closed.
        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter2->id,
        ])->assertSessionHasErrors('matter_id');

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_upload_can_use_a_suggested_name_and_keeps_the_original(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-16 15:00:00', 'Europe/London'));
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create('contract.pdf', 100, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
            'document_type' => 'Letter',
        ])->assertSessionHasNoErrors();

        $document = Document::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame(
            $matter->matter_number.' 2026-12-16 Letter - contract.pdf',
            $document->name,
        );
        $this->assertSame('contract.pdf', $document->original_name);
    }

    public function test_upload_keeps_an_edited_name_and_the_original_file_name(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create('statement.pdf', 80, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
            'document_type' => 'Witness statement',
            'name' => 'Witness bundle',
        ])->assertSessionHasNoErrors();

        $document = Document::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('Witness bundle.pdf', $document->name);
        $this->assertSame('statement.pdf', $document->original_name);
    }

    public function test_upload_can_keep_the_original_name_on_purpose(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $file = UploadedFile::fake()->create('scan.pdf', 40, 'application/pdf');

        $this->actingAsUser($user)->post('/documents', [
            'file' => $file,
            'matter_id' => $matter->id,
            'document_type' => 'ID',
            'name' => 'Should not be used.pdf',
            'use_original' => true,
        ])->assertSessionHasNoErrors();

        $document = Document::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('scan.pdf', $document->name);
        $this->assertSame('scan.pdf', $document->original_name);
    }

    public function test_several_uploads_each_keep_their_own_original_name(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-16 11:00:00', 'Europe/London'));
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $this->actingAsUser($user)->post('/documents', [
            'file' => UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf'),
            'matter_id' => $matter->id,
            'document_type' => 'Letter',
        ])->assertSessionHasNoErrors();

        $this->actingAsUser($user)->post('/documents', [
            'file' => UploadedFile::fake()->create('passport.pdf', 20, 'application/pdf'),
            'matter_id' => $matter->id,
            'document_type' => 'ID',
            'name' => 'Client ID scan.pdf',
        ])->assertSessionHasNoErrors();

        $documents = Document::where('matter_id', $matter->id)->orderBy('original_name')->get();
        $this->assertCount(2, $documents);
        $this->assertSame('Client ID scan.pdf', $documents->firstWhere('original_name', 'passport.pdf')->name);
        $this->assertSame('passport.pdf', $documents->firstWhere('original_name', 'passport.pdf')->original_name);
        $this->assertSame(
            $matter->matter_number.' 2026-12-16 Letter - letter.pdf',
            $documents->firstWhere('original_name', 'letter.pdf')->name,
        );
        $this->assertSame('letter.pdf', $documents->firstWhere('original_name', 'letter.pdf')->original_name);
    }

    public function test_an_unknown_document_type_is_rejected(): void
    {
        Storage::fake('local');
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm, $user)->create();

        $this->actingAsUser($user)->post('/documents', [
            'file' => UploadedFile::fake()->create('note.pdf', 10, 'application/pdf'),
            'matter_id' => $matter->id,
            'document_type' => 'Pleading',
        ])->assertSessionHasErrors('document_type');

        $this->assertDatabaseCount('documents', 0);
    }
}
