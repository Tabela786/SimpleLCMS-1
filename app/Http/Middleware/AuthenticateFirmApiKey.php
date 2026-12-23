<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\FirmApiKeyService;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk upload accepts a firm API key, or an existing import token.
 * Either way the request is confined to that key's firm.
 */
class AuthenticateFirmApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken() ?? '';

        $firmKey = app(FirmApiKeyService::class)->findActive($plain);
        if ($firmKey) {
            $user = User::query()->whereKey($firmKey->created_by_id)->first();
            if (! $user || ! $user->is_active || $user->firm_id !== $firmKey->firm_id) {
                abort(401, 'Unauthenticated.');
            }
            if (! $user->canManageFirmApiKeys() && ! $user->canImportData()) {
                abort(403);
            }

            $firmKey->forceFill(['last_used_at' => now()])->save();
            auth()->setUser($user);
            $request->setUserResolver(fn () => $user);
            app(TenantContext::class)->set($firmKey->firm_id);
            $request->attributes->set('firm_api_key_id', $firmKey->id);
            $request->attributes->set('firm_api_firm_id', $firmKey->firm_id);

            return $next($request);
        }

        $user = auth('sanctum')->user();
        $accessToken = $user?->currentAccessToken();
        if (! $user || ! $accessToken || $accessToken instanceof TransientToken || ! $user->tokenCan('import')) {
            abort(401, 'Unauthenticated.');
        }
        abort_unless($user->canImportData() || $user->canManageFirmApiKeys(), 403);

        app(TenantContext::class)->set($user->firm_id);
        $request->attributes->set('firm_api_firm_id', $user->firm_id);

        return $next($request);
    }
}
