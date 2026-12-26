<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Document;
use App\Models\Matter;
use App\Models\User;
use App\Models\UserCloudConnection;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CloudImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_toggle_cloud_import_and_firm_admin_cannot(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->assertFalse((bool) $firm->fresh()->cloud_import_enabled);

        $this->actingAsUser($admin)
            ->put("/superadmin/firms/{$firm->id}/cloud-import", ['enabled' => true])
            ->assertForbidden();

        $super = $this->superAdmin();
        $this->actingAsUser($super)
            ->put("/superadmin/firms/{$firm->id}/cloud-import", ['enabled' => true])
            ->assertRedirect();

        $this->assertTrue((bool) $firm->fresh()->cloud_import_enabled);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'cloud_import_enabled',
            'subject_id' => $firm->id,
        ]);

        $this->actingAsUser($super)
            ->get('/superadmin/firms')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('SuperAdmin/Firms/Index')
                ->where('firms.0.cloud_import_enabled', true));

        $this->actingAsUser($super)
            ->put("/superadmin/firms/{$firm->id}/cloud-import", ['enabled' => false])
            ->assertRedirect();

        $this->assertFalse((bool) $firm->fresh()->cloud_import_enabled);
    }

    public function test_cloud_import_is_blocked_when_switched_off_or_user_is_not_admin_or_partner(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $this->actingAsUser($admin)->get('/settings/import?tab=cloud')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Import')
                ->where('cloudImport.enabled', false));

        $this->actingAsUser($admin)->get('/settings/import/cloud/browse?source=onedrive')->assertForbidden();
        $this->actingAsUser($admin)->post('/settings/import/cloud/preview', ['source' => 'onedrive'])->assertForbidden();
        $this->actingAsUser($admin)->get('/integrations/microsoft/cloud/connect')->assertForbidden();

        $firm->forceFill(['cloud_import_enabled' => true])->save();

        $this->actingAsUser($lawyer)->get('/settings/import')->assertForbidden();
        $this->actingAsUser($lawyer)->get('/settings/import/cloud/browse?source=onedrive')->assertForbidden();
        $this->actingAsUser($lawyer)->post('/settings/import/cloud/import', [
            'items' => [['id' => 'file-1', 'matter_id' => $firm->id]],
        ])->assertForbidden();
    }

    public function test_partner_can_open_cloud_import_when_the_firm_switch_is_on(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill(['cloud_import_enabled' => true])->save();
        $partner = $this->partner($firm);

        $this->actingAsUser($partner)->get('/settings/import?tab=cloud')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Import')
                ->where('cloudImport.enabled', true)
                ->where('cloudImport.can_use', true)
                ->where('canSpreadsheetImport', false));
    }

    public function test_unconfigured_server_shows_callback_and_read_only_scopes(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill(['cloud_import_enabled' => true])->save();

        config([
            'services.microsoft.client_id' => null,
            'services.microsoft.client_secret' => null,
            'services.microsoft.cloud_redirect' => 'http://localhost/integrations/microsoft/cloud/callback',
        ]);

        $this->actingAsUser($admin)->get('/settings/import?tab=cloud')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cloudImport.configured', false)
                ->where('cloudImport.callback_url', 'http://localhost/integrations/microsoft/cloud/callback')
                ->where('cloudImport.scopes', ['Files.Read', 'Sites.Read.All'])
                ->missing('cloudImport.connection.access_token'));
    }

    public function test_oauth_state_is_checked_and_tokens_stay_hidden(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill(['cloud_import_enabled' => true])->save();
        $this->configureMicrosoft();

        $this->actingAsUser($admin)
            ->withSession(['cloud_import_oauth_state' => 'expected-state'])
            ->get('/integrations/microsoft/cloud/callback?code=abc&state=wrong')
            ->assertRedirect(route('settings.import.index', ['tab' => 'cloud']))
            ->assertSessionHas('error');

        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response([
                'access_token' => 'access-secret',
                'refresh_token' => 'refresh-secret',
                'expires_in' => 3600,
                'scope' => 'Files.Read Sites.Read.All',
            ]),
            'https://graph.microsoft.com/v1.0/me' => Http::response([
                'id' => 'ms-user',
                'displayName' => 'Alex Demo',
                'mail' => 'alex@firm.test',
            ]),
        ]);

        $this->actingAsUser($admin)
            ->withSession(['cloud_import_oauth_state' => 'expected-state'])
            ->get('/integrations/microsoft/cloud/callback?code=abc&state=expected-state')
            ->assertRedirect(route('settings.import.index', ['tab' => 'cloud']));

        $this->assertDatabaseHas('user_cloud_connections', [
            'user_id' => $admin->id,
            'firm_id' => $firm->id,
            'email_address' => 'alex@firm.test',
        ]);

        $this->actingAsUser($admin)->get('/settings/import?tab=cloud')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cloudImport.connection.email_address', 'alex@firm.test')
                ->missing('cloudImport.connection.access_token')
                ->missing('cloudImport.connection.refresh_token'));

        $this->actingAsUser($admin)
            ->delete('/integrations/microsoft/cloud/disconnect')
            ->assertRedirect();

        $this->assertDatabaseMissing('user_cloud_connections', ['user_id' => $admin->id]);
    }

    public function test_browse_preview_and_import_are_firm_scoped_and_audited(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $firm->forceFill(['cloud_import_enabled' => true])->save();
        $this->configureMicrosoft();
        $this->connect($admin);

        $contact = Contact::factory()->create(['firm_id' => $firm->id, 'name' => 'John Smith']);
        $matter = Matter::factory()->create([
            'firm_id' => $firm->id,
            'name' => 'Smith v Jones — Property Dispute',
            'matter_number' => 'MAT-0001',
            'responsible_user_id' => $admin->id,
        ]);
        $matter->contacts()->attach($contact->id);

        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $otherFirm->forceFill(['cloud_import_enabled' => true])->save();
        $otherMatter = Matter::factory()->create([
            'firm_id' => $otherFirm->id,
            'name' => 'Other firm matter',
            'matter_number' => 'OTH-1',
            'responsible_user_id' => $otherAdmin->id,
        ]);

        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'Witness statement.pdf',
            'original_name' => 'Witness statement.pdf',
            's3_key' => 'documents/existing.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 12,
            'version' => 1,
        ]);

        Http::fake([
            'https://graph.microsoft.com/v1.0/me/drive/root/children*' => Http::response([
                'value' => [
                    ['id' => 'folder-1', 'name' => 'MAT-0001 Smith v Jones', 'folder' => ['childCount' => 2], 'size' => 0, 'lastModifiedDateTime' => '2026-12-20T10:00:00Z'],
                    ['id' => 'file-notes', 'name' => 'Office notes.pdf', 'file' => ['mimeType' => 'application/pdf'], 'size' => 20, 'lastModifiedDateTime' => '2026-12-12T14:22:00Z'],
                    ['id' => 'file-blocked', 'name' => 'payload.exe', 'file' => ['mimeType' => 'application/octet-stream'], 'size' => 8, 'lastModifiedDateTime' => '2026-12-11T08:00:00Z'],
                ],
            ]),
            'https://graph.microsoft.com/v1.0/me/drive/items/folder-1/children*' => Http::response([
                'value' => [
                    ['id' => 'file-witness', 'name' => 'Witness statement.pdf', 'file' => ['mimeType' => 'application/pdf'], 'size' => 12, 'lastModifiedDateTime' => '2026-12-21T11:04:00Z'],
                    ['id' => 'file-photo', 'name' => 'Boundary photo.jpg', 'file' => ['mimeType' => 'image/jpeg'], 'size' => 16, 'lastModifiedDateTime' => '2026-12-21T11:06:00Z'],
                ],
            ]),
            'https://graph.microsoft.com/v1.0/me/drive/items/folder-1*' => Http::response([
                'id' => 'folder-1', 'name' => 'MAT-0001 Smith v Jones', 'folder' => ['childCount' => 2], 'size' => 0,
            ]),
            'https://graph.microsoft.com/v1.0/me/drive/items/file-photo/content*' => Http::response('jpeg-bytes-here!', 200),
            'https://graph.microsoft.com/v1.0/me/drive/items/file-photo*' => Http::response([
                'id' => 'file-photo', 'name' => 'Boundary photo.jpg', 'file' => ['mimeType' => 'image/jpeg'], 'size' => 16,
            ]),
            'https://graph.microsoft.com/v1.0/me/drive/items/file-witness*' => Http::response([
                'id' => 'file-witness', 'name' => 'Witness statement.pdf', 'file' => ['mimeType' => 'application/pdf'], 'size' => 12,
            ]),
            'https://graph.microsoft.com/v1.0/sites/site-1/drives*' => Http::response([
                'value' => [
                    ['id' => 'drive-1', 'name' => 'Documents', 'driveType' => 'documentLibrary'],
                ],
            ]),
            'https://graph.microsoft.com/v1.0/sites*' => Http::response([
                'value' => [
                    ['id' => 'site-1', 'displayName' => 'Demo Law Firm', 'name' => 'DemoLawFirm'],
                ],
            ]),
            'https://graph.microsoft.com/v1.0/drives/drive-1/root/children*' => Http::response([
                'value' => [
                    ['id' => 'sp-file', 'name' => 'ET1 claim form.pdf', 'file' => ['mimeType' => 'application/pdf'], 'size' => 18, 'lastModifiedDateTime' => '2026-12-16T09:30:00Z'],
                ],
            ]),
        ]);

        $this->actingAsUser($admin)
            ->getJson('/settings/import/cloud/browse?source=onedrive')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'MAT-0001 Smith v Jones')
            ->assertJsonPath('items.0.kind', 'folder');

        $this->actingAsUser($admin)
            ->getJson('/settings/import/cloud/browse?source=sharepoint')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Demo Law Firm');

        $this->actingAsUser($admin)
            ->getJson('/settings/import/cloud/browse?source=sharepoint&site_id=site-1')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Documents');

        $this->actingAsUser($admin)
            ->getJson('/settings/import/cloud/browse?source=sharepoint&site_id=site-1&drive_id=drive-1')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'ET1 claim form.pdf');

        $preview = $this->actingAsUser($admin)->postJson('/settings/import/cloud/preview', [
            'source' => 'onedrive',
            'folder_id' => 'folder-1',
        ])->assertOk()->json();

        $byName = collect($preview['files'])->keyBy('name');
        $this->assertSame('duplicate', $byName['Witness statement.pdf']['status']);
        $this->assertSame($matter->id, $byName['Boundary photo.jpg']['matter_id']);
        $this->assertSame('ready', $byName['Boundary photo.jpg']['status']);

        $rootPreview = $this->actingAsUser($admin)->postJson('/settings/import/cloud/preview', [
            'source' => 'onedrive',
        ])->assertOk()->json();
        $rootByName = collect($rootPreview['files'])->keyBy('name');
        $this->assertSame('unsupported', $rootByName['payload.exe']['status']);

        $this->actingAsUser($admin)->postJson('/settings/import/cloud/import', [
            'source' => 'onedrive',
            'items' => [
                ['id' => 'file-photo', 'matter_id' => $otherMatter->id],
            ],
        ])->assertOk()->assertJsonPath('imported', 0);

        $this->assertDatabaseMissing('documents', [
            'matter_id' => $otherMatter->id,
            'original_name' => 'Boundary photo.jpg',
        ]);

        $this->actingAsUser($admin)->postJson('/settings/import/cloud/import', [
            'source' => 'onedrive',
            'items' => [
                ['id' => 'file-photo', 'matter_id' => $matter->id],
                ['id' => 'file-witness', 'matter_id' => $matter->id],
            ],
        ])->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('documents', [
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'original_name' => 'Boundary photo.jpg',
            'imported_via' => 'cloud_import',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'cloud_import',
            'causer_id' => $admin->id,
        ]);

        $this->actingAsUser($otherAdmin)
            ->getJson('/settings/import/cloud/browse?source=onedrive')
            ->assertStatus(422);

        $this->connect($otherAdmin);
        $this->actingAsUser($otherAdmin)->postJson('/settings/import/cloud/import', [
            'source' => 'onedrive',
            'items' => [
                ['id' => 'file-photo', 'matter_id' => $matter->id],
            ],
        ])->assertOk()->assertJsonPath('imported', 0);
    }

    private function configureMicrosoft(): void
    {
        config([
            'services.microsoft.client_id' => 'client-id',
            'services.microsoft.client_secret' => 'client-secret',
            'services.microsoft.tenant_id' => 'common',
            'services.microsoft.cloud_redirect' => 'http://localhost/integrations/microsoft/cloud/callback',
        ]);
    }

    private function connect(User $user): void
    {
        UserCloudConnection::create([
            'firm_id' => $user->firm_id,
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'email_address' => $user->email,
            'access_token' => 'access-secret',
            'refresh_token' => 'refresh-secret',
            'token_expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'firm_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function partner( $firm): User
    {
        $role = Role::firstOrCreate(['name' => 'partner', 'guard_name' => 'web', 'firm_id' => null]);
        $role->syncPermissions(DefaultRoles::PARTNER_PERMISSIONS);
        $user = User::factory()->forFirm($firm)->create(['role' => 'partner']);
        $this->assignFirmRole($user, 'partner');

        return $user;
    }
}
