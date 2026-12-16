<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorRequiredTest extends TestCase
{
    use RefreshDatabase;

    private function otp(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'firm_id' => null,
            'is_active' => true,
        ]);
        $user->assignRole('super_admin');

        return $user->fresh();
    }

    public function test_a_user_without_two_step_login_is_sent_to_setup_at_sign_in(): void
    {
        [$firm, $user] = $this->createFirmAndUser();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.setup'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_user_without_two_step_login_cannot_open_the_app(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $this->actingAs($user);

        foreach (['/dashboard', '/matters', '/contacts', '/settings', '/billing', '/email/verify'] as $url) {
            $this->get($url)->assertRedirect(route('two-factor.setup'));
        }
    }

    public function test_a_firm_admin_without_two_step_login_is_sent_to_setup(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.setup'));

        $this->get('/dashboard')->assertRedirect(route('two-factor.setup'));
        $this->get('/admin/users')->assertRedirect(route('two-factor.setup'));
    }

    public function test_the_super_admin_without_two_step_login_is_sent_to_setup(): void
    {
        $super = $this->superAdmin();

        $this->post('/login', [
            'email' => $super->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.setup'));

        $this->get('/superadmin/dashboard')->assertRedirect(route('two-factor.setup'));
        $this->get('/superadmin/users')->assertRedirect(route('two-factor.setup'));
    }

    public function test_after_setup_a_later_sign_in_needs_a_valid_code(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $secret = 'ABCDEFGHIJKLMNOP';
        $user->forceFill(['totp_secret' => $secret])->save();

        $this->actingAs($user)->post('/two-factor/enable', [
            'password' => 'password',
            'code' => $this->otp($secret),
        ])->assertRedirect(route('two-factor.recovery'));
        $this->assertTrue((bool) $user->fresh()->totp_enabled);

        // The code used to finish setup is single-use. Clear the stored slice
        // so the later sign-in can present the current code.
        $user->forceFill(['totp_last_timestamp' => 0])->save();

        $this->post('/logout')->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->get('/dashboard')->assertRedirect(route('two-factor.challenge'));
        $this->post('/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->get('/dashboard')->assertRedirect(route('two-factor.challenge'));

        $this->post('/two-factor', ['code' => $this->otp($secret)])
            ->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_user_cannot_switch_two_step_login_off(): void
    {
        [$firm, $user] = $this->createFirmAndUser([
            'totp_enabled' => true,
            'totp_secret' => 'ABCDEFGHIJKLMNOP',
            'password' => 'password',
        ]);
        $user->forceFill([
            'totp_recovery_codes' => [Hash::make('AAAA-BBBB-CCCC')],
        ])->save();

        $this->actingAsUser($user)->delete('/two-factor', [
            'password' => 'password',
            'code' => $this->otp('ABCDEFGHIJKLMNOP'),
        ])->assertForbidden();

        $fresh = $user->fresh();
        $this->assertTrue((bool) $fresh->totp_enabled);
        $this->assertNotNull($fresh->totp_secret);
        $this->assertNotNull($fresh->totp_recovery_codes);

        $this->assertDatabaseHas('activity_log', [
            'description' => 'totp_disable_blocked',
            'causer_id' => $user->id,
        ]);
    }

    public function test_setup_recovery_codes_and_logout_stay_reachable_during_setup(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $this->actingAs($user);

        $this->get('/two-factor/setup')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/TwoFactorSetup')
                ->where('required', true)
                ->has('secret')
            );

        // The enable form on the setup page must accept a submission.
        $this->post('/two-factor/enable', [])->assertSessionHasErrors(['password', 'code']);

        $this->withSession(['recovery_codes' => ['AAAA-BBBB-CCCC']])
            ->get('/two-factor/recovery-codes')
            ->assertOk();

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_recovery_code_still_signs_in_when_the_phone_is_lost(): void
    {
        [$firm, $user] = $this->createFirmAndUser();
        $user->forceFill([
            'totp_enabled' => true,
            'totp_secret' => 'ABCDEFGHIJKLMNOP',
            'totp_recovery_codes' => [Hash::make('AAAA-BBBB-CCCC')],
        ])->save();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->get('/matters')->assertRedirect(route('two-factor.challenge'));

        $this->post('/two-factor', ['code' => 'AAAA-BBBB-CCCC'])
            ->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk();
        $this->assertSame(0, count($user->fresh()->totp_recovery_codes ?? []));

        $this->post('/logout');
        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $this->post('/two-factor', ['code' => 'AAAA-BBBB-CCCC'])
            ->assertSessionHasErrors('code');
        $this->get('/dashboard')->assertRedirect(route('two-factor.challenge'));
    }

    public function test_firm_admin_reset_of_own_staff_is_logged_and_cannot_reach_another_firm(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        [$same, $staff] = $this->createFirmAndUser();
        $staff->forceFill(['firm_id' => $firm->id])->save();
        $this->assignFirmRole($staff->fresh(), 'lawyer');
        $staff = $staff->fresh();
        $staff->forceFill([
            'totp_enabled' => true,
            'totp_secret' => 'ABCDEFGHIJKLMNOP',
            'totp_recovery_codes' => [Hash::make('AAAA-BBBB-CCCC')],
        ])->save();

        $this->actingAsUser($admin)
            ->post("/admin/users/{$staff->id}/reset-two-factor")
            ->assertRedirect();

        $this->assertFalse((bool) $staff->fresh()->totp_enabled);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'totp_reset_by_admin',
            'subject_id' => $staff->id,
            'causer_id' => $admin->id,
        ]);

        [$otherFirm, $otherStaff] = $this->createFirmAndUser();
        $otherStaff->forceFill([
            'totp_enabled' => true,
            'totp_secret' => 'ABCDEFGHIJKLMNOP',
        ])->save();

        $this->actingAsUser($admin)
            ->post("/admin/users/{$otherStaff->id}/reset-two-factor")
            ->assertForbidden();

        $this->assertTrue((bool) $otherStaff->fresh()->totp_enabled);
        $this->assertDatabaseMissing('activity_log', [
            'description' => 'totp_reset_by_admin',
            'subject_id' => $otherStaff->id,
        ]);
    }

    public function test_super_admin_can_reset_a_firm_admins_two_step_login_and_it_is_logged(): void
    {
        $super = $this->superAdmin();
        [$firm, $admin] = $this->createFirmAndAdmin();
        $admin->forceFill([
            'totp_enabled' => true,
            'totp_secret' => 'ABCDEFGHIJKLMNOP',
            'totp_recovery_codes' => [Hash::make('AAAA-BBBB-CCCC')],
            'locked_until' => now()->addMinutes(15),
        ])->save();

        $this->actingAsUser($super)
            ->post("/superadmin/users/{$admin->id}/reset-two-factor")
            ->assertRedirect();

        $fresh = $admin->fresh();
        $this->assertFalse((bool) $fresh->totp_enabled);
        $this->assertNull($fresh->totp_secret);
        $this->assertNull($fresh->totp_recovery_codes);
        $this->assertNull($fresh->locked_until);

        $this->assertDatabaseHas('activity_log', [
            'description' => 'totp_reset_by_superadmin',
            'subject_id' => $admin->id,
            'causer_id' => $super->id,
        ]);

        // Next sign-in stops at setup until they turn it on again.
        $this->post('/logout');
        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.setup'));

        // A firm admin cannot use the platform reset.
        $this->actingAsUser($admin->fresh())
            ->post("/superadmin/users/{$admin->id}/reset-two-factor")
            ->assertForbidden();

        // The platform screen is the one that resets a firm admin. The firm
        // screen sends the super admin away, and the other firm's login stays on.
        [$firmB, $adminB] = $this->createFirmAndAdmin();
        $adminB->forceFill(['totp_enabled' => true, 'totp_secret' => 'ABCDEFGHIJKLMNOP'])->save();
        $this->actingAsUser($super)
            ->post("/admin/users/{$adminB->id}/reset-two-factor")
            ->assertRedirect(route('superadmin.dashboard'));
        $this->assertTrue((bool) $adminB->fresh()->totp_enabled);
    }

    public function test_super_admin_cannot_reset_their_own_or_a_staff_members_two_step_login(): void
    {
        $super = $this->superAdmin();
        $super->forceFill(['totp_enabled' => true, 'totp_secret' => 'ABCDEFGHIJKLMNOP'])->save();

        $this->actingAsUser($super)
            ->post("/superadmin/users/{$super->id}/reset-two-factor")
            ->assertForbidden();
        $this->assertTrue((bool) $super->fresh()->totp_enabled);

        [$firm, $staff] = $this->createFirmAndUser();
        $staff->forceFill(['totp_enabled' => true, 'totp_secret' => 'ABCDEFGHIJKLMNOP'])->save();

        $this->actingAsUser($super)
            ->post("/superadmin/users/{$staff->id}/reset-two-factor")
            ->assertNotFound();
        $this->assertTrue((bool) $staff->fresh()->totp_enabled);
    }

    public function test_enforcement_setting_can_delay_the_requirement_without_a_code_change(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        config(['two_factor.enforcement' => 'optional']);
        $this->actingAs($admin)->get('/dashboard')->assertOk();

        config(['two_factor.enforcement' => now()->addMonth()->toDateString()]);
        $this->actingAs($admin)->get('/dashboard')->assertOk();

        config(['two_factor.enforcement' => now()->subDay()->toDateString()]);
        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('two-factor.setup'));

        config(['two_factor.enforcement' => 'not-a-real-mode']);
        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('two-factor.setup'));
    }
}
