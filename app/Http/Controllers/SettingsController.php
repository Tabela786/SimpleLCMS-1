<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\RoleController;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Rules\AssignableRole;
use App\Support\Letters\LetterCatalogue;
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
                    ->groupBy(function ($p) {
                        $parts = explode('_', $p->name, 2);

                        return $parts[1] ?? 'other';
                    })
                    ->map(fn ($perms) => $perms->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->toArray())
                    ->toArray();
            }

        }

        $canManageLetterTemplates = (bool) ($firm && $user->is_active && (
            $user->isFirmAdmin() || $user->hasPermissionTo('manage_letter_templates')
        ));

        $letterTemplateRows = [];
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

        return Inertia::render('Settings/Index', [
            'preferences' => $user->preferences ?? ['theme' => 'light'],
            'canEditFirm' => $canEditFirm,
            'canManageTeam' => $canManageTeam,
            'canManageRoles' => $canManageRoles,
            'canManageLetterTemplates' => $canManageLetterTemplates,
            'firm' => $canEditFirm ? $firm : null,
            'isSuperAdmin' => $user->hasRole('super_admin'),
            'letterTemplateRows' => $letterTemplateRows,
            'letterKinds' => collect(LetterCatalogue::KINDS)->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
            ])->values(),
            'letterMergeFields' => LetterCatalogue::MERGE_FIELDS,
            'letterFromEmail' => $firm?->letter_from_email ?? '',
            'letterFromFallback' => (string) config('mail.from.address'),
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
}
