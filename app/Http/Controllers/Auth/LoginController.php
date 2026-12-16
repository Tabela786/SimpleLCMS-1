<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Support\TwoFactorEnforcement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => true,
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        /** @var User $user */
        $user = Auth::user();

        if ($user->isLocked()) {
            Auth::logout();

            return back()->withErrors(['email' => 'Account is locked. Contact your firm administrator to unlock it.']);
        }

        if (! $user->is_active) {
            Auth::logout();

            return back()->withErrors(['email' => 'Your account has been deactivated. Contact your firm administrator.']);
        }

        $request->session()->regenerate();

        $user->update([
            'last_login_at' => now(),
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);

        activity()
            ->causedBy($user)
            ->withProperties(['ip' => $request->ip(), 'user_agent' => $request->userAgent()])
            ->log('login');

        if ($user->totp_enabled) {
            return redirect()->route('two-factor.challenge');
        }

        if (TwoFactorEnforcement::enrollmentRequired()) {
            return redirect()->route('two-factor.setup');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        activity()
            ->causedBy($user)
            ->log('logout');

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
