<?php

namespace Tests\Feature;

use App\Mail\MatterLetterMail;
use App\Models\Contact;
use App\Models\Document;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\User;
use App\Support\Letters\LetterCatalogue;
use App\Support\Letters\LetterDocx;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MatterLetterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sample_is_used_when_the_firm_has_no_template_and_nothing_is_emailed(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = $this->client($firm, 'Ann Example', 'ann@example.test');

        $matter = $this->openMatter($admin, $contact, 'employment');

        $this->assertSame(2, MatterLetter::where('matter_id', $matter->id)->count());

        $care = $this->letter($matter, 'client_care');
        $authority = $this->letter($matter, 'authority');

        $this->assertTrue($care->used_sample_template);
        $this->assertTrue($authority->used_sample_template);
        $this->assertSame(MatterLetter::STATUS_DRAFT, $care->status);

        $text = $this->textOf($care);
        $this->assertStringStartsWith(LetterCatalogue::SAMPLE_BANNER, $text);
        $this->assertStringContainsString('Ann Example', $text);
        $this->assertStringContainsString($matter->matter_number, $text);
        $this->assertStringNotContainsString('${client_name}', $text);
        $this->assertStringNotContainsString('${matter_reference}', $text);

        $this->assertDatabaseHas('activity_log', [
            'description' => 'letter_prepared',
            'subject_type' => MatterLetter::class,
            'subject_id' => $care->id,
            'causer_id' => $admin->id,
        ]);

        Mail::assertNothingSent();
    }

    public function test_the_right_template_is_used_and_only_merge_fields_change(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();

        $employment = <<<'TXT'
EMPLOYMENT_CARE_SENTINEL
Dear ${client_name},
Reference ${matter_reference}.
The firm wording stays exactly as typed.
TXT;
        $family = "FAMILY_CARE_SENTINEL\nDear \${client_name},";
        $default = "DEFAULT_CARE_SENTINEL\nDear \${client_name},";
        $civil = "CIVIL_CARE_SENTINEL\nDear \${client_name},";

        $this->upload($admin, 'client_care', 'employment', $employment);
        $this->upload($admin, 'client_care', 'family', $family);
        $this->upload($admin, 'client_care', 'default', $default);
        $this->upload($admin, 'client_care', 'civil_debt', $civil);

        $template = LetterTemplate::where('firm_id', $firm->id)
            ->where('kind', 'client_care')
            ->where('matter_type', 'employment')
            ->firstOrFail();
        $storedPath = Storage::disk('local')->path($template->storage_path);
        $before = md5_file($storedPath);
        $templateText = LetterDocx::plainText($storedPath);

        $contact = $this->client($firm, 'Ann Example', 'ann@example.test');
        $employmentMatter = $this->openMatter($admin, $contact, 'employment', 'Employment matter');
        $familyMatter = $this->openMatter($admin, $contact, 'family_law', 'Family matter');
        $otherMatter = $this->openMatter($admin, $contact, 'conveyancing', 'Conveyancing matter');
        $civilMatter = $this->openMatter($admin, $contact, 'litigation', 'Litigation matter');

        $this->assertSame($before, md5_file($storedPath));

        $employmentText = $this->textOf($this->letter($employmentMatter, 'client_care'));
        $expected = str_replace(
            ['${client_name}', '${matter_reference}'],
            ['Ann Example', $employmentMatter->matter_number],
            $templateText,
        );
        $this->assertSame($expected, $employmentText);
        $this->assertStringContainsString('EMPLOYMENT_CARE_SENTINEL', $employmentText);
        $this->assertStringContainsString('The firm wording stays exactly as typed.', $employmentText);
        $this->assertStringNotContainsString('FAMILY_CARE_SENTINEL', $employmentText);

        $this->assertStringContainsString('FAMILY_CARE_SENTINEL', $this->textOf($this->letter($familyMatter, 'client_care')));
        $this->assertStringNotContainsString('EMPLOYMENT_CARE_SENTINEL', $this->textOf($this->letter($familyMatter, 'client_care')));
        $this->assertStringContainsString('DEFAULT_CARE_SENTINEL', $this->textOf($this->letter($otherMatter, 'client_care')));
        $this->assertStringContainsString('CIVIL_CARE_SENTINEL', $this->textOf($this->letter($civilMatter, 'client_care')));

        $this->assertFalse($this->letter($employmentMatter, 'client_care')->used_sample_template);
        $this->assertTrue($this->letter($employmentMatter, 'authority')->used_sample_template);

        Mail::assertNothingSent();
    }

    public function test_templates_and_letters_stay_inside_the_firm(): void
    {
        Mail::fake();
        [$firmA, $adminA] = $this->createFirmAndAdmin();
        [$firmB, $adminB] = $this->createFirmAndAdmin();

        $contactA = $this->client($firmA, 'Ann Example', 'ann@example.test');
        $contactB = $this->client($firmB, 'Ben Example', 'ben@example.test');

        $this->upload($adminA, 'client_care', 'employment', "FIRM_A_ONLY_WORDING\nDear \${client_name},");

        $matterA = $this->openMatter($adminA, $contactA, 'employment', 'Firm A matter');
        $matterB = $this->openMatter($adminB, $contactB, 'employment', 'Firm B matter');

        $this->assertStringContainsString('FIRM_A_ONLY_WORDING', $this->textOf($this->letter($matterA, 'client_care')));
        $this->assertStringNotContainsString('FIRM_A_ONLY_WORDING', $this->textOf($this->letter($matterB, 'client_care')));
        $this->assertStringStartsWith(LetterCatalogue::SAMPLE_BANNER, $this->textOf($this->letter($matterB, 'client_care')));

        $letterA = $this->letter($matterA, 'client_care');
        $templateA = LetterTemplate::acrossAllFirms()->where('firm_id', $firmA->id)->firstOrFail();

        $this->actingAsUser($adminB)->get("/matters/{$matterA->id}")->assertNotFound();
        $this->actingAsUser($adminB)->post("/matters/{$matterA->id}/letters/{$letterA->id}/send", [
            'confirmed' => true,
        ])->assertNotFound();
        $this->actingAsUser($adminB)->get("/settings/letter-templates/{$templateA->id}/download")->assertNotFound();

        Mail::assertNothingSent();
    }

    public function test_a_draft_letter_can_be_discarded_and_a_sent_letter_cannot(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->openMatter($admin, $this->client($firm, 'Ann Example', 'ann@example.test'), 'employment');
        $draft = $this->letter($matter, 'client_care');
        $authority = $this->letter($matter, 'authority');

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Matters/Show')
                ->has('letters', 2)
                ->where('letters.0.kind_label', 'Client care letter')
                ->where('letters.1.kind_label', 'Letter of authority'));

        $this->actingAsUser($admin)
            ->delete("/matters/{$matter->id}/letters/{$draft->id}")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull(MatterLetter::acrossAllFirms()->find($draft->id));

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$authority->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $this->actingAsUser($admin)
            ->delete("/matters/{$matter->id}/letters/{$authority->id}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(MatterLetter::STATUS_SENT, $authority->fresh()->status);

        [, $otherAdmin] = $this->createFirmAndAdmin();
        $this->actingAsUser($otherAdmin)
            ->delete("/matters/{$matter->id}/letters/{$authority->id}")
            ->assertNotFound();

        Mail::assertSent(MatterLetterMail::class);
    }

    public function test_send_emails_the_client_from_the_firm_address_and_is_logged(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->update(['letter_from_email' => 'accounts@example.test']);
        $contact = $this->client($firm, 'Ann Example', 'ann@example.test');
        $matter = $this->openMatter($admin, $contact, 'employment');
        $letter = $this->letter($matter, 'client_care');

        Mail::assertNothingSent();

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHas('success');

        $letter->refresh();
        $this->assertSame(MatterLetter::STATUS_SENT, $letter->status);
        $this->assertSame('ann@example.test', $letter->sent_to);
        $this->assertSame($admin->id, $letter->sent_by_id);

        Mail::assertSent(MatterLetterMail::class, function (MatterLetterMail $mail) {
            return $mail->hasTo('ann@example.test')
                && $mail->envelope()->from->address === 'accounts@example.test'
                && $mail->chaser === false
                && count($mail->attachments()) === 1;
        });

        $this->assertDatabaseHas('activity_log', [
            'description' => 'letter_sent',
            'subject_id' => $letter->id,
            'causer_id' => $admin->id,
        ]);
    }

    public function test_send_falls_back_to_the_application_address(): void
    {
        Mail::fake();
        config(['mail.from.address' => 'fallback@example.test']);
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->openMatter($admin, $this->client($firm, 'Ann Example', 'ann@example.test'), 'employment');
        $letter = $this->letter($matter, 'client_care');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        Mail::assertSent(MatterLetterMail::class, function (MatterLetterMail $mail) {
            return $mail->envelope()->from->address === 'fallback@example.test';
        });
    }

    public function test_a_client_without_email_is_not_emailed_and_can_be_marked_posted(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $contact = $this->client($firm, 'Ann Example', null);
        $matter = $this->openMatter($admin, $contact, 'employment');
        $letter = $this->letter($matter, 'client_care');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHas('error');

        Mail::assertNothingSent();
        $this->assertSame(MatterLetter::STATUS_DRAFT, $letter->fresh()->status);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/posted")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(MatterLetter::STATUS_POSTED, $letter->fresh()->status);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'letter_posted',
            'subject_id' => $letter->id,
            'causer_id' => $admin->id,
        ]);
        Mail::assertNothingSent();
    }

    public function test_a_corrected_file_can_be_uploaded_and_a_signed_copy_recorded(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->openMatter($admin, $this->client($firm, 'Ann Example', 'ann@example.test'), 'employment');
        $letter = $this->letter($matter, 'client_care');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/replace", [
            'file' => $this->docx("CORRECTED_WORDING\nKept by the fee earner."),
        ])->assertRedirect()->assertSessionHas('success');

        $letter->refresh();
        $this->assertStringContainsString('CORRECTED_WORDING', $this->textOf($letter));
        $this->assertFalse($letter->used_sample_template);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'letter_edited',
            'subject_id' => $letter->id,
            'causer_id' => $admin->id,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/signed", [
            'file' => UploadedFile::fake()->create('signed.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(MatterLetter::STATUS_SIGNED, $letter->fresh()->status);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'letter_signed',
            'subject_id' => $letter->id,
            'causer_id' => $admin->id,
        ]);
    }

    public function test_only_the_fee_earner_or_a_firm_admin_can_send(): void
    {
        Mail::fake();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create();
        $this->assignFirmRole($lawyer, 'lawyer');
        $viewer = User::factory()->forFirm($firm)->create();
        $role = Role::create(['name' => 'file_viewer', 'guard_name' => 'web', 'firm_id' => $firm->id]);
        $role->givePermissionTo(['view_matters', 'view_documents']);
        $viewer->syncRoles([$role]);

        $matter = $this->openMatter($admin, $this->client($firm, 'Ann Example', 'ann@example.test'), 'employment', 'Lawyer matter', $lawyer);
        $this->assignToMatter($viewer, $matter);
        $letter = $this->letter($matter, 'client_care');

        $this->actingAsUser($viewer)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertForbidden();
        Mail::assertNothingSent();

        $this->actingAsUser($lawyer)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHas('success');

        Mail::assertSent(MatterLetterMail::class, 1);
    }

    public function test_a_chaser_is_listed_after_seven_days_and_is_not_sent_by_itself(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'Europe/London'));

        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = $this->openMatter($admin, $this->client($firm, 'Ann Example', 'ann@example.test'), 'employment');
        $letter = $this->letter($matter, 'client_care');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();
        Mail::assertSent(MatterLetterMail::class, 1);

        Carbon::setTestNow(Carbon::parse('2026-03-07 09:00:00', 'Europe/London'));
        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('letters.0.kind', 'client_care')
                ->where('letters.0.chaser', null));
        Mail::assertSent(MatterLetterMail::class, 1);

        Carbon::setTestNow(Carbon::parse('2026-03-08 09:00:00', 'Europe/London'));
        $this->artisan('app:prepare-letter-chasers')->assertSuccessful();
        Mail::assertSent(MatterLetterMail::class, 1);

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('letters.0.chaser.pending', true)
                ->where('letters.0.chaser.status_label', 'Chaser ready'));

        $this->assertDatabaseHas('activity_log', [
            'description' => 'chaser_prepared',
            'subject_id' => $letter->id,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/chaser/send", [
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHas('success');

        Mail::assertSent(MatterLetterMail::class, function (MatterLetterMail $mail) {
            return $mail->chaser === true && $mail->hasTo('ann@example.test');
        });
        $this->assertDatabaseHas('activity_log', [
            'description' => 'chaser_sent',
            'subject_id' => $letter->id,
            'causer_id' => $admin->id,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-15 09:00:00', 'Europe/London'));
        $this->artisan('app:prepare-letter-chasers')->assertSuccessful();
        $this->assertTrue($letter->fresh()->chaser_pending);
        Mail::assertSent(MatterLetterMail::class, 2);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/chaser/send", [
            'confirmed' => true,
        ])->assertRedirect();

        Carbon::setTestNow(Carbon::parse('2026-03-22 09:00:00', 'Europe/London'));
        $this->artisan('app:prepare-letter-chasers')->assertSuccessful();
        $fresh = $letter->fresh();
        $this->assertFalse($fresh->chaser_pending);
        $this->assertSame(2, $fresh->chasers_sent);
        Mail::assertSent(MatterLetterMail::class, 3);
    }

    public function test_a_lawyer_cannot_upload_the_firms_templates(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create();
        $this->assignFirmRole($lawyer, 'lawyer');

        $this->actingAsUser($lawyer)->post('/settings/letter-templates', [
            'kind' => 'client_care',
            'matter_type' => 'employment',
            'file' => $this->docx('Lawyer attempt'),
        ])->assertForbidden();

        $this->actingAsUser($admin)->get('/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('canManageLetterTemplates', true)
                ->has('letterMergeFields', count(LetterCatalogue::MERGE_FIELDS)));
    }

    private function client(mixed $firm, string $name, ?string $email): Contact
    {
        return Contact::factory()->forFirm($firm)->create([
            'name' => $name,
            'email' => $email,
            'address' => [
                'line1' => '1 High Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
            ],
        ]);
    }

    private function openMatter(User $user, Contact $contact, string $area, string $name = 'Example matter', ?User $responsible = null): Matter
    {
        $responsible ??= $user;

        $this->actingAsUser($user)->post('/matters', [
            'name' => $name,
            'practice_area' => $area,
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $responsible->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($user, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Matter::where('firm_id', $user->firm_id)->where('name', $name)->firstOrFail();
    }

    private function upload(User $user, string $kind, string $matterType, string $body): void
    {
        $this->actingAsUser($user)->post('/settings/letter-templates', [
            'kind' => $kind,
            'matter_type' => $matterType,
            'file' => $this->docx($body),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function docx(string $body): UploadedFile
    {
        $lines = preg_split("/\r\n|\n|\r/", $body) ?: [];
        $temporary = tempnam(sys_get_temp_dir(), 'letter-docx');
        $path = $temporary.'.docx';
        @unlink($temporary);
        LetterDocx::writeLines($lines, $path);

        return new UploadedFile($path, 'template.docx', LetterDocx::MIME, null, true);
    }

    private function letter(Matter $matter, string $kind): MatterLetter
    {
        return MatterLetter::acrossAllFirms()->where('matter_id', $matter->id)->where('kind', $kind)->firstOrFail();
    }

    private function textOf(MatterLetter $letter): string
    {
        $document = Document::acrossAllFirms()->findOrFail($letter->document_id);

        return LetterDocx::plainText(Storage::disk('local')->path($document->s3_key));
    }
}
