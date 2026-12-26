<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\User;
use App\Services\SraAuditReady\SraAuditReadyDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use ZipArchive;

class ClientUpdateTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_sending_a_client_care_letter_records_the_client_update(): void
    {
        Mail::fake();
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter();

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $matter->refresh();
        $this->assertNotNull($matter->last_client_update_at);
        $this->assertSame($admin->id, $matter->last_client_update_by);
        $this->assertStringContainsString('client care letter', strtolower((string) $matter->last_client_update_note));
        $this->assertDatabaseHas('activity_log', [
            'description' => 'client_update_recorded',
            'subject_id' => $matter->id,
        ]);
        Mail::assertSentCount(1);
    }

    public function test_staff_can_log_a_client_update_in_one_click(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $this->assignToMatter($admin, $matter);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/client-update", [
            'note' => 'Telephone update on next steps.',
        ])->assertRedirect();

        $matter->refresh();
        $this->assertSame('Telephone update on next steps.', $matter->last_client_update_note);
        $this->assertNotNull($matter->last_client_update_at);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('clientUpdate.last_update_note', 'Telephone update on next steps.')
                ->has('clientUpdate.last_update_on'));
    }

    public function test_overdue_client_updates_follow_the_firm_interval(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'Europe/London'));
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill([
            'sra_audit_ready_enabled' => true,
            'client_update_interval_days' => 28,
        ])->save();

        $amber = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Amber update matter']);
        $amber->forceFill(['last_client_update_at' => now()->subDays(30)])->save();
        $red = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Red update matter']);
        $red->forceFill(['last_client_update_at' => now()->subDays(43)])->save();
        $fresh = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Fresh update matter']);
        $fresh->forceFill(['last_client_update_at' => now()->subDays(10)])->save();

        $item = collect(app(SraAuditReadyDashboard::class)->build($firm->fresh())['items'])->firstWhere('key', 'client_updates');
        $this->assertSame('red', $item['status']);
        $this->assertSame(2, $item['count']);
        $this->assertStringContainsString('firm practice', strtolower($item['tip']));
        $this->assertStringContainsString('paragraph 8.6', $item['citation']);
        $this->assertTrue(collect($item['records'])->contains(fn ($row) => str_contains($row['label'], $amber->matter_number)));
        $this->assertTrue(collect($item['records'])->contains(fn ($row) => str_contains($row['label'], $red->matter_number)));
        $this->assertFalse(collect($item['records'])->contains(fn ($row) => str_contains($row['label'], $fresh->matter_number)));

        Carbon::setTestNow();
    }

    public function test_audit_pack_csv_includes_client_update_columns(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill(['sra_audit_ready_enabled' => true])->save();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $matter->forceFill([
            'last_client_update_at' => now()->subDays(3),
            'last_client_update_note' => 'Dummy update',
            'last_client_update_by' => $admin->id,
        ])->save();

        $response = $this->actingAsUser($admin)->post('/compliance/sra-audit-ready/export', [
            'from' => now()->subYear()->toDateString(),
            'to' => now()->toDateString(),
        ]);
        $response->assertOk();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()) === true);
        $csv = (string) $zip->getFromName('01-matters-compliance-checklist.csv');
        $zip->close();

        $this->assertStringContainsString('last_client_update_at,client_update_status', $csv);
        $this->assertStringContainsString($matter->matter_number, $csv);
    }

    public function test_firm_a_cannot_log_an_update_on_firm_b_matter(): void
    {
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $matterB = Matter::factory()->forFirm($firmB, $adminB)->create();

        $this->actingAsUser($adminA)->post("/matters/{$matterB->id}/client-update", [
            'note' => 'Should not land on firm B',
        ])->assertNotFound();

        $this->assertNull($matterB->fresh()->last_client_update_at);
    }

    public function test_partner_can_change_the_firm_client_update_interval(): void
    {
        [$firm] = $this->createFirmAndAdmin();
        $partner = User::factory()->forFirm($firm)->create(['role' => 'partner']);
        $this->assignFirmRole($partner, 'partner');

        $this->actingAsUser($partner)->put('/settings/client-update-interval', [
            'client_update_interval_days' => 21,
        ])->assertRedirect();

        $this->assertSame(21, (int) $firm->fresh()->client_update_interval_days);

        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $this->actingAsUser($lawyer)->put('/settings/client-update-interval', [
            'client_update_interval_days' => 14,
        ])->assertForbidden();
    }

    /**
     * @return array{0: Firm, 1: User, 2: Matter, 3: MatterLetter}
     */
    private function matterWithLetter(): array
    {
        [$firm, $admin] = $this->createFirmAndAdmin(['letter_from_email' => 'office@example.test']);
        $contact = Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'first_name' => 'Ann',
            'last_name' => 'Example',
            'email' => 'ann@example.test',
            'address' => ['line1' => '1 High Street', 'city' => 'London', 'postcode' => 'SW1A 1AA'],
        ]);

        $this->actingAsUser($admin)->post('/matters', [
            'name' => 'Client update matter',
            'practice_area' => 'employment',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $matter = Matter::where('name', 'Client update matter')->firstOrFail();
        $letter = MatterLetter::where('matter_id', $matter->id)->where('kind', 'client_care')->firstOrFail();

        return [$firm, $admin, $matter, $letter];
    }
}
