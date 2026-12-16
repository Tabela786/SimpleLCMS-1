<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DocumentMatterListTest extends TestCase
{
    use RefreshDatabase;

    public function test_matter_page_lists_every_document_newest_first(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $otherMatter = Matter::factory()->forFirm($firm, $admin)->create();
        $foreignMatter = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create();

        $docs = collect(range(1, 15))->map(function (int $n) use ($firm, $admin, $matter) {
            $doc = Document::create([
                'firm_id' => $firm->id,
                'matter_id' => $matter->id,
                'uploaded_by_id' => $admin->id,
                'name' => "file-{$n}.pdf",
                'original_name' => "file-{$n}.pdf",
                'folder' => 'general',
                'is_client_visible' => false,
                'is_signed' => false,
            ]);
            $doc->created_at = now()->subMinutes(16 - $n);
            $doc->save();

            return $doc;
        });

        $sameFirmOther = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $otherMatter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'other-matter.pdf',
            'original_name' => 'other-matter.pdf',
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);
        $foreign = Document::create([
            'firm_id' => $otherFirm->id,
            'matter_id' => $foreignMatter->id,
            'uploaded_by_id' => $otherAdmin->id,
            'name' => 'other-firm.pdf',
            'original_name' => 'other-firm.pdf',
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('matter.documents', 15)
                ->where('matter.documents.0.id', $docs->last()->id)
                ->where('matter.documents.14.id', $docs->first()->id)
                ->where('matter.documents', fn ($rows) => collect($rows)->pluck('id')
                    ->intersect([$sameFirmOther->id, $foreign->id])
                    ->isEmpty()));
    }

    public function test_deleting_a_document_keeps_the_record_and_the_file(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $path = "documents/{$firm->id}/{$matter->id}/kept.pdf";
        Storage::disk('local')->put($path, 'dummy file bytes');

        $doc = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'kept.pdf',
            'original_name' => 'kept.pdf',
            's3_key' => $path,
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        $this->actingAsUser($admin)->deleteJson("/documents/{$doc->id}")
            ->assertOk();

        $this->assertSoftDeleted('documents', ['id' => $doc->id]);
        $this->assertNotNull(Document::withTrashed()->find($doc->id));
        Storage::disk('local')->assertExists($path);
        $this->assertTrue(
            Activity::where('description', 'deleted')
                ->where('subject_id', $doc->id)
                ->where('causer_id', $admin->id)
                ->exists()
        );

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('matter.documents', 0)
                ->has('deletedDocuments', 1)
                ->where('deletedDocuments.0.id', $doc->id));

        $this->actingAsUser($admin)->get('/documents')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('documents.total', 0));
    }

    public function test_only_a_firm_admin_of_the_same_firm_can_restore_a_document(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->assignToMatter($lawyer, $matter);
        $path = "documents/{$firm->id}/{$matter->id}/restore-me.pdf";
        Storage::disk('local')->put($path, 'still here');

        $doc = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'restore-me.pdf',
            'original_name' => 'restore-me.pdf',
            's3_key' => $path,
            'folder' => 'general',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);
        $doc->delete();

        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('matter.documents', 0)
                ->where('deletedDocuments', []));

        $this->actingAsUser($lawyer)->postJson("/documents/{$doc->id}/restore")
            ->assertForbidden();
        $this->assertSoftDeleted('documents', ['id' => $doc->id]);

        $this->actingAsUser($otherAdmin)->get("/matters/{$matter->id}")->assertNotFound();
        $this->actingAsUser($otherAdmin)->postJson("/documents/{$doc->id}/restore")->assertNotFound();
        $this->actingAsUser($otherAdmin)->get("/documents/{$doc->id}/view")->assertNotFound();
        $this->assertSoftDeleted('documents', ['id' => $doc->id]);
        Storage::disk('local')->assertExists($path);

        $this->actingAsUser($admin)->postJson("/documents/{$doc->id}/restore")
            ->assertOk();

        $this->assertNull($doc->fresh()->deleted_at);
        Storage::disk('local')->assertExists($path);
        $this->assertTrue(
            Activity::where('description', 'restored')
                ->where('subject_id', $doc->id)
                ->where('causer_id', $admin->id)
                ->exists()
        );

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('matter.documents', 1)
                ->where('matter.documents.0.id', $doc->id)
                ->where('deletedDocuments', []));
    }
}
