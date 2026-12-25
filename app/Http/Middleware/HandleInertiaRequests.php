<?php

namespace App\Http\Middleware;

use App\Models\TimeSession;
use App\Services\Compliance\HealthCheckSettings;
use App\Services\SraAuditReady\SraAuditReadyAccess;
use App\Services\SraAuditReady\SraAuditReadyDashboard;
use App\Support\TwoFactorEnforcement;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'roles' => $user->getRoleNames(),
                    'permissions' => $user->getAllPermissions()->pluck('name'),
                    'avatar_url' => $user->avatar_url,
                    'totp_enabled' => $user->totp_enabled,
                    'can_view_health_report' => $user->firm
                        ? app(HealthCheckSettings::class)->canViewReport($user)
                        : false,
                    'can_view_sra_audit_ready' => app(SraAuditReadyAccess::class)->canOversee($user),
                    'sra_audit_ready_enabled' => (bool) $user->firm?->sra_audit_ready_enabled,
                    'firm' => $user->firm ? [
                        'id' => $user->firm->id,
                        'name' => $user->firm->name,
                        'logo_path' => $user->firm->logo_path,
                        'logo_url' => filled($user->firm->logo_path) ? route('firm.logo') : null,
                        'plan' => $user->firm->plan,
                        'vat_rate' => $user->firm->vat_rate,
                        'invoice_prefix' => $user->firm->invoice_prefix,
                    ] : null,
                ] : null,
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
                'warning' => session('warning'),
                'conflict_check' => session('conflict_check'),
            ],
            // A cheap single COUNT so the bell's badge is correct on every
            // page load without an extra request. The bell itself still
            // polls the /notifications/recent endpoint separately to catch
            // anything that arrives while a page is sitting open.
            'unreadNotificationsCount' => $user ? $user->unreadNotifications()->count() : 0,
            'sraAuditReadyAlert' => $user ? app(SraAuditReadyDashboard::class)->alertFor($user) : null,
            // Active theme for the app shell (light/dark/system). The client
            // applies it to <html> on every navigation (see lib/theme.ts).
            'theme' => $user ? ($user->preferences['theme'] ?? 'light') : 'light',
            'twoFactorRequired' => TwoFactorEnforcement::enrollmentRequired(),
            // Running (or paused) timer, if any — the header pill follows it
            // across pages. Page-specific `activeTimer` props win on merge.
            'activeTimer' => $user ? TimeSession::currentFor($user) : null,
            'ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
        ]);
    }
}
