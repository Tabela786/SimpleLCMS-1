<?php

namespace Tests\Feature;

use App\Models\ConflictCheck;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Support\Letters\LetterCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ZeroFrictionAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_step_intake_creates_client_matter_conflict_check_and_draft_letters(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();

        $response = $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Dummy visa advice',
            'practice_area' => 'immigration',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'new_client' => [
                'type' => 'individual',
                'first_name' => 'Amina',
                'last_name' => 'Khan',
                'name' => 'Amina Khan',
                'email' => 'amina.khan@example.com',
            ],
            'starter_pack' => 'immigration',
        ]);
        $response->assertRedirect();

        $contact = Contact::where('email', 'amina.khan@example.com')->firstOrFail();
        $this->assertSame('CL-0001', $contact->reference);
        $matter = Matter::where('name', 'Dummy visa advice')->firstOrFail();
        $this->assertNotEmpty($matter->matter_number);
        $this->assertTrue($matter->contacts()->where('contacts.id', $contact->id)->exists());
        $this->assertFalse(ConflictCheck::where('matter_id', $matter->id)->exists());
        $this->assertTrue(MatterLetter::where('matter_id', $matter->id)->where('kind', LetterCatalogue::KIND_CLIENT_CARE)->where('status', 'draft')->exists());
        $this->assertTrue(MatterLetter::where('matter_id', $matter->id)->where('kind', LetterCatalogue::KIND_AUTHORITY)->where('status', 'draft')->exists());
        $this->assertSame('immigration', $matter->fresh()->starter_pack);
        $this->assertGreaterThan(0, Task::where('matter_id', $matter->id)->count());
        Mail::assertNothingSent();
    }

    public function test_starter_pack_is_optional_and_can_be_applied_later(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Sam Taylor', 'last_name' => 'Taylor']);

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Dummy family file',
            'practice_area' => 'family_law',
            'fee_arrangement' => 'fixed_fee',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect();

        $matter = Matter::where('name', 'Dummy family file')->firstOrFail();
        $this->assertNull($matter->starter_pack);
        $this->assertSame(0, Task::where('matter_id', $matter->id)->count());

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/starter-pack", [
            'starter_pack' => 'family',
        ])->assertRedirect();

        $this->assertSame('family', $matter->fresh()->starter_pack);
        $this->assertGreaterThan(0, Task::where('matter_id', $matter->id)->count());
    }

    public function test_new_uk_starter_packs_can_be_applied(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $packs = [
            'housing' => 'Review the tenancy agreement and any notices',
            'wills_probate' => 'Take testamentary or estate instructions and check capacity',
            'driving_offences' => 'Review the NIP, SJPN or summons and the 28-day response deadline',
            'certification' => 'Verify the original documents and client photo ID',
        ];

        foreach ($packs as $pack => $taskTitle) {
            $matter = Matter::factory()->forFirm($firm, $admin)->create([
                'name' => 'Dummy '.$pack.' file',
                'status' => 'open',
            ]);
            $this->assignToMatter($admin, $matter);

            $this->actingAsUser($admin)->post("/matters/{$matter->id}/starter-pack", [
                'starter_pack' => $pack,
            ])->assertRedirect();

            $this->assertSame($pack, $matter->fresh()->starter_pack);
            $this->assertTrue(Task::where('matter_id', $matter->id)->where('title', $taskTitle)->exists());
            $this->assertGreaterThan(0, \App\Models\CalendarEvent::where('matter_id', $matter->id)->count());
        }
    }

    public function test_closure_readiness_is_shown_and_closing_letter_is_draft_only(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Riley Chen', 'email' => 'riley.chen@example.com']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open', 'name' => 'Dummy closure file']);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $this->assignToMatter($admin, $matter);

        TimeEntry::factory()->create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'billable' => true,
            'billed' => false,
        ]);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('closureReadiness')
                ->where('closureReadiness.level', 'amber'));

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/closing-letter")->assertRedirect();
        $this->assertTrue(MatterLetter::where('matter_id', $matter->id)->where('kind', 'closing')->where('status', 'draft')->exists());
        Mail::assertNothingSent();
    }

    public function test_one_click_draft_invoice_stays_draft_and_is_not_sent(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->grantFinances($admin, true);
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);
        $this->assignToMatter($admin, $matter);
        TimeEntry::factory()->create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'billable' => true,
            'billed' => false,
            'amount' => 150,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/invoices/draft")->assertRedirect();
        $this->assertDatabaseHas('invoices', [
            'matter_id' => $matter->id,
            'status' => 'draft',
        ]);
        Mail::assertNothingSent();
    }
}
