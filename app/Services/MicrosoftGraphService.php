<?php

namespace App\Services;

use App\Exceptions\MicrosoftGraphException;
use App\Models\User;
use App\Models\UserEmailConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MicrosoftGraphService
{
    public const SCOPES = 'openid profile email offline_access User.Read Mail.Read Mail.Send';

    public function configured(): bool
    {
        return filled(config('services.microsoft.client_id'))
            && filled(config('services.microsoft.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        $tenant = config('services.microsoft.tenant_id') ?: 'common';

        return 'https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => config('services.microsoft.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('services.microsoft.redirect'),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    public function connect(User $user, string $code): UserEmailConnection
    {
        $token = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.microsoft.redirect'),
        ]);

        $profile = $this->graphGet($token['access_token'], '/me');
        $email = $profile['mail'] ?? $profile['userPrincipalName'] ?? null;
        if (! is_string($email) || $email === '') {
            throw new MicrosoftGraphException('Microsoft did not return an email address for this account.');
        }

        $connection = UserEmailConnection::query()->updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'microsoft'],
            [
                'firm_id' => $user->firm_id,
                'email_address' => $email,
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

        return $connection;
    }

    public function accessToken(UserEmailConnection $connection): string
    {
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
     * @param  array{to: list<string>, cc?: list<string>, subject: string, body: string, attachments?: list<array{name: string, content: string, content_type?: string}>}  $payload
     */
    public function sendMail(UserEmailConnection $connection, array $payload): void
    {
        $message = [
            'subject' => $payload['subject'],
            'body' => [
                'contentType' => 'HTML',
                'content' => $payload['body'],
            ],
            'toRecipients' => $this->recipients($payload['to']),
            'ccRecipients' => $this->recipients($payload['cc'] ?? []),
        ];

        if (! empty($payload['attachments'])) {
            $message['attachments'] = array_map(fn (array $file) => [
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => $file['name'],
                'contentType' => $file['content_type'] ?? 'application/octet-stream',
                'contentBytes' => base64_encode($file['content']),
            ], $payload['attachments']);
        }

        $this->graphPost($connection, '/me/sendMail', [
            'message' => $message,
            'saveToSentItems' => true,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchMessages(UserEmailConnection $connection, ?string $query, int $top = 20): array
    {
        $params = [
            '$top' => max(1, min($top, 25)),
            '$select' => 'id,conversationId,subject,bodyPreview,from,toRecipients,ccRecipients,receivedDateTime,sentDateTime,hasAttachments',
            '$orderby' => 'receivedDateTime desc',
        ];
        if (filled($query)) {
            $params['$search'] = '"'.str_replace('"', '', $query).'"';
            unset($params['$orderby']);
        }

        $response = $this->graphGet($this->accessToken($connection), '/me/messages', $params, filled($query));

        return $response['value'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getMessageWithAttachments(UserEmailConnection $connection, string $messageId): array
    {
        $id = rawurlencode($messageId);

        return $this->graphGet(
            $this->accessToken($connection),
            '/me/messages/'.$id.'?$expand=attachments',
        );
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
     * @return array<string, mixed>
     */
    private function graphGet(string $token, string $path, array $query = [], bool $search = false): array
    {
        $request = Http::withToken($token)->acceptJson();
        if ($search) {
            $request = $request->withHeaders(['ConsistencyLevel' => 'eventual']);
        }
        $url = str_starts_with($path, 'http') ? $path : 'https://graph.microsoft.com/v1.0'.$path;
        $response = $query === [] ? $request->get($url) : $request->get($url, $query);

        if (! $response->successful()) {
            throw new MicrosoftGraphException('Microsoft could not be reached. Try again, or connect Microsoft 365 again.');
        }

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function graphPost(UserEmailConnection $connection, string $path, array $payload): void
    {
        $response = Http::withToken($this->accessToken($connection))
            ->acceptJson()
            ->post('https://graph.microsoft.com/v1.0'.$path, $payload);

        if (! $response->successful()) {
            $connection->forceFill(['last_error' => 'The email could not be sent through Microsoft 365.'])->save();
            throw new MicrosoftGraphException('The email could not be sent through Microsoft 365.');
        }
    }

    /**
     * @param  list<string>  $emails
     * @return list<array{emailAddress: array{address: string}}>
     */
    private function recipients(array $emails): array
    {
        return array_values(array_map(
            fn (string $email) => ['emailAddress' => ['address' => $email]],
            array_filter($emails, fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)),
        ));
    }

    private function markBroken(UserEmailConnection $connection, string $message): void
    {
        $connection->forceFill(['last_error' => $message])->save();
    }

    public function newState(): string
    {
        return Str::random(40);
    }
}
