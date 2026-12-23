<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Matter;
use App\Services\ClientReferenceGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientReferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_contact_receives_the_next_client_reference_for_the_firm(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'name' => 'Jane Smith',
            'email' => 'jane.smith@example.test',
        ])->assertRedirect();

        $this->actingAsUser($admin)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Omar',
            'last_name' => 'Khan',
            'name' => 'Omar Khan',
            'email' => 'omar.khan@example.test',
        ])->assertRedirect();

        $this->assertSame('CL-0001', Contact::where('email', 'jane.smith@example.test')->value('reference'));
        $this->assertSame('CL-0002', Contact::where('email', 'omar.khan@example.test')->value('reference'));
        $this->assertSame(2, (int) $firm->fresh()->client_sequence);
    }

    public function test_client_references_are_unique_inside_a_firm_and_restart_for_another_firm(): void
    {
        [$firmA] = $this->createFirmAndAdmin();
        [$firmB] = $this->createFirmAndAdmin();

        $a = Contact::factory()->forFirm($firmA)->create(['name' => 'Ann Example']);
        $b = Contact::factory()->forFirm($firmB)->create(['name' => 'Ben Example']);

        $this->assertSame('CL-0001', $a->reference);
        $this->assertSame('CL-0001', $b->reference);
    }

    public function test_an_imported_reference_is_kept(): void
    {
        [$firm] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create([
            'name' => 'Imported Client',
            'reference' => 'CLI-0099',
        ]);

        $this->assertSame('CLI-0099', $contact->fresh()->reference);
    }

    public function test_existing_blank_references_are_backfilled_in_created_order(): void
    {
        [$firm] = $this->createFirmAndAdmin();
        $first = Contact::factory()->forFirm($firm)->create([
            'name' => 'First Client',
            'created_at' => now()->subDay(),
        ]);
        $second = Contact::factory()->forFirm($firm)->create([
            'name' => 'Second Client',
            'created_at' => now(),
        ]);

        Contact::withTrashed()->whereIn('id', [$first->id, $second->id])->update(['reference' => null]);
        $firm->forceFill(['client_sequence' => 0])->save();

        app(ClientReferenceGenerator::class)->backfillMissing();

        $this->assertSame('CL-0001', $first->fresh()->reference);
        $this->assertSame('CL-0002', $second->fresh()->reference);
        $this->assertSame('First Client', $first->fresh()->name);
    }

    public function test_the_client_reference_is_shown_on_the_contact_page_and_matter_page(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Jane Smith']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $this->actingAsUser($admin)->get("/contacts/{$contact->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('contact.reference', $contact->reference));

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matter.contacts.0.reference', $contact->reference));

        $this->actingAsUser($admin)->get('/contacts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('contacts.data.0.reference', $contact->reference));
    }
}
