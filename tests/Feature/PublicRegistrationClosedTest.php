<?php

namespace Tests\Feature;

use App\Mail\FirmSetupInviteMail;
use App\Models\Firm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Public registration is closed. Firms are created only by the platform
 * super admin, from Super Admin > Firms.
 */
class PublicRegistrationClosedTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_register_redirects_to_login_and_shows_no_form(): void
    {
        $this->get('/register')->assertRedirect(route('login'));

        $this->followingRedirects()
            ->get('/register')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login'));
    }

    public function test_post_register_creates_no_firm_or_user(): void
    {
        $firmsBefore = Firm::count();
        $usersBefore = User::count();

        $this->post('/register', [
            'firm_name' => 'Anyone LLP',
            'full_name' => 'Pat Smith',
            'email' => 'pat@anyone.example',
            'password' => 'A-long-password-123',
            'password_confirmation' => 'A-long-password-123',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame($firmsBefore, Firm::count());
        $this->assertSame($usersBefore, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'pat@anyone.example']);
        $this->assertDatabaseMissing('firms', ['name' => 'Anyone LLP']);
    }

    public function test_login_page_and_welcome_page_have_no_register_link(): void
    {
        $login = file_get_contents(resource_path('js/Pages/Auth/Login.tsx'));
        $this->assertIsString($login);
        $this->assertStringNotContainsString('/register', $login);
        $this->assertStringNotContainsString('Create a firm account', $login);

        $welcome = file_get_contents(base_path('resources/views/welcome.blade.php'));
        $this->assertIsString($welcome);
        $this->assertStringNotContainsString("route('register')", $welcome);
        $this->assertStringNotContainsString('>Register<', $welcome);
        $this->assertStringContainsString('Log in', $welcome);

        $names = collect(app('router')->getRoutes())->map->getName()->filter()->all();
        $this->assertNotContains('register', $names);
        $this->assertNotContains('register.store', $names);

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login'));
    }

    public function test_super_admin_can_still_create_a_firm_and_the_setup_email_is_sent(): void
    {
        Mail::fake();

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $superAdmin->assignRole('super_admin');

        $this->actingAsUser($superAdmin)
            ->post('/superadmin/firms', [
                'name' => 'Harbour & Co Solicitors',
                'slug' => 'harbour-co',
                'plan' => 'professional',
                'subscription_status' => 'trial',
                'admin_name' => 'Ada Lovelace',
                'admin_email' => 'ada@harbour.example',
            ])
            ->assertRedirect(route('superadmin.firms.index'));

        $firm = Firm::where('slug', 'harbour-co')->first();
        $this->assertNotNull($firm);
        $this->assertSame('Harbour & Co Solicitors', $firm->name);
        $this->assertNotNull($firm->setup_token);
        $this->assertTrue($firm->setup_token_expires_at->greaterThan(now()->addHours(71)));

        $this->assertDatabaseHas('users', [
            'email' => 'ada@harbour.example',
            'firm_id' => $firm->id,
            'role' => 'firm_admin',
        ]);

        Mail::assertSent(FirmSetupInviteMail::class, function (FirmSetupInviteMail $mail) {
            return $mail->hasTo('ada@harbour.example')
                && str_contains($mail->setupUrl, '/firm/setup/');
        });
    }

    public function test_firm_admin_cannot_create_a_firm(): void
    {
        Mail::fake();

        [$firm, $admin] = $this->createFirmAndAdmin();
        $before = Firm::count();

        $this->actingAsUser($admin)
            ->post('/superadmin/firms', [
                'name' => 'Should Not Exist LLP',
                'slug' => 'should-not-exist',
                'plan' => 'starter',
                'subscription_status' => 'trial',
                'admin_name' => 'Not Allowed',
                'admin_email' => 'notallowed@example.com',
            ])
            ->assertForbidden();

        $this->assertSame($before, Firm::count());
        $this->assertDatabaseMissing('firms', ['slug' => 'should-not-exist']);
        $this->assertDatabaseHas('firms', ['id' => $firm->id]);
        Mail::assertNothingSent();
    }

    public function test_existing_user_can_still_log_in(): void
    {
        [$firm, $user] = $this->createFirmAndUser([
            'email' => 'existing.solicitor@firm.example',
        ]);
        $this->assertNotNull($firm);

        $this->post('/login', [
            'email' => 'existing.solicitor@firm.example',
            'password' => 'password',
        ])->assertRedirect(route('two-factor.setup'));

        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertRedirect(route('two-factor.setup'));
    }
}
