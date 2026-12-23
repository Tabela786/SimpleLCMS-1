<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\RoleController;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Rules\AssignableRole;
use App\Services\Compliance\HealthCheckCatalogue;
use App\Services\Compliance\HealthCheckSettings;
use App\Support\Letters\LetterCatalogue;
use App\Support\PermissionGroups;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Self-service settings. Every action is scoped to the authenticated user
 * (or their firm): there are no ID parameters, so one user can never touch
 * another user's profile, password, or preferences by design.
 */
class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $firm = $user->firm;
        $firmId = $user->firm_id;

        $canEditFirm = $firm ? $user->can('update', $firm) : false;
        $matterReferenceFormats = $canEditFirm ? \App\Services\MatterReferenceGenerator::options($firm) : [];
        // Team tab: firm admins plus delegated user-managers (any user verb).
        // Roles tab stays firm_admin-only (canManageRoles): handing out
        // permissions stays an admin act even when user admin is delegated.
        $canManageTeam = ! $user->hasRole('super_admin') && ($user->hasRole('firm_admin')
            || $user->hasPermissionTo('view_users')
            || $user->hasPermissionTo('manage_users'));
        $canManageRoles = ! $user->hasRole('super_admin') && $user->hasRole('firm_admin');

        // Team data mirrors Admin\UserController@index / Admin\RoleController@index
        // so the embedded managers show exactly what their standalone pages show.
        $team = [];
        if ($canManageTeam) {
            $users = User::where('firm_id', $firmId)
                ->with(['roles:id,name', 'permissions:id,name'])
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'email', 'role', 'phone', 'rate_per_hour', 'is_active', 'totp_enabled', 'last_login_at', 'avatar_url', 'created_at']);

            $team['users'] = $users->map(fn ($u) => [
                'id' => $u->id, 'full_name' => $u->full_name, 'email' => $u->email,
                'role' => $u->role, 'roles' => $u->roles->pluck('name')->toArray(),
                'phone' => $u->phone, 'rate_per_hour' => $u->rate_per_hour,
                'is_active' => $u->is_active, 'totp_enabled' => $u->totp_enabled,
                'can_view_finances' => $u->hasPermissionTo('view_finances'),
                'can_manage_finances' => $u->hasPermissionTo('manage_finances'),
                'last_login_at' => $u->last_login_at, 'avatar_url' => $u->avatar_url,
                'created_at' => $u->created_at,
            ]);
            // Platform roles (super_admin) are never listed in a firm context.
            // The shared lawyer template is never offered: each firm assigns
            // its own lawyer row (provisioned at firm creation).
            $team['availableRoles'] = Role::where(function ($q) use ($firmId) {
                $q->where('firm_id', $firmId)->orWhereNull('firm_id');
            })
                ->whereNotIn('name', AssignableRole::PLATFORM_ROLES)
                ->where(function ($q) {
                    $q->where('name', '!=', 'lawyer')->orWhereNotNull('firm_id');
                })
                ->orderByDesc('is_system')
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'is_system']);

            // Roles tab: same data as Admin\RoleController@index so the
            // embedded manager matches the standalone page exactly. Firm
            // admins only -- delegated user-managers must never see the
            // permission catalogue they cannot manage.
            if ($canManageRoles) {
                $team['roles'] = Role::where(function ($q) use ($firmId) {
                    $q->where('firm_id', $firmId)->orWhereNull('firm_id');
                })
                    ->whereNotIn('name', AssignableRole::PLATFORM_ROLES)
                    ->where(function ($q) {
                        $q->where('name', '!=', 'lawyer')->orWhereNotNull('firm_id');
                    })
                    ->withCount('permissions')
                    ->withCount('users')
                    ->orderByDesc('is_system')
                    ->orderBy('name')
                    ->get(['id', 'name', 'guard_name', 'description', 'is_system', 'firm_id', 'permissions_count', 'users_count'])
                    ->map(function ($role) use ($firmId) {
                        $role->load('permissions:id,name');

                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'description' => $role->description,
                            'is_system' => $role->is_system,
                            'is_builtin' => $role->firm_id === null && in_array($role->name, RoleController::BUILT_IN_ROLES),
                            'is_default' => $role->firm_id === $firmId && $role->name === 'lawyer',
                            'firm_id' => $role->firm_id,
                            'permissions_count' => $role->permissions_count,
                            'users_count' => $role->users_count,
                            'permissions' => $role->permissions->pluck('name')->toArray(),
                        ];
                    });
                $team['groupedPermissions'] = Permission::where('guard_name', 'web')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->groupBy(fn ($p) => PermissionGroups::entity($p->name))
                    ->map(fn ($perms) => $perms->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->toArray())
                    ->toArray();
            }

        }

        $canManageLetterTemplates = (bool) ($firm && $user->is_active && (
            $user->isFirmAdmin() || $user->hasPermissionTo('manage_letter_templates')
        ));
        $canManageInvoiceTemplates = (bool) ($firm && $user->is_active && (
            $user->isFirmAdmin()
            || $user->hasRole('partner')
            || $user->hasRole('cofa')
            || $user->hasPermissionTo('manage_letter_templates')
        ));

        $letterTemplateRows = [];
        $invoiceTemplate = null;
        if ($canManageLetterTemplates || $canManageInvoiceTemplates) {
            $stored = LetterTemplate::where('firm_id', $firmId)->get();
            $invoiceRow = $stored->first(fn ($row) => $row->kind === 'invoice' && $row->matter_type === 'default');
            $invoiceTemplate = $invoiceRow ? [
                'id' => $invoiceRow->id,
                'original_name' => $invoiceRow->original_name,
                'updated_at' => $invoiceRow->updated_at?->toIso8601String(),
            ] : null;
        }
        if ($canManageLetterTemplates) {
            $stored = LetterTemplate::where('firm_id', $firmId)->get();
            foreach (LetterCatalogue::MATTER_TYPES as $type => $typeLabel) {
                $templates = [];
                foreach (array_keys(LetterCatalogue::KINDS) as $kind) {
                    $match = $stored->first(fn ($row) => $row->kind === $kind && $row->matter_type === $type);
                    $templates[$kind] = $match ? [
                        'id' => $match->id,
                        'original_name' => $match->original_name,
                        'updated_at' => $match->updated_at?->toIso8601String(),
                    ] : null;
                }
                $letterTemplateRows[] = [
                    'matter_type' => $type,
                    'label' => $typeLabel,
                    'templates' => $templates,
                ];
            }
        }

        $healthCheck = null;
        if ($canEditFirm && $firm) {
            $healthSettings = app(HealthCheckSettings::class);
            $resolved = $healthSettings->resolved($firm);
            $adminIds = $healthSettings->firmAdminIds($firm);
            $healthCheck = [
                'weekly_recipient_ids' => $resolved['weekly_recipient_ids'],
                'monthly_recipient_ids' => $resolved['monthly_recipient_ids'],
                'serious_extra_recipient_ids' => $resolved['serious_extra_recipient_ids'],
                'thresholds' => $resolved['thresholds'],
                'checks' => $resolved['checks'],
                'catalogue' => HealthCheckCatalogue::forSettings(),
                'staff' => User::query()
                    ->where('firm_id', $firmId)
                    ->where('is_active', true)
                    ->orderBy('full_name')
                    ->get(['id', 'full_name', 'email'])
                    ->map(fn (User $member) => [
                        'id' => $member->id,
                        'full_name' => $member->full_name,
                        'email' => $member->email,
                        'is_firm_admin' => in_array((string) $member->id, $adminIds, true),
                    ])
                    ->values(),
            ];
        }

        return Inertia::render('Settings/Index', [
            'preferences' => $user->preferences ?? ['theme' => 'light'],
            'canEditFirm' => $canEditFirm,
            'canManageTeam' => $canManageTeam,
            'canManageRoles' => $canManageRoles,
            'canManageLetterTemplates' => $canManageLetterTemplates,
            'canManageInvoiceTemplates' => $canManageInvoiceTemplates,
            'invoiceTemplate' => $invoiceTemplate,
            'invoiceMergeFields' => \App\Services\InvoiceTemplateService::mergeFields(),
            'firm' => $canEditFirm ? $firm : null,
            'matterReferenceFormats' => $matterReferenceFormats,
            'isSuperAdmin' => $user->hasRole('super_admin'),
            'letterTemplateRows' => $letterTemplateRows,
            'letterKinds' => collect(LetterCatalogue::KINDS)->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
            ])->values(),
            'letterMergeFields' => LetterCatalogue::MERGE_FIELDS,
            'letterFromEmail' => $firm?->letter_from_email ?? '',
            'letterFromFallback' => (string) config('mail.from.address'),
            'healthCheck' => $healthCheck,
            ...$team,
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
        ]);

        $request->user()->update($validated);

        activity()->causedBy($request->user())->log('profile_updated');

        return back()->with('success', 'Profile updated.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'theme' => ['sometimes', 'in:light,dark,system'],
        ]);

        $user = $request->user();
        // Merge, never replace: keys this client doesn't know survive.
        $user->forceFill([
            'preferences' => array_merge($user->preferences ?? [], $validated),
        ])->save();

        return back()->with('success', 'Preferences saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);

        $user = $request->user();

        // Any other session holding this account (a forgotten office login, a
        // stolen cookie) dies with the old password: logoutOtherDevices must
        // run while the current password still verifies, i.e. before the save.
        // The auth.session middleware enforces the kill on next request.
        Auth::guard('web')->logoutOtherDevices($validated['current_password']);

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        activity()->causedBy($user)->log('password_changed');

        return back()->with('success', 'Password changed. Other devices have been signed out.');
    }

    public function updateHealthCheck(Request $request): RedirectResponse
    {
        $user = $request->user();
        $firm = $user->firm;
        abort_unless($firm && $user->can('update', $firm), 403);

        $staff = function (string $attribute, mixed $value, Closure $fail) use ($firm) {
            $ok = User::query()
                ->where('firm_id', $firm->id)
                ->where('is_active', true)
                ->where('id', $value)
                ->exists();
            if (! $ok) {
                $fail('Recipients must be members of staff at this firm.');
            }
        };

        $validated = $request->validate([
            'weekly_recipient_ids' => ['required', 'array', 'min:1'],
            'weekly_recipient_ids.*' => ['uuid', $staff],
            'monthly_recipient_ids' => ['required', 'array', 'min:1'],
            'monthly_recipient_ids.*' => ['uuid', $staff],
            'serious_extra_recipient_ids' => ['present', 'array'],
            'serious_extra_recipient_ids.*' => ['uuid', $staff],
            'dormant_days' => ['required', 'integer', 'min:14', 'max:365'],
            'deadline_warning_days' => ['required', 'integer', 'min:1', 'max:90'],
            'unbilled_time_days' => ['required', 'integer', 'min:7', 'max:365'],
            'checks' => ['required', 'array'],
            'checks.overdue_tasks' => ['required', 'boolean'],
            'checks.unbilled_time' => ['required', 'boolean'],
        ]);

        $settings = $firm->settings ?? [];
        $settings['health_check'] = [
            'weekly_recipient_ids' => array_values($validated['weekly_recipient_ids']),
            'monthly_recipient_ids' => array_values($validated['monthly_recipient_ids']),
            'serious_extra_recipient_ids' => array_values($validated['serious_extra_recipient_ids'] ?? []),
            'thresholds' => [
                'dormant_days' => (int) $validated['dormant_days'],
                'deadline_warning_days' => (int) $validated['deadline_warning_days'],
                'unbilled_time_days' => (int) $validated['unbilled_time_days'],
            ],
            // Only the optional checks are stored. Serious checks are ignored
            // if a request tries to switch them off.
            'checks' => [
                'overdue_tasks' => (bool) $validated['checks']['overdue_tasks'],
                'unbilled_time' => (bool) $validated['checks']['unbilled_time'],
            ],
        ];
        $firm->settings = $settings;
        $firm->save();

        activity()->causedBy($user)->performedOn($firm)->log('health_check_settings_updated');

        return back()->with('success', 'Health check settings saved.');
    }
}
