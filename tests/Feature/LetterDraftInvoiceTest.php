<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LetterDraftInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sending_a_client_care_letter_does_not_create_an_invoice(): void
    {
        Mail::fake();
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter('client_care');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(MatterLetter::STATUS_SENT, $letter->fresh()->status);
        $this->assertSame(0, Invoice::where('matter_id', $matter->id)->count());
        $this->assertSame(0, InvoiceEmail::count());
    }

    public function test_staff_can_open_a_draft_invoice_after_sending_the_client_care_letter(): void
    {
        Mail::fake();
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter('client_care');
        TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60,
            'rate' => 200,
            'amount' => 200,
            'billable' => true,
            'billed' => false,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $this->actingAsUser($admin)
            ->post("/matters/{$matter->id}/letters/{$letter->id}/draft-invoice")
            ->assertRedirect();

        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
        $this->assertNull($invoice->sent_at);
        $this->assertSame(0, InvoiceEmail::count());
        Mail::assertSentCount(1);
    }

    public function test_marking_a_letter_of_authority_as_posted_can_open_the_draft_form_for_that_matter(): void
    {
        Mail::fake();
        [$firm, $admin, $matter] = $this->matterWithLetter('client_care');
        $letter = MatterLetter::where('matter_id', $matter->id)->where('kind', 'authority')->firstOrFail();

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/posted")
            ->assertRedirect();

        $this->actingAsUser($admin)
            ->post("/matters/{$matter->id}/letters/{$letter->id}/draft-invoice")
            ->assertRedirect(route('billing.create', ['matter_id' => $matter->id]));

        $this->assertSame(0, Invoice::where('matter_id', $matter->id)->count());

        $this->actingAsUser($admin)
            ->get('/billing/create?matter_id='.$matter->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Billing/Create')
                ->where('selectedMatterId', $matter->id));
    }

    public function test_an_unsent_letter_cannot_open_a_draft_invoice(): void
    {
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter('client_care');

        $this->actingAsUser($admin)
            ->post("/matters/{$matter->id}/letters/{$letter->id}/draft-invoice")
            ->assertStatus(422);

        $this->assertSame(0, Invoice::count());
    }

    public function test_an_unassigned_lawyer_cannot_raise_the_draft_after_a_letter_is_sent(): void
    {
        Mail::fake();
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter('client_care');
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $this->actingAsUser($lawyer)
            ->post("/matters/{$matter->id}/letters/{$letter->id}/draft-invoice")
            ->assertForbidden();

        $this->assertSame(0, Invoice::count());
    }

    public function test_an_assigned_lawyer_can_raise_the_draft_after_a_letter_is_sent(): void
    {
        Mail::fake();
        [$firm, $admin, $matter, $letter] = $this->matterWithLetter('client_care');
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');
        $this->assignToMatter($lawyer, $matter);
        TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 30,
            'rate' => 180,
            'amount' => 90,
            'billable' => true,
            'billed' => false,
        ]);

        $this->actingAsUser($admin)->post("/matters/{$matter->id}/letters/{$letter->id}/send", [
            'confirmed' => true,
        ])->assertRedirect();

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canRaiseDraftInvoice', true));

        $this->actingAsUser($lawyer)
            ->post("/matters/{$matter->id}/letters/{$letter->id}/draft-invoice")
            ->assertRedirect();

        $invoice = Invoice::where('matter_id', $matter->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->invoice_number);
        $this->assertSame(0, InvoiceEmail::count());
    }

    /**
     * @return array{0: mixed, 1: User, 2: Matter, 3: MatterLetter}
     */
    private function matterWithLetter(string $kind): array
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
            'name' => 'Letter follow-up matter',
            'practice_area' => 'employment',
            'fee_arrangement' => 'hourly_rate',
            'responsible_user_id' => $admin->id,
            'contact_ids' => [$contact->id],
            'conflict_check_id' => $this->clearedConflictCheckId($admin, $contact),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $matter = Matter::where('name', 'Letter follow-up matter')->firstOrFail();
        $letter = MatterLetter::where('matter_id', $matter->id)->where('kind', $kind)->firstOrFail();

        return [$firm, $admin, $matter, $letter];
    }
}
