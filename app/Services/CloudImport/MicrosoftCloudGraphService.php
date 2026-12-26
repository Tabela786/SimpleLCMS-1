<?php

namespace App\Services\CloudImport;

use App\Exceptions\MicrosoftGraphException;
use App\Models\User;
use App\Models\UserCloudConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Read-only Microsoft Graph client for OneDrive and SharePoint.
 * Tokens never grant write, rename, or delete access.
 */
class MicrosoftCloudGraphService
{
    public const SCOPES = 'openid profile email offline_access User.Read Files.Read Sites.Read.All';

    public const MAX_BYTES = 102400 * 1024;

    public function configured(): bool
    {
        return filled(config('services.microsoft.client_id'))
            && filled(config('services.microsoft.client_secret'));
    }

    public function demoEnabled(): bool
    {
        return app()->environment('local') && (bool) config('services.microsoft.cloud_import_demo');
    }

    public function callbackUrl(): string
    {
        return (string) config('services.microsoft.cloud_redirect');
    }

    public function authorizationUrl(string $state): string
    {
        $tenant = config('services.microsoft.tenant_id') ?: 'common';

        return 'https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => config('services.microsoft.client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->callbackUrl(),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    public function connect(User $user, string $code): UserCloudConnection
    {
        $token = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->callbackUrl(),
        ]);

        $profile = $this->graphGet($token['access_token'], '/me');
        $email = $profile['mail'] ?? $profile['userPrincipalName'] ?? null;

