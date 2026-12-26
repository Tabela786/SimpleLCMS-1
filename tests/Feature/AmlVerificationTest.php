<?php

namespace Tests\Feature;

use App\Models\AmlVerification;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Matter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AmlVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_individual_and_company_checks_can_be_saved_with_a_linked_document(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Dummy Client', 'type' => 'individual']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Dummy AML file']);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);
        $document = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'dummy-passport.pdf',
            'original_name' => 'dummy-passport.pdf',
            'folder' => 'Dummy AML file',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        $this->actingAsUser($admin)->post("/contacts/{$contact->id}/aml", [
            'entity_type' => 'individual',
            'id_document_type' => 'passport',
            'id_document_reference' => 'DUMMY123',
            'id_issued_at' => '2020-01-15',
            'id_expires_at' => now()->addYear()->toDateString(),
            'document_id' => $document->id,
            'proof_of_address_type' => 'utility_bill',
            'proof_of_address_date' => '2026-11-01',
            'aml_risk_level' => 'low',
            'pep_sanctions_status' => 'clear',
            'pep_sanctions_checked_at' => '2026-12-01',
            'verification_status' => 'verified',
            'next_review_at' => '2027-12-01',
        ])->assertRedirect()->assertSessionHas('success');

        $record = AmlVerification::where('contact_id', $contact->id)->firstOrFail();
        $this->assertSame($document->id, $record->document_id);
        $this->assertSame($admin->id, $record->verified_by);
        $this->assertNotNull($record->verified_at);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'aml_verification_created',
            'subject_id' => $record->id,
        ]);

        $this->actingAsUser($admin)->post("/contacts/{$contact->id}/aml", [
            'entity_type' => 'company',
            'company_number' => '12345678',
            'ubo_notes' => 'Dummy PSC: Alex Example',
            'id_document_type' => 'certificate_of_incorporation',
            'aml_risk_level' => 'medium',
            'pep_sanctions_status' => 'clear',
            'verification_status' => 'pending',
        ])->assertRedirect();

        $record->refresh();
        $this->assertSame('company', $record->entity_type);
        $this->assertSame('12345678', $record->company_number);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'aml_verification_updated',
            'subject_id' => $record->id,
        ]);

        $this->actingAsUser($admin)->get("/contacts/{$contact->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('amlVerification.company_number', '12345678')
                ->where('amlVerification.entity_type', 'company'));
    }

    public function test_expired_and_expiring_soon_are_calculated_and_shown_on_the_matter(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Dummy Expiry Client']);
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $expired = AmlVerification::create([
            'firm_id' => $firm->id,
            'contact_id' => $contact->id,
            'entity_type' => 'individual',
            'aml_risk_level' => 'low',
            'pep_sanctions_status' => 'clear',
            'verification_status' => 'verified',
            'id_expires_at' => now()->subDay()->toDateString(),
            'verified_by' => $admin->id,
            'verified_at' => now()->subYear(),
        ]);
        $this->assertSame('expired', $expired->effectiveStatus());
        $this->assertSame('Expired', $expired->summaryLabel());

        $expired->update(['id_expires_at' => now()->addDays(14)->toDateString()]);
        $expired->refresh();
        $this->assertTrue($expired->expiringSoon());
        $this->assertSame('Expiring in 14d', $expired->summaryLabel());

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('clientAml.contact_id', $contact->id)
                ->where('clientAml.summary', 'Expiring in 14d')
                ->where('clientAml.href', '/contacts/'.$contact->id.'#aml'));
    }

    public function test_another_firm_cannot_read_or_save_an_aml_check(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create(['name' => 'Dummy Isolated Client']);
        AmlVerification::create([
            'firm_id' => $firm->id,
            'contact_id' => $contact->id,
            'entity_type' => 'individual',
            'aml_risk_level' => 'low',
            'pep_sanctions_status' => 'pending',
            'verification_status' => 'unverified',
        ]);

        [, $otherAdmin] = $this->createFirmAndAdmin();
        $this->actingAsUser($otherAdmin)->get("/contacts/{$contact->id}")->assertNotFound();
        $this->actingAsUser($otherAdmin)->post("/contacts/{$contact->id}/aml", [
            'entity_type' => 'individual',
            'aml_risk_level' => 'high',
            'pep_sanctions_status' => 'clear',
            'verification_status' => 'verified',
        ])->assertNotFound();

        $this->assertSame('unverified', AmlVerification::acrossAllFirms()->where('contact_id', $contact->id)->value('verification_status'));
    }
}
