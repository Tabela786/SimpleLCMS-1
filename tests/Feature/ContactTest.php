<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_contacts(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $matter = Matter::factory()->forFirm($firm)->create();
        $contacts = Contact::factory()->forFirm($firm)->count(5)->create();
        foreach ($contacts as $contact) {
            $matter->contacts()->attach($contact->id, ['role' => 'client']);
        }
        $this->assignToMatter($user, $matter);
        $unlinked = Contact::factory()->forFirm($firm)->create();

        $this->actingAsUser($user)->get('/contacts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('contacts.total', 5)
                ->where('contacts.data', fn ($data) => collect($data)->pluck('id')->doesntContain($unlinked->id)));
    }

    public function test_can_create_individual_contact(): void
    {
        [$firm, $user] = $this->createFirmAndUser();

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'phone' => '07700900000',
        ])->assertRedirect();

        $this->assertDatabaseHas('contacts', [
            'firm_id' => $firm->id,
            'name' => 'Jane Doe',
            'type' => 'individual',
        ]);
    }

    public function test_can_update_contact(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Old Name']);
        $matter = Matter::factory()->forFirm($firm)->create();
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $this->assignToMatter($user, $matter);

        $this->actingAsUser($user)->patch("/contacts/{$contact->id}", [
            'type' => 'individual',
            'first_name' => 'New',
            'last_name' => 'Name',
            'name' => 'New Name',
            'email' => $contact->email,
        ])->assertRedirect();

        $this->assertDatabaseHas('contacts', ['id' => $contact->id, 'name' => 'New Name', 'last_name' => 'Name']);
    }

    public function test_can_delete_contact(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create();

        $this->actingAsUser($admin)->delete("/contacts/{$contact->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('contacts', ['id' => $contact->id]);
    }

    public function test_solicitor_cannot_delete_contact(): void
    {
        [$firm, $user] = $this->createFirmAndUser(['role' => 'lawyer']);
        $contact = Contact::factory()->forFirm($firm)->create();

        $this->actingAsUser($user)->delete("/contacts/{$contact->id}")
            ->assertStatus(403);
    }

    public function test_duplicate_contact_warning_returned(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        Contact::factory()->forFirm($firm)->create(['name' => 'Jane Doe', 'email' => 'jane@example.com']);

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ])->assertSessionHasErrors('duplicate');
    }

    public function test_contact_firm_isolation(): void
    {
        [$firm,  $user] = $this->createFirmAndUser();
        [$firm2, $user2] = $this->createFirmAndUser();
        Contact::factory()->forFirm($firm2)->count(3)->create();

        $this->actingAsUser($user)->get('/contacts')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('contacts.total', 0));
    }

    public function test_an_individual_without_a_surname_is_refused(): void
    {
        [$firm, $user] = $this->createFirmAndAdmin();

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Jane',
            'name' => 'Jane',
            'email' => 'jane@example.com',
        ])->assertSessionHasErrors(['last_name' => 'Please enter the last name.']);

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => '   ',
            'name' => 'Jane',
        ])->assertSessionHasErrors(['last_name' => 'Please enter the last name.']);

        $this->assertDatabaseCount('contacts', 0);

        $contact = Contact::factory()->forFirm($firm)->create([
            'type' => 'individual',
            'name' => 'Ada Lovelace',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);

        $this->actingAsUser($user)->patch("/contacts/{$contact->id}", [
            'type' => 'individual',
            'first_name' => 'Ada',
            'last_name' => '',
            'name' => 'Ada Lovelace',
        ])->assertSessionHasErrors(['last_name' => 'Please enter the last name.']);

        $this->assertSame('Lovelace', $contact->fresh()->last_name);
    }

    public function test_a_company_without_a_surname_is_accepted(): void
    {
        [$firm, $user] = $this->createFirmAndUser();

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'company',
            'name' => 'Acme Ltd',
        ])->assertRedirect()->assertSessionDoesntHaveErrors('last_name');

        $this->assertDatabaseHas('contacts', [
            'firm_id' => $firm->id,
            'type' => 'company',
            'name' => 'Acme Ltd',
            'last_name' => null,
        ]);

        $this->actingAsUser($user)->post('/contacts', [
            'type' => 'other_party',
            'first_name' => 'Opposing',
            'name' => 'Opposing',
        ])->assertRedirect()->assertSessionDoesntHaveErrors('last_name');
    }

    public function test_firm_admin_can_list_individuals_missing_a_surname_without_changing_them(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $missing = Contact::factory()->forFirm($firm)->create([
            'type' => 'individual',
            'name' => 'No Surname',
            'first_name' => 'No',
            'last_name' => null,
            'email' => 'missing@example.com',
        ]);
        Contact::factory()->forFirm($firm)->create([
            'type' => 'individual',
            'name' => 'Has Surname',
            'first_name' => 'Has',
            'last_name' => 'Surname',
        ]);
        Contact::factory()->forFirm($firm)->company()->create([
            'name' => 'Nameless Ltd',
            'last_name' => null,
        ]);
        Contact::factory()->forFirm($firm)->create([
            'type' => 'other_party',
            'name' => 'Other Party',
            'last_name' => null,
        ]);
        $foreign = Contact::factory()->forFirm($otherFirm)->create([
            'type' => 'individual',
            'name' => 'Foreign Person',
            'last_name' => null,
        ]);
        $removed = Contact::factory()->forFirm($firm)->create([
            'type' => 'individual',
            'name' => 'Deleted Person',
            'last_name' => null,
        ]);
        $removed->delete();

        $missing->refresh();
        $nameBefore = $missing->name;
        $this->assertNull($missing->last_name);

        $this->actingAsUser($lawyer)->get('/contacts/missing-surnames')->assertForbidden();

        $this->actingAsUser($admin)->get('/contacts/missing-surnames')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Contacts/MissingSurnames')
                ->has('contacts', 1)
                ->where('contacts.0.id', $missing->id));

        $this->actingAsUser($otherAdmin)->get('/contacts/missing-surnames')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('contacts', 1)
                ->where('contacts.0.id', $foreign->id)
                ->where('contacts', fn ($rows) => collect($rows)->pluck('id')->doesntContain($missing->id)));

        $this->assertNull($missing->fresh()->last_name);
        $this->assertSame($nameBefore, $missing->fresh()->name);
    }
}
