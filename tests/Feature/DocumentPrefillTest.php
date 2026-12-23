<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Support\InvoicePdf;
use App\Support\Letters\LetterCatalogue;
use App\Support\Letters\LetterDocx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentPrefillTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_care_and_authority_letters_are_prefilled_before_send(): void
    {
        Mail::fake();
        [$firm, $admin, $matter] = $this->readyMatter();

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('letters.0.party_details.client_name', 'Ann Example')
                ->where('letters.0.party_details.client_reference', fn ($value) => filled($value))
                ->where('letters.0.party_details.client_email', 'ann@example.test')
                ->where('letters.0.party_details.client_phone', '07700900111')
                ->where('letters.0.party_details.matter_name', 'Prefill matter')
                ->where('letters.0.party_details.matter_reference', $matter->matter_number)
                ->where('letters.0.party_details.practice_area', 'Employment')
                ->where('letters.0.party_details.fee_earner_name', $admin->full_name)
                ->where('letters.0.party_details.date', now()->timezone('Europe/London')->format('d.m.Y'))
                ->where('letters.0.client_email', 'ann@example.test')
                ->where('letters.1.kind', 'authority')
                ->where('letters.1.party_details.client_email', 'ann@example.test'));

        foreach (['client_care', 'authority'] as $kind) {
            $letter = MatterLetter::where('matter_id', $matter->id)->where('kind', $kind)->firstOrFail();
            $preview = $this->actingAsUser($admin)
                ->getJson("/matters/{$matter->id}/letters/{$letter->id}/preview")
                ->assertOk()
                ->json();

            $this->assertSame('Ann Example', $preview['party_details']['client_name']);
            $this->assertSame('ann@example.test', $preview['party_details']['client_email']);
            $this->assertStringContainsString('Ann Example', $preview['text']);
            $this->assertStringContainsString($matter->matter_number, $preview['text']);
            $this->assertStringContainsString('Client reference:', $preview['text']);
            $this->assertStringNotContainsString('${client_name}', $preview['text']);
        }

        Mail::assertNothingSent();
    }

    public function test_a_firm_letter_template_keeps_its_own_wording_and_only_fills_merge_fields(): void
    {
        [$firm, $admin, $matter] = $this->readyMatter();
        $this->actingAsUser($admin)->post('/settings/letter-templates', [
            'kind' => 'client_care',
            'matter_type' => 'employment',
            'file' => $this->docx("FIRM_WORDING_STAYS\nDear \${client_name},\nRef \${matter_reference}."),
        ])->assertRedirect();

        $matter = $this->openMatter($admin, $matter->contacts()->first(), 'Second prefill matter');
        $letter = MatterLetter::where('matter_id', $matter->id)->where('kind', 'client_care')->firstOrFail();
        $text = LetterDocx::plainText(Storage::disk('local')->path($letter->document->s3_key));

        $this->assertStringContainsString('FIRM_WORDING_STAYS', $text);
        $this->assertStringContainsString('Ann Example', $text);
        $this->assertStringContainsString($matter->matter_number, $text);
        $this->assertStringNotContainsString('${client_name}', $text);
    }

    public function test_a_letter_warns_when_the_client_has_no_email(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'first_name' => 'Ann',
            'last_name' => 'Example',
            'email' => null,
            'phone' => '07700900111',
            'address' => ['line1' => '1 High Street', 'city' => 'London', 'postcode' => 'SW1A 1AA'],
        ]);
        $matter = $this->openMatter($admin, $contact, 'No email matter');

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('letters.0.client_email', null)
                ->where('letters.0.party_details.client_email', '')
                ->where('letters.0.missing_fields', fn ($fields) => collect($fields)->contains('Client’s email')));
    }

    public function test_a_draft_invoice_shows_client_and_matter_details_before_send(): void
    {
        [$firm, $admin, $matter] = $this->readyMatter();
        $invoice = Invoice::factory()->forMatter($matter)->create([
            'status' => 'draft',
            'invoice_number' => null,
        ]);

        $this->actingAsUser($admin)->get("/billing/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('partyDetails.client_name', 'Ann Example')
                ->where('partyDetails.client_reference', fn ($value) => filled($value))
                ->where('partyDetails.client_email', 'ann@example.test')
                ->where('partyDetails.client_phone', '07700900111')
                ->where('partyDetails.matter_name', 'Prefill matter')
                ->where('partyDetails.matter_reference', $matter->matter_number)
                ->where('partyDetails.practice_area', 'Employment')
                ->where('partyDetails.fee_earner_name', $admin->full_name)
                ->where('partyDetails.date', now()->timezone('Europe/London')->format('d.m.Y'))
                ->where('invoice.matter.contacts.0.email', 'ann@example.test'));

        $html = view('invoices.pdf', InvoicePdf::viewData($invoice->fresh(['matter.contacts', 'matter.responsibleUser']), $firm))->render();
        $this->assertStringContainsString('Ann Example', $html);
        $this->assertStringContainsString('Client ref:', $html);
        $this->assertStringContainsString('1 High Street', $html);
        $this->assertStringContainsString('ann@example.test', $html);
        $this->assertStringContainsString('07700900111', $html);
        $this->assertStringContainsString('Prefill matter', $html);
        $this->assertStringContainsString($matter->matter_number, $html);
        $this->assertStringContainsString('Employment', $html);
        $this->assertStringContainsString($admin->full_name, $html);
        $this->assertStringContainsString(now()->timezone('Europe/London')->format('d.m.Y'), $html);
    }

    /**
     * @return array{0: mixed, 1: \App\Models\User, 2: Matter}
     */
    private function readyMatter(): array
    {
        [$firm, $admin] = $this->createFirmAndAdmin([
            'timezone' => 'Europe/London',
            'letter_from_email' => 'office@example.test',
        ]);
        $admin->forceFill(['full_name' => 'Admin User'])->save();
        $contact = Contact::factory()->forFirm($firm)->create([
            'name' => 'Ann Example',
            'first_name' => 'Ann',
            'last_name' => 'Example',
            'email' => 'ann@example.test',
            'phone' => '07700900111',
            'address' => ['line1' => '1 High Street', 'city' => 'London', 'postcode' => 'SW1A 1AA'],
        ]);
        $matter = $this->openMatter($admin, $contact, 'Prefill matter');

        return [$firm, $admin, $matter];
    }

    private function openMatter($admin, Contact $contact, string $name): Matter
    {
        $this->actingAsUser($admin)->post('/matters', [
            'name' => $name,
            'practice_area' => 'employment',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Matter::where('name', $name)->firstOrFail();
    }

    private function docx(string $body): \Illuminate\Http\UploadedFile
    {
        $lines = preg_split("/\r\n|\n|\r/", $body) ?: [];
        $temporary = tempnam(sys_get_temp_dir(), 'letter-docx');
        $path = $temporary.'.docx';
        @unlink($temporary);
        LetterDocx::writeLines($lines, $path);

        return new \Illuminate\Http\UploadedFile($path, 'template.docx', LetterDocx::MIME, null, true);
    }
}
