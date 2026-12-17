<?php

namespace App\Http\Middleware;

use App\Support\TwoFactorEnforcement;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequiresTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // Already set up: this session still has to present a code before
        // anything else. Only the challenge and logout are open. Exempting
        // every two-factor route would leave disable (and setup changes)
        // open to a password-only attacker who never finished the challenge.
        if ($user->totp_enabled && ! $request->session()->get('totp_verified')) {
            if (! $request->routeIs('two-factor.challenge', 'two-factor.verify', 'logout')) {
                return redirect()->route('two-factor.challenge');
            }

            return $next($request);
        }

        // Not set up, and two-step login is compulsory: the setup page, the
        // one-time recovery codes page, the enable form on that setup page,
        // and logout. Everything else goes to setup.
        if (! $user->totp_enabled && TwoFactorEnforcement::enrollmentRequired()) {
            if (! $request->routeIs(
                'two-factor.setup',
                'two-factor.enable',
                'two-factor.recovery',
                'logout',
            )) {
                return redirect()->route('two-factor.setup');
            }
        }

        return $next($request);
    }
}
