<?php

namespace Tests\Feature;

use App\Models\ConflictCheck;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterOtherParty;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ConflictCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_and_fuzzy_names_are_found_with_the_matter_role(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['name' => 'Own Firm'], ['full_name' => 'Alex Administrator']);
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();

        $opponent = Contact::factory()->forFirm($firm)->create(['name' => 'Jonathan Smythe']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create([
            'matter_number' => 'MAT-0012',
            'status' => 'closed',
            'closed_at' => '2025-05-03 12:00:00',
            'name' => 'A closed file',
            'description' => 'Nothing relevant here.',
        ]);
        $matter->contacts()->attach($opponent->id, ['role' => 'opposing_party']);

        Contact::factory()->forFirm($firm)->create(['name' => 'John Smith']);
        Contact::factory()->forFirm($firm)->company()->create(['name' => 'Harbour Limited']);

        $exact = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Jonathan Smythe', 'role' => 'opponent']],
        ])->assertOk();

        $exact->assertJsonPath('conflict_check.result', 'conflict_found');
        $reasons = collect($exact->json('conflict_check.matches'))->flatMap(fn ($match) => $match['reasons'])->implode(' ');
        $this->assertStringContainsString('Was the other party in MAT-0012, closed 03.05.2025', $reasons);
        $this->assertStringContainsString('Name matches', $reasons);

        $fuzzy = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Jonathon Smythe', 'role' => 'client']],
        ])->assertOk();
        $fuzzyReasons = collect($fuzzy->json('conflict_check.matches'))->pluck('label')->implode(' ');
        $this->assertStringContainsString('Jonathan Smythe', $fuzzyReasons);

        $initials = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'J Smith', 'role' => 'client']],
        ])->assertOk();
        $this->assertTrue(
            collect($initials->json('conflict_check.matches'))->pluck('label')->contains(fn ($label) => str_contains((string) $label, 'John Smith'))
        );

        $company = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Harbour Ltd', 'role' => 'client', 'type' => 'company']],
        ])->assertOk();
        $companyReasons = collect($company->json('conflict_check.matches'))->flatMap(fn ($match) => $match['reasons'])->implode(' ');
        $this->assertStringContainsString('Ltd and Limited', $companyReasons);
    }

    public function test_email_phone_postcode_date_of_birth_and_company_number_match(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator', 'email' => 'alex.admin@firm.test', 'phone' => '02070000000'])->save();

        Contact::factory()->forFirm($firm)->create([
            'name' => 'Email Person',
            'email' => 'secret.client@example.com',
        ]);
        Contact::factory()->forFirm($firm)->create([
            'name' => 'Phone Person',
            'phone' => '07700 900123',
            'email' => 'phone.person@example.com',
        ]);
        Contact::factory()->forFirm($firm)->create([
            'name' => 'Birth Person',
            'dob' => '1980-04-03',
            'email' => 'birth.person@example.com',
        ]);
        Contact::factory()->forFirm($firm)->create([
            'name' => 'Postcode Person',
            'email' => 'postcode.person@example.com',
            'address' => ['postcode' => 'SW1A 1AA'],
        ]);
        Contact::factory()->forFirm($firm)->company()->create([
            'name' => 'Numbered Company',
            'company_number' => 'SC123456',
            'email' => 'numbered@example.com',
        ]);

        $email = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Somebody Else', 'email' => 'Secret.Client@example.com']],
        ])->assertOk();
        $this->assertTrue(collect($email->json('conflict_check.matches'))->contains(fn ($match) => in_array('email', $match['matched_on'], true)));

        $phone = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Different Caller', 'phone' => '+44 7700 900123']],
        ])->assertOk();
        $this->assertTrue(collect($phone->json('conflict_check.matches'))->contains(fn ($match) => in_array('phone', $match['matched_on'], true)));

        $dob = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Different Birth', 'date_of_birth' => '03.04.1980']],
        ])->assertOk();
        $this->assertTrue(collect($dob->json('conflict_check.matches'))->contains(fn ($match) => in_array('date_of_birth', $match['matched_on'], true)));

        $postcode = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Different Address', 'postcode' => 'sw1a1aa']],
        ])->assertOk();
        $this->assertTrue(collect($postcode->json('conflict_check.matches'))->contains(fn ($match) => in_array('postcode', $match['matched_on'], true)));

        $number = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Different Company', 'company_number' => 'sc 123456']],
        ])->assertOk();
        $this->assertTrue(collect($number->json('conflict_check.matches'))->contains(fn ($match) => in_array('company_number', $match['matched_on'], true)));
    }

    public function test_another_firms_records_are_never_returned(): void
    {
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $adminA->forceFill(['full_name' => 'Alex Administrator'])->save();
        $adminB->forceFill(['full_name' => 'Blair Administrator'])->save();

        Contact::factory()->forFirm($firmB)->create(['name' => 'Secret Otherfirm', 'email' => 'secret.other@example.com', 'phone' => '07700900999', 'company_number' => 'OC999999']);
        $hiddenMatter = Matter::factory()->forFirm($firmB, $adminB)->create([
            'name' => 'Secret Otherfirm file',
            'description' => 'Secret Otherfirm is mentioned only here.',
        ]);
        MatterOtherParty::create([
            'firm_id' => $firmB->id,
            'matter_id' => $hiddenMatter->id,
            'name' => 'Secret Otherfirm',
            'type' => 'individual',
            'role' => 'opponent',
        ]);
        User::factory()->forFirm($firmB)->create(['full_name' => 'Secret Otherfirm', 'email' => 'staff.other@example.com']);

        $response = $this->actingAsUser($adminA)->postJson('/conflict-checks', [
            'subjects' => [[
                'name' => 'Secret Otherfirm',
                'email' => 'secret.other@example.com',
                'phone' => '07700900999',
                'company_number' => 'OC999999',
            ]],
        ])->assertOk();

        $this->assertSame('clear', $response->json('conflict_check.result'));
        $this->assertSame([], $response->json('conflict_check.matches'));

        $this->actingAsUser($adminA)->get('/conflict-checks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('recent', fn ($rows) => collect($rows)->every(fn ($row) => $row['id'] !== null))
                ->has('recent', 1));

        $foreign = ConflictCheck::where('firm_id', $firmB->id)->first();
        $this->assertNull($foreign);
        $own = ConflictCheck::where('firm_id', $firmA->id)->firstOrFail();
        $this->actingAsUser($adminB)->get("/conflict-checks/{$own->id}")->assertNotFound();
    }

    public function test_pre_matter_conflict_check_searches_the_firm_and_is_saved_on_the_new_matter(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();
        $existing = Contact::factory()->forFirm($firm)->create(['name' => 'Jonathan Smythe']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create([
            'matter_number' => 'MAT-0099',
            'name' => 'Existing Smythe file',
            'status' => 'open',
        ]);
        $matter->contacts()->attach($existing->id, ['role' => 'opposing_party']);

        [, $otherAdmin] = $this->createFirmAndAdmin();
        Contact::factory()->forFirm($otherAdmin->firm)->create(['name' => 'Jonathan Smythe']);

        $client = Contact::factory()->forFirm($firm)->create(['name' => 'Brand New Person']);

        $clear = $this->actingAsUser($admin)->postJson('/conflict-checks/precheck', [
            'contact_id' => $client->id,
            'subjects' => [['name' => 'Brand New Person', 'role' => 'client', 'contact_id' => $client->id]],
        ])->assertOk();
        $clear->assertJsonPath('summary', 'No conflicts found');
        $this->assertSame('clear', $clear->json('conflict_check.result'));
        $this->assertNull($clear->json('conflict_check.matter_id'));

        $hit = $this->actingAsUser($admin)->postJson('/conflict-checks/precheck', [
            'subjects' => [['name' => 'Jonathan Smythe', 'role' => 'opponent']],
        ])->assertOk();
        $hit->assertJsonPath('summary', 'Possible matches found');
        $labels = collect($hit->json('conflict_check.matches'))->pluck('label')->implode(' ');
        $this->assertStringContainsString('Jonathan Smythe', $labels);
        $this->assertSame(1, collect($hit->json('conflict_check.matches'))->where('kind', 'contact')->count());

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Saved pre-check file',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$client->id],
            'conflict_check_id' => $clear->json('conflict_check.id'),
            'conflict_note' => 'Checked before opening. Nothing matched.',
        ])->assertRedirect();

        $opened = Matter::where('name', 'Saved pre-check file')->firstOrFail();
        $saved = ConflictCheck::find($clear->json('conflict_check.id'));
        $this->assertSame($opened->id, $saved->matter_id);
        $this->assertSame('Checked before opening. Nothing matched.', $saved->notes);

        $this->actingAsUser($admin)->get("/matters/{$opened->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Matters/Show')
                ->has('conflictChecks', 1)
                ->where('conflictChecks.0.id', $saved->id));
    }

    public function test_matter_cannot_be_opened_without_a_clear_check(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Brand New Person']);
        $payload = [
            'name' => 'New instructions',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
        ];

        $this->actingAsUser($admin)->post('/matters', $payload)
            ->assertRedirect();
        $this->assertDatabaseHas('matters', ['name' => 'New instructions']);
        $opened = Matter::where('name', 'New instructions')->firstOrFail();
        $this->assertFalse(ConflictCheck::where('matter_id', $opened->id)->exists());
        $opened->update(['name' => 'Opened without a check']);

        $found = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Jonathan Smythe', 'role' => 'client']],
        ])->json('conflict_check.id');
        ConflictCheck::where('id', $found)->update([
            'result' => 'conflict_found',
            'search_terms' => ['subjects' => [['name' => 'Brand New Person', 'role' => 'client']], 'contact_ids' => []],
            'search_term' => 'Brand New Person',
        ]);
        $this->actingAsUser($admin)->post('/matters', [
            ...$payload,
            'name' => 'Reviewed possible match',
            'conflict_check_id' => $found,
            'conflict_note' => 'Same surname, different person. Reviewed before opening.',
        ])->assertRedirect();
        $reviewed = Matter::where('name', 'Reviewed possible match')->firstOrFail();
        $this->assertSame($reviewed->id, ConflictCheck::find($found)->matter_id);
        $this->assertSame('Same surname, different person. Reviewed before opening.', ConflictCheck::find($found)->notes);

        $other = Contact::factory()->forFirm($firm)->create(['name' => 'Someone Unrelated']);
        $wrong = $this->clearedConflictCheckId($admin, $other);
        $this->actingAsUser($admin)->post('/matters', [...$payload, 'conflict_check_id' => $wrong])
            ->assertSessionHasErrors('conflict_check_id');

        auth()->logout();
        app(TenantContext::class)->set(null);
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $foreignContact = Contact::factory()->forFirm($firmB)->create(['name' => 'Brand New Person']);
        $foreignCheck = $this->clearedConflictCheckId($adminB, $foreignContact);
        $this->actingAsUser($admin)->post('/matters', [...$payload, 'conflict_check_id' => $foreignCheck])
            ->assertSessionHasErrors('conflict_check_id');

        $clear = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'contact_id' => $contact->id,
            'subjects' => [['name' => 'Brand New Person', 'role' => 'client', 'contact_id' => $contact->id]],
        ])->assertOk();
        $this->assertSame('clear', $clear->json('conflict_check.result'));

        $this->actingAsUser($admin)->post('/matters', [
            ...$payload,
            'conflict_check_id' => $clear->json('conflict_check.id'),
        ])->assertRedirect();

        $matter = Matter::where('name', 'New instructions')->firstOrFail();
        $this->assertSame($matter->id, ConflictCheck::find($clear->json('conflict_check.id'))->matter_id);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('conflictChecks', 1));
        $this->actingAsUser($admin)->get("/contacts/{$contact->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('conflictChecks', fn ($rows) => count($rows) >= 1));
    }

    public function test_only_conflicts_clear_users_can_clear_and_a_confirmed_conflict_blocks(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer', 'full_name' => 'Lee Lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();

        Contact::factory()->forFirm($firm)->create(['name' => 'Existing Opponent']);
        $checkId = $this->actingAsUser($lawyer)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Existing Opponent', 'role' => 'client']],
        ])->json('conflict_check.id');

        $this->actingAsUser($lawyer)->post("/conflict-checks/{$checkId}/review", [
            'decision' => 'reviewed_and_cleared',
            'reason' => 'We have looked at this and can act.',
        ])->assertForbidden();
        $this->assertSame('conflict_found', ConflictCheck::find($checkId)->result);

        $this->actingAsUser($admin)->post("/conflict-checks/{$checkId}/review", [
            'decision' => 'reviewed_and_cleared',
            'reason' => 'short',
        ])->assertSessionHasErrors('reason');

        $partner = User::factory()->forFirm($firm)->create(['role' => 'lawyer', 'full_name' => 'Pat Partner']);
        $this->assignFirmRole($partner, 'lawyer');
        $partner->givePermissionTo('conflicts.clear');

        $this->actingAsUser($partner)->post("/conflict-checks/{$checkId}/review", [
            'decision' => 'reviewed_and_cleared',
            'reason' => 'The earlier file was for a different person with the same surname.',
        ])->assertRedirect();

        $cleared = ConflictCheck::find($checkId);
        $this->assertSame('reviewed_and_cleared', $cleared->result);
        $this->assertSame($partner->id, $cleared->reviewed_by_id);
        $this->assertNotNull($cleared->reviewed_at);
        $this->assertNotNull($cleared->review_reason);

        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Fresh Client']);
        $confirmedId = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Existing Opponent', 'role' => 'opponent']],
        ])->json('conflict_check.id');
        ConflictCheck::where('id', $confirmedId)->update([
            'search_terms' => ['subjects' => [['name' => 'Fresh Client']], 'contact_ids' => []],
            'search_term' => 'Fresh Client',
        ]);
        $this->actingAsUser($admin)->post("/conflict-checks/{$confirmedId}/review", [
            'decision' => 'conflict_confirmed',
            'reason' => 'This is the other side on a current file. We must not act.',
        ])->assertRedirect();

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Must not open',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $confirmedId,
        ])->assertSessionHasErrors('conflict_check_id');
        $this->assertDatabaseMissing('matters', ['name' => 'Must not open']);

        $openedId = $cleared->id;
        ConflictCheck::where('id', $openedId)->update([
            'search_terms' => ['subjects' => [['name' => $contact->name, 'role' => 'client']], 'contact_ids' => [$contact->id]],
            'search_term' => $contact->name,
            'matter_id' => null,
        ]);
        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Cleared instructions',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $openedId,
        ])->assertRedirect();
        $this->assertDatabaseHas('matters', ['name' => 'Cleared instructions']);
    }

    public function test_adding_an_other_party_to_an_open_matter_asks_for_a_fresh_check(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open', 'name' => 'Already open']);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/other-parties", [
            'name' => 'Rita Respondent',
            'type' => 'individual',
            'role' => 'respondent',
        ])->assertSessionHasErrors('conflict_recheck');
        $this->assertSame(0, MatterOtherParty::where('matter_id', $matter->id)->count());

        $clear = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'matter_id' => $matter->id,
            'subjects' => [['name' => 'Rita Respondent', 'role' => 'respondent', 'type' => 'individual']],
        ])->assertOk();
        $this->assertSame('clear', $clear->json('conflict_check.result'));

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/other-parties", [
            'name' => 'Rita Respondent',
            'type' => 'individual',
            'role' => 'respondent',
            'company_number' => null,
            'notes' => 'Claimant in the employment claim.',
            'conflict_check_id' => $clear->json('conflict_check.id'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('matter_other_parties', [
            'matter_id' => $matter->id,
            'name' => 'Rita Respondent',
            'role' => 'respondent',
        ]);

        $client = Contact::factory()->forFirm($firm)->create(['name' => 'Our Existing Client']);
        $hit = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'matter_id' => $matter->id,
            'subjects' => [['name' => 'Our Existing Client', 'role' => 'opponent']],
        ])->assertOk();
        $this->assertSame('conflict_found', $hit->json('conflict_check.result'));
        $this->actingAsUser($admin)->post("/matters/{$matter->id}/other-parties", [
            'name' => 'Our Existing Client',
            'type' => 'individual',
            'role' => 'opponent',
            'conflict_check_id' => $hit->json('conflict_check.id'),
        ])->assertSessionHasErrors('conflict_recheck');
    }

    public function test_history_and_audit_are_kept_and_existing_matters_are_not_blocked(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();
        $existing = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Opened last year', 'status' => 'open']);

        $this->actingAsUser($admin)->patch("/matters/{$existing->id}", [
            'name' => 'Opened last year',
            'practice_area' => 'litigation',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
        ])->assertRedirect();

        $this->actingAsUser($admin)->get("/matters/{$existing->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('conflictChecks', 0)->has('otherParties', 0));

        $response = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Walk-in Enquiry', 'role' => 'enquiry', 'email' => 'walkin@example.com']],
        ])->assertOk();
        $check = ConflictCheck::findOrFail($response->json('conflict_check.id'));
        $this->assertSame($admin->id, $check->performed_by_id);
        $this->assertNotNull($check->performed_at);
        $this->assertSame('Walk-in Enquiry', $check->search_terms['subjects'][0]['name']);
        $this->assertIsArray($check->matches);

        $activity = Activity::where('description', 'conflict_check_run')->where('subject_id', $check->id)->first();
        $this->assertNotNull($activity);
        $this->assertSame($admin->id, $activity->causer_id);

        $this->actingAsUser($admin)->post("/conflict-checks/{$check->id}/review", [
            'decision' => 'reviewed_and_cleared',
            'reason' => 'There is nothing to clear because the search was clear.',
        ])->assertSessionHasErrors('decision');

        Contact::factory()->forFirm($firm)->create(['name' => 'Walk-in Enquiry']);
        $found = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Walk-in Enquiry', 'role' => 'client']],
        ])->json('conflict_check.id');
        $this->actingAsUser($admin)->post("/conflict-checks/{$found}/review", [
            'decision' => 'reviewed_and_cleared',
            'reason' => 'Same person, previous enquiry, no adverse file.',
        ])->assertRedirect();
        $this->assertNotNull(Activity::where('description', 'conflict_check_reviewed')->where('subject_id', $found)->first());

        $this->actingAsUser($admin)->delete("/conflict-checks/{$check->id}")->assertStatus(405);
        try {
            $check->delete();
            $this->fail('A conflict check was deleted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
        }
        $this->assertDatabaseHas('conflict_checks', ['id' => $check->id]);
        $this->assertDatabaseHas('conflict_checks', ['id' => $found]);
    }

    public function test_creating_a_client_runs_a_check_and_blocks_when_a_conflict_is_found(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill(['full_name' => 'Alex Administrator'])->save();
        Contact::factory()->forFirm($firm)->create(['name' => 'Known Client', 'email' => 'known.client@example.com']);

        $this->actingAsUser($admin)->post('/contacts', [
            'type' => 'individual',
            'name' => 'Known Client',
            'first_name' => 'Known',
            'last_name' => 'Client',
            'email' => 'new.address@example.com',
        ])->assertSessionHasErrors('conflict_check');
        $this->assertSame(1, Contact::where('firm_id', $firm->id)->count());
        $this->assertDatabaseHas('conflict_checks', ['firm_id' => $firm->id, 'result' => 'conflict_found']);

        $this->actingAsUser($admin)->post('/contacts', [
            'type' => 'individual',
            'name' => 'Truly New Client',
            'first_name' => 'Truly',
            'last_name' => 'New',
            'email' => 'truly.new@example.com',
        ])->assertRedirect();
        $created = Contact::where('email', 'truly.new@example.com')->firstOrFail();
        $this->assertNotNull($created->conflict_check_cleared_at);
        $this->assertDatabaseHas('conflict_checks', [
            'contact_id' => $created->id,
            'result' => 'clear',
        ]);
    }

    public function test_matter_description_and_staff_own_interest_are_searched(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        User::factory()->forFirm($firm)->create([
            'full_name' => 'Patricia Owninterest',
            'email' => 'patricia@firm.test',
        ]);
        Matter::factory()->forFirm($firm, $admin)->create([
            'name' => 'Lease dispute',
            'description' => 'The file mentions Zebediah Quornton in the background.',
            'matter_number' => 'MAT-0099',
        ]);

        $staff = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Patricia Owninterest', 'role' => 'client']],
        ])->assertOk();
        $staffReasons = collect($staff->json('conflict_check.matches'))->flatMap(fn ($match) => $match['reasons'])->implode(' ');
        $this->assertStringContainsString('Own interest', $staffReasons);

        $file = $this->actingAsUser($admin)->postJson('/conflict-checks', [
            'subjects' => [['name' => 'Zebediah Quornton', 'role' => 'client']],
        ])->assertOk();
        $this->assertTrue(collect($file->json('conflict_check.matches'))->contains(fn ($match) => $match['kind'] === 'matter'));
    }
}
