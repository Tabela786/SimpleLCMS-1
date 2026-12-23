<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstallAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_open_the_install_guide(): void
    {
        $this->get('/install-app')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('InstallApp'));
    }

    public function test_signed_in_users_can_open_the_install_guide(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $this->actingAsUser($admin)->get('/install-app')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('InstallApp')
                ->where('auth.user.email', $admin->email));
    }

    public function test_the_manifest_and_service_worker_are_present_and_valid(): void
    {
        $manifestPath = public_path('manifest.webmanifest');
        $workerPath = public_path('sw.js');

        $this->assertFileExists($manifestPath);
        $this->assertFileExists($workerPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertSame('Simple Case Management', $manifest['name']);
        $this->assertSame('Simple Case', $manifest['short_name']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('#007A78', $manifest['theme_color']);
        $this->assertSame('#F7F5EE', $manifest['background_color']);
        $this->assertSame('/icon-192.png', $manifest['icons'][0]['src']);
        $this->assertSame('/icon-512.png', $manifest['icons'][1]['src']);

        $worker = (string) file_get_contents($workerPath);
        $this->assertStringContainsString('/manifest.webmanifest', $worker);
        $this->assertStringContainsString('/icon-192.png', $worker);
        $this->assertStringNotContainsString('/matters', $worker);
        $this->assertStringNotContainsString('localStorage', $worker);

        $htaccess = (string) file_get_contents(public_path('.htaccess'));
        $this->assertStringContainsString('application/manifest+json', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $htaccess);
    }
}
