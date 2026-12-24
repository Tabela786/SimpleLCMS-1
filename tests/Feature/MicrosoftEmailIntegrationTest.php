<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Matter;
use App\Models\MatterEmail;
use App\Models\UserEmailConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MicrosoftEmailIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_connect_redirects_and_unconfigured_server_stays_friendly(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        config([
            'services.microsoft.client_id' => null,
            'services.microsoft.client_secret' => null,
        ]);

        $this->actingAsUser($admin)->get('/integrations/microsoft/connect')
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('error');

        $this->actingAsUser($admin)->get('/profile')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Profile/Show')
                ->where('microsoftConfigured', false)
                ->missing('microsoftConnection.access_token'));

        config([
            'services.microsoft.client_id' => 'client-id',
            'services.microsoft.client_secret' => 'client-secret',
            'services.microsoft.tenant_id' => 'common',
            'services.microsoft.redirect' => 'http://localhost/integrations/microsoft/callback',
        ]);

        $response = $this->actingAsUser($admin)->get('/integrations/microsoft/connect?return=/profile');
        $response->assertRedirect();
        $this->assertStringContainsString('login.microsoftonline.com', $response->headers->get('Location'));
        $this->assertNotEmpty(session('microsoft_oauth_state'));
    }

    public function test_callback_checks_state_and_stores_encrypted_tokens(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->configureMicrosoft();

        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response([
                'access_token' => 'access-token-value',
                'refresh_token' => 'refresh-token-value',
                'expires_in' => 3600,
                'scope' => 'Mail.Send',
            ]),
            'https://graph.microsoft.com/v1.0/me' => Http::response([
                'id' => 'ms-user',
                'displayName' => 'Alex Admin',
                'mail' => 'alex@firm.test',
            ]),
        ]);

        $this->actingAsUser($admin)
            ->withSession(['microsoft_oauth_state' => 'expected-state', 'microsoft_oauth_return' => '/profile'])
            ->get('/integrations/microsoft/callback?code=abc&state=wrong')
            ->assertRedirect('/profile')
            ->assertSessionHas('error');

        $this->assertDatabaseCount('user_email_connections', 0);

        $this->actingAsUser($admin)
            ->withSession(['microsoft_oauth_state' => 'expected-state', 'microsoft_oauth_return' => '/profile'])
            ->get('/integrations/microsoft/callback?code=abc&state=expected-state')
            ->assertRedirect('/profile')
            ->assertSessionHas('success');

        $connection = UserEmailConnection::where('user_id', $admin->id)->firstOrFail();
        $this->assertSame('alex@firm.test', $connection->email_address);
        $this->assertSame('access-token-value', $connection->access_token);
        $this->assertNotSame('access-token-value', $connection->getRawOriginal('access_token'));

        $this->actingAsUser($admin)->get('/profile')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('microsoftConnection.email_address', 'alex@firm.test')
                ->missing('microsoftConnection.access_token')
                ->missing('microsoftConnection.refresh_token'));
    }

    public function test_disconnect_removes_the_connection(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $this->connection($admin, $firm->id);

        $this->actingAsUser($admin)->delete('/integrations/microsoft/disconnect')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('user_email_connections', 0);
    }

    public function test_expired_token_is_refreshed_before_search(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $connection = $this->connection($admin, $firm->id);
        $connection->forceFill(['token_expires_at' => now()->addMinute()])->save();

        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response([
                'access_token' => 'fresh-access',
                'refresh_token' => 'fresh-refresh',
                'expires_in' => 3600,
            ]),
            'https://graph.microsoft.com/v1.0/me/messages*' => Http::response(['value' => []]),
        ]);

        $this->actingAsUser($admin)->getJson('/matters/'.$matter->id.'/emails/search?q=client')
            ->assertOk();

        $this->assertSame('fresh-access', $connection->fresh()->access_token);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth2/v2.0/token'));
    }

    public function test_matter_email_can_be_sent_with_a_document_and_filed_once(): void
    {
        Storage::fake('local');
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['matter_number' => 'MAT-0042', 'name' => 'Dummy email file']);
        $this->connection($admin, $firm->id);

        $path = 'documents/'.$firm->id.'/'.$matter->id.'/note.txt';
        Storage::disk('local')->put($path, 'Dummy note');
        $document = Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'note.txt',
            'original_name' => 'note.txt',
            's3_key' => $path,
            'folder' => 'Dummy email file',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);

        Http::fake([
            'https://graph.microsoft.com/v1.0/me/sendMail' => Http::response(null, 202),
            'https://graph.microsoft.com/v1.0/me/messages/*' => Http::response([
                'id' => 'outlook-1',
                'conversationId' => 'conv-1',
                'subject' => 'Incoming dummy',
                'bodyPreview' => 'Please see attached',
                'body' => ['contentType' => 'html', 'content' => '<p>Hello</p><script>alert(1)</script>'],
                'from' => ['emailAddress' => ['name' => 'Client', 'address' => 'client@example.com']],
                'toRecipients' => [['emailAddress' => ['address' => 'alex@firm.test']]],
                'receivedDateTime' => '2026-12-24T10:15:00Z',
                'attachments' => [[
                    '@odata.type' => '#microsoft.graph.fileAttachment',
                    'name' => 'filed-note.txt',
                    'size' => 10,
                    'contentBytes' => base64_encode('filed note'),
                ]],
            ]),
        ]);

        $this->actingAsUser($admin)->post('/matters/'.$matter->id.'/emails/send', [
            'to' => 'client@example.com',
            'subject' => 'Update',
            'body' => 'Please see the note.',
        ])->assertRedirect()->assertSessionHas('success');

        $this->actingAsUser($admin)->post('/matters/'.$matter->id.'/emails/send', [
            'to' => 'client@example.com',
            'subject' => 'Update with file',
            'body' => 'Attached.',
            'document_ids' => [$document->id],
        ])->assertRedirect()->assertSessionHas('success');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/me/sendMail')
                && ($request['saveToSentItems'] ?? false) === true
                && str_contains((string) ($request['message']['subject'] ?? ''), '[Ref: MAT-0042]');
        });

        $this->assertSame(2, MatterEmail::where('matter_id', $matter->id)->where('direction', 'outbound')->count());

        $this->actingAsUser($admin)->post('/matters/'.$matter->id.'/emails/file', [
            'message_id' => 'outlook-1',
            'save_attachments' => true,
        ])->assertRedirect()->assertSessionHas('success');

        $filed = MatterEmail::where('external_message_id', 'outlook-1')->firstOrFail();
        $this->assertSame('inbound', $filed->direction);
        $this->assertStringNotContainsString('<script>', (string) $filed->body_html);
        $this->assertTrue(Document::where('matter_id', $matter->id)->where('original_name', 'filed-note.txt')->exists());

        $this->actingAsUser($admin)->post('/matters/'.$matter->id.'/emails/file', [
            'message_id' => 'outlook-1',
            'save_attachments' => false,
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(1, MatterEmail::where('external_message_id', 'outlook-1')->count());

        [, $otherAdmin] = $this->createFirmAndAdmin();
        $this->actingAsUser($otherAdmin)->getJson('/matters/'.$matter->id.'/emails/'.$filed->id)->assertNotFound();
        $this->actingAsUser($otherAdmin)->post('/matters/'.$matter->id.'/emails/send', [
            'to' => 'client@example.com',
            'subject' => 'No',
            'body' => 'No',
        ])->assertNotFound();
    }

    private function configureMicrosoft(): void
    {
        config([
            'services.microsoft.client_id' => 'client-id',
            'services.microsoft.client_secret' => 'client-secret',
            'services.microsoft.tenant_id' => 'common',
            'services.microsoft.redirect' => 'http://localhost/integrations/microsoft/callback',
        ]);
    }

    private function connection($user, string $firmId): UserEmailConnection
    {
        return UserEmailConnection::create([
            'firm_id' => $firmId,
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'email_address' => 'alex@firm.test',
            'display_name' => 'Alex Admin',
            'access_token' => 'access-token-value',
            'refresh_token' => 'refresh-token-value',
            'token_expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
    }
}
