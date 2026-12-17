<?php

namespace Tests\Feature;

use App\Models\Matter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_solicitor_cannot_access_billing_index(): void
    {
        [$firm, $user] = $this->createFirmAndUser(['role' => 'lawyer']);

        $this->actingAsUser($user)->get('/billing')->assertForbidden();
    }

    public function test_firm_admin_can_access_billing_index(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->get('/billing')->assertOk();
    }

    public function test_solicitor_can_open_the_draft_form_but_not_the_firm_list(): void
    {
        [$firm, $user] = $this->createFirmAndUser(['role' => 'lawyer']);

        $this->actingAsUser($user)->get('/billing')->assertForbidden();
        $this->actingAsUser($user)->get('/billing/create')->assertOk();
    }

    public function test_solicitor_can_raise_a_draft_on_their_own_matter_only(): void
    {
        [$firm, $user] = $this->createFirmAndUser(['role' => 'lawyer']);
        $matter = Matter::factory()->forFirm($firm, $user)->create();
        $this->assignToMatter($user, $matter);
        $colleague = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($colleague, 'lawyer');
        $foreign = Matter::factory()->forFirm($firm, $colleague)->create();

        $payload = [
            'invoice_number' => 'INV-TEST-1',
            'due_date' => now()->addDays(30)->toDateString(),
            'line_items' => [[
                'description' => 'Legal services',
                'quantity' => 1,
                'unit_rate' => 100.00,
                'amount' => 100.00,
                'vat_amount' => 0,
            ]],
            'vat_rate' => 0,
        ];

        $this->actingAsUser($user)->post('/billing', [
            ...$payload,
            'matter_id' => $matter->id,
        ])->assertRedirect();

        $this->actingAsUser($user)->post('/billing', [
            ...$payload,
            'matter_id' => $foreign->id,
        ])->assertForbidden();
    }

    public function test_paralegal_cannot_access_billing(): void
    {
        [$firm, $user] = $this->createFirmAndUser(['role' => 'lawyer']);

        $this->actingAsUser($user)->get('/billing')->assertForbidden();
    }
}
