<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatterReferenceFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_firms_that_have_not_chosen_keep_prefix_year_and_sequence(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'name' => 'Godwin Austen Solicitors',
            'matter_prefix' => 'GA',
        ]);
        $contact = $this->client($firm, 'Jane', 'Smith');

        $this->openMatter($admin, $contact, 'Default format file');

        $year = now()->format('Y');
        $this->assertDatabaseHas('matters', [
            'name' => 'Default format file',
            'matter_number' => "GA-{$year}-0001",
        ]);
        $this->assertSame('prefix_year_sequence', $firm->fresh()->matterReferenceFormat());
    }

    public function test_each_format_numbers_a_new_matter_and_leaves_old_numbers_alone(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'name' => 'Godwin Austen Solicitors',
            'matter_prefix' => 'GAS',
        ]);
        $kept = Matter::factory()->forFirm($firm, $admin)->create([
            'matter_number' => '20261469-BT-01000',
        ]);
        $contact = $this->client($firm, 'Jane', 'Smith');
        $admin->forceFill(['full_name' => 'Tufail Ahmed'])->save();

        $this->actingAsUser($admin)->put('/admin/firm', [
            'matter_reference_format' => 'client_initials_random',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->openMatter($admin, $contact, 'Initials file');
        $initials = Matter::where('name', 'Initials file')->value('matter_number');
        $this->assertMatchesRegularExpression('/^JS-\d{4}$/', $initials);

        $this->actingAsUser($admin)->put('/admin/firm', [
            'matter_reference_format' => 'client_code_subnumber',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->openMatter($admin, $contact, 'Client code file');
        $this->assertSame('SMI001/001', Matter::where('name', 'Client code file')->value('matter_number'));
        $this->openMatter($admin, $contact, 'Second client code file');
        $this->assertSame('SMI001/002', Matter::where('name', 'Second client code file')->value('matter_number'));

        $this->actingAsUser($admin)->put('/admin/firm', [
            'matter_reference_format' => 'prefix_client_initials_sequence',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->openMatter($admin, $contact, 'Prefix initials file');
        $this->assertSame('GAS/JS/0001', Matter::where('name', 'Prefix initials file')->value('matter_number'));

        $this->actingAsUser($admin)->put('/admin/firm', [
            'matter_reference_format' => 'fee_earner_client_initials_number',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->openMatter($admin, $contact, 'Fee earner file');
        $feeEarner = Matter::where('name', 'Fee earner file')->value('matter_number');
        $this->assertMatchesRegularExpression('/^TA\/JS\/\d{4}$/', $feeEarner);

        $this->assertSame('20261469-BT-01000', $kept->fresh()->matter_number);
        $this->assertSame(
            6,
            Matter::where('firm_id', $firm->id)->pluck('matter_number')->unique()->count()
        );
    }

    public function test_a_lawyer_cannot_change_the_matter_reference_format(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['matter_prefix' => 'GA']);
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $this->actingAsUser($lawyer)->put('/admin/firm', [
            'matter_reference_format' => 'client_initials_random',
        ])->assertForbidden();

        $this->assertSame('prefix_year_sequence', $firm->fresh()->matterReferenceFormat());
    }

    public function test_settings_lists_each_format_with_a_preview(): void
    {
        [, $admin] = $this->createFirmAndAdmin(['matter_prefix' => 'GA']);

        $this->actingAsUser($admin)->get('/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('matterReferenceFormats', 5)
                ->where('matterReferenceFormats.0.preview', 'JS-4829')
                ->where('matterReferenceFormats.1.preview', 'SMI001/001')
                ->where('firm.matter_reference_format', 'prefix_year_sequence'));
    }

    private function client($firm, string $first, string $last): Contact
    {
        return Contact::factory()->forFirm($firm)->create([
            'name' => $first.' '.$last,
            'first_name' => $first,
            'last_name' => $last,
            'type' => 'individual',
        ]);
    }

    private function openMatter(User $admin, Contact $contact, string $name): void
    {
        $this->actingAsUser($admin)->post('/matters', [
            'name' => $name,
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}
