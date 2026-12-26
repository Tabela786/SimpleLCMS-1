<?php

namespace Tests\Feature;

use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class MatterNextStepTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_set_a_preset_next_step_and_the_list_shows_the_same_value(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Boundary dispute']);

        $this->actingAsUser($admin)->put("/matters/{$matter->id}/next-step", [
            'next_step' => 'Send Client Care & Authority',
            'next_step_due' => '2026-12-30',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $matter->refresh();
        $this->assertSame('Send Client Care & Authority', $matter->getAttributes()['next_step']);
        $this->assertSame('2026-12-30', $matter->next_step_due?->toDateString());

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('matter.next_step', 'Send Client Care & Authority')
                ->where('matter.next_step_due', fn ($value) => str_starts_with((string) $value, '2026-12-30')));

        $this->actingAsUser($admin)->get('/matters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('matters.data.0.next_step', 'Send Client Care & Authority'));

        $this->assertNotNull(
            Activity::where('subject_id', $matter->id)->where('description', 'updated')->first()
        );
    }

    public function test_merged_client_care_and_authority_can_be_saved_as_the_next_step(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $this->actingAsUser($admin)->put("/matters/{$matter->id}/next-step", [
            'next_step' => 'Send Client Care & Authority',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Send Client Care & Authority', $matter->fresh()->getAttributes()['next_step']);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matter.next_step', 'Send Client Care & Authority'));

        $this->actingAsUser($admin)->get('/matters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matters.data.0.next_step', 'Send Client Care & Authority'));
    }

    public function test_an_earlier_letter_next_step_still_loads(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create([
            'next_step' => 'Send client care letter',
        ]);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matter.next_step', 'Send client care letter'));
    }

    public function test_a_custom_next_step_can_replace_the_preset(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $this->actingAsUser($admin)->put("/matters/{$matter->id}/next-step", [
            'next_step' => 'Chase Land Registry official copies',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Chase Land Registry official copies', $matter->fresh()->next_step);
    }

    public function test_another_firm_cannot_change_the_next_step(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        [, $outsider] = $this->createFirmAndAdmin();

        $this->actingAsUser($outsider)->put("/matters/{$matter->id}/next-step", [
            'next_step' => 'Issue invoice',
        ])->assertNotFound();

        $this->assertNull($matter->fresh()->getAttributes()['next_step']);
    }

    public function test_a_lawyer_cannot_change_the_next_step_on_a_closed_matter(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'closed']);
        $this->assignToMatter($lawyer, $matter);

        $this->actingAsUser($lawyer)->put("/matters/{$matter->id}/next-step", [
            'next_step' => 'Issue invoice',
        ])->assertForbidden();
    }
}