        return UserCloudConnection::query()->updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'microsoft'],
            [
                'firm_id' => $user->firm_id,
                'email_address' => is_string($email) ? $email : null,
                'display_name' => $profile['displayName'] ?? null,
                'microsoft_user_id' => $profile['id'] ?? null,
                'tenant_id' => $token['tenant_id'] ?? null,
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'] ?? null,
                'token_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
                'scopes' => $token['scope'] ?? self::SCOPES,
                'connected_at' => now(),
                'last_error' => null,
            ],
        );
    }

    public function connectDemo(User $user): UserCloudConnection
    {
        return UserCloudConnection::query()->updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'microsoft'],
            [
                'firm_id' => $user->firm_id,
                'email_address' => 'alex.demo@demolawfirm.co.uk',
                'display_name' => 'Alex Demo',
                'microsoft_user_id' => 'demo-user',
                'tenant_id' => 'demo-tenant',
                'access_token' => 'demo-access-token',
                'refresh_token' => 'demo-refresh-token',
                'token_expires_at' => now()->addDay(),
                'scopes' => self::SCOPES,
                'connected_at' => now(),
                'last_error' => null,
            ],
        );
    }

    public function accessToken(UserCloudConnection $connection): string
    {
        if ($this->demoEnabled() && $connection->access_token === 'demo-access-token') {
            return $connection->access_token;
        }

        if ($connection->token_expires_at && $connection->token_expires_at->gt(now()->addMinutes(5))) {
            return $connection->access_token;
        }

        if (! filled($connection->refresh_token)) {
            $this->markBroken($connection, 'The Microsoft connection has expired. Connect Microsoft 365 again.');
            throw new MicrosoftGraphException('The Microsoft connection has expired. Connect Microsoft 365 again.');
        }

        try {
            $token = $this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection->refresh_token,
            ]);
        } catch (MicrosoftGraphException $e) {
            $this->markBroken($connection, 'Microsoft needs you to connect again.');
            throw $e;
        }

        $connection->forceFill([
            'access_token' => $token['access_token'],
            'refresh_token' => $token['refresh_token'] ?? $connection->refresh_token,
            'token_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
            'last_error' => null,
        ])->save();

        return $connection->access_token;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDriveChildren(UserCloudConnection $connection, ?string $itemId = null, ?string $driveId = null): array
    {
        if ($this->demoEnabled()) {
            return CloudImportDemoCatalog::children($driveId, $itemId);
        }

        $path = $driveId
            ? '/drives/'.$this->safeId($driveId).($itemId ? '/items/'.$this->safeId($itemId).'/children' : '/root/children')
            : ($itemId ? '/me/drive/items/'.$this->safeId($itemId).'/children' : '/me/drive/root/children');

        return $this->graphCollection($this->accessToken($connection), $path, [
            '$select' => 'id,name,size,folder,file,lastModifiedDateTime,parentReference',
            '$top' => 200,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSites(UserCloudConnection $connection): array
    {
        if ($this->demoEnabled()) {
            return CloudImportDemoCatalog::sites();
        }

        return $this->graphCollection($this->accessToken($connection), '/sites', [
            'search' => '*',
            '$select' => 'id,name,displayName,webUrl',
            '$top' => 50,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSiteDrives(UserCloudConnection $connection, string $siteId): array
    {
        if ($this->demoEnabled()) {
            return CloudImportDemoCatalog::drives($siteId);
        }

        return $this->graphCollection($this->accessToken($connection), '/sites/'.$this->safeId($siteId).'/drives', [
            '$select' => 'id,name,driveType,webUrl',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getItem(UserCloudConnection $connection, string $itemId, ?string $driveId = null): array
    {
        if ($this->demoEnabled()) {
            return CloudImportDemoCatalog::item($driveId, $itemId);
        }

        $path = $driveId
            ? '/drives/'.$this->safeId($driveId).'/items/'.$this->safeId($itemId)
            : '/me/drive/items/'.$this->safeId($itemId);

        return $this->graphGet($this->accessToken($connection), $path, [
            '$select' => 'id,name,size,folder,file,lastModifiedDateTime,parentReference',
        ]);
    }

    public function download(UserCloudConnection $connection, string $itemId, ?string $driveId = null): string
    {
        if ($this->demoEnabled()) {
            return CloudImportDemoCatalog::contents($driveId, $itemId);
        }

        $path = $driveId
            ? '/drives/'.$this->safeId($driveId).'/items/'.$this->safeId($itemId).'/content'
            : '/me/drive/items/'.$this->safeId($itemId).'/content';

        $response = Http::withToken($this->accessToken($connection))
            ->withOptions(['allow_redirects' => true])
            ->get('https://graph.microsoft.com/v1.0'.$path);

        if (! $response->successful()) {
            throw new MicrosoftGraphException('Microsoft could not download that file. Try again, or connect Microsoft 365 again.');
        }

        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) {
            throw new MicrosoftGraphException('That file is larger than the 100 MB document limit.');
        }

        return $body;
    }

    public function newState(): string
    {
        return Str::random(40);
    }

    public function safeId(string $id): string
    {
        if ($id === '' || strlen($id) > 512 || preg_match('/[\/\\\\?#\s]/', $id)) {
            throw new MicrosoftGraphException('That Microsoft item could not be opened.');
        }

        return rawurlencode($id);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    private function tokenRequest(array $fields): array
    {
        $tenant = config('services.microsoft.tenant_id') ?: 'common';
        $response = Http::asForm()->post('https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/token', [
            'client_id' => config('services.microsoft.client_id'),
            'client_secret' => config('services.microsoft.client_secret'),
            'scope' => self::SCOPES,
            ...$fields,
        ]);

        if (! $response->successful() || ! filled($response->json('access_token'))) {
            throw new MicrosoftGraphException('Microsoft could not complete the sign-in. Connect Microsoft 365 again.');
        }

        return $response->json();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function graphCollection(string $token, string $path, array $query = []): array
    {
        $items = [];
        $url = 'https://graph.microsoft.com/v1.0'.$path;
        $first = true;

        while ($url !== null && count($items) < 400) {
            $payload = $first
                ? $this->graphGet($token, $url, $query)
                : $this->graphGet($token, $url);
            $first = false;
            foreach ($payload['value'] ?? [] as $row) {
                if (is_array($row)) {
                    $items[] = $row;
                }
            }
            $next = $payload['@odata.nextLink'] ?? null;
            $url = is_string($next) && $this->isGraphUrl($next) ? $next : null;
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graphGet(string $token, string $path, array $query = []): array
    {
        $url = str_starts_with($path, 'http') ? $path : 'https://graph.microsoft.com/v1.0'.$path;
        if (! $this->isGraphUrl($url) && ! str_starts_with($url, 'https://graph.microsoft.com/')) {
            throw new MicrosoftGraphException('Microsoft could not be reached. Try again, or connect Microsoft 365 again.');
        }

        $response = $query === []
            ? Http::withToken($token)->acceptJson()->get($url)
            : Http::withToken($token)->acceptJson()->get($url, $query);

        if (! $response->successful()) {
            throw new MicrosoftGraphException('Microsoft could not be reached. Try again, or connect Microsoft 365 again.');
        }

        return $response->json() ?? [];
    }

    private function isGraphUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strtolower($host) === 'graph.microsoft.com' && str_starts_with($url, 'https://');
    }

    private function markBroken(UserCloudConnection $connection, string $message): void
    {
        $connection->forceFill(['last_error' => $message])->save();
    }
}
