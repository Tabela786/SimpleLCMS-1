<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\AssignableRole;
use App\Support\PermissionGroups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    /**
     * Shared with SettingsController so both role listings agree on built-ins.
     *
     * super_admin lives in the platform console. firm_admin and lawyer are
     * shared system roles: the firm admin creates custom roles for variations
     * instead of editing these, so one firm's change can never leak
     * platform-wide into another firm.
     */
    public const BUILT_IN_ROLES = ['super_admin', 'firm_admin', 'lawyer', 'partner', 'cofa', 'accounts'];

    /** Firm-owned roles whose names stay fixed so grants keep resolving. Permissions can still be edited. */
    public const FIXED_FIRM_ROLES = ['lawyer', 'partner', 'cofa', 'accounts'];

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', User::class);

        $firmId = $request->user()->firm_id;

        // The platform owner role is not manageable from a firm context.
        // Neither is the shared lawyer template: each firm edits its own
        // lawyer row instead (provisioned at firm creation).
        $roles = Role::where(function ($q) use ($firmId) {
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
            ->get(['id', 'name', 'guard_name', 'description', 'is_system', 'firm_id', 'permissions_count', 'users_count']);

        // Group permissions by entity for the UI
        $permissions = Permission::where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->groupBy(fn ($p) => PermissionGroups::entity($p->name))
            ->map(fn ($perms) => $perms->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->toArray())
            ->toArray();

        // Load permissions for each role
        $rolesWithPerms = $roles->map(function ($role) use ($firmId) {
            $role->load('permissions:id,name');

            return [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'is_system' => $role->is_system,
                'is_builtin' => $role->firm_id === null && in_array($role->name, self::BUILT_IN_ROLES),
                'is_default' => $role->firm_id === $firmId && $role->name === 'lawyer',
                'firm_id' => $role->firm_id,
                'permissions_count' => $role->permissions_count,
                'users_count' => $role->users_count,
                'permissions' => $role->permissions->pluck('name')->toArray(),
            ];
        });

        return Inertia::render('Admin/Roles/Index', [
            'roles' => $rolesWithPerms,
            'groupedPermissions' => $permissions,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', User::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $this->assertGrantable($request->user(), $validated['permissions']);

        $firmId = $request->user()->firm_id;

        // Check for duplicate name within firm scope
        $exists = Role::where('name', $validated['name'])
            ->where('guard_name', 'web')
            ->where(function ($q) use ($firmId) {
                $q->where('firm_id', $firmId)->orWhereNull('firm_id');
            })
            ->exists();

        if ($exists) {
            return back()->withErrors(['name' => 'A role with this name already exists.']);
        }

        DB::transaction(function () use ($validated, $firmId) {
            $role = Role::create([
                'name' => $validated['name'],
                'guard_name' => 'web',
                'description' => $validated['description'] ?? null,
                'firm_id' => $firmId,
                'is_system' => false,
            ]);

            $role->syncPermissions($validated['permissions']);
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        activity()->causedBy($request->user())->log('role_created');

        return redirect()->route('admin.roles.index')->with('success', "Role '{$validated['name']}' created.");
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $this->authorize('editAny', User::class);

        // A firm may only edit roles it owns. Shared system roles (firm_id IS
        // NULL) are platform-wide -- editing one would change permissions for
        // every other firm on the platform.
        $firmId = $request->user()->firm_id;
        abort_unless($role->firm_id !== null && $role->firm_id === $firmId, 403);

        // Prevent editing built-in roles, except the firm's own lawyer row:
        // that one is the editable default (permissions + description only,
        // the name stays fixed so grants keep resolving).
        $isFixedName = in_array($role->name, self::FIXED_FIRM_ROLES, true);
        if (! $isFixedName && in_array($role->name, self::BUILT_IN_ROLES)) {
            return back()->withErrors(['name' => 'Built-in roles cannot be edited.']);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        // Renaming onto an existing role would violate the unique constraint
        // (and silently merge two roles' meanings): refuse with a message.
        $duplicate = Role::where('name', $validated['name'])
            ->where('guard_name', 'web')
            ->where('id', '!=', $role->id)
            ->where(function ($q) use ($firmId) {
                $q->where('firm_id', $firmId)->orWhereNull('firm_id');
            })
            ->exists();
        if (! $isFixedName && $duplicate) {
            return back()->withErrors(['name' => 'A role with this name already exists.']);
        }

        $this->assertGrantable($request->user(), $validated['permissions']);

        DB::transaction(function () use ($role, $validated, $isFixedName) {
            $attrs = ['description' => $validated['description'] ?? null];
            if (! $isFixedName) {
                $attrs['name'] = $validated['name'];
            }
            $role->update($attrs);

            $role->syncPermissions($validated['permissions']);
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        activity()->causedBy($request->user())->log('role_updated');

        return back()->with('success', "Role '{$role->name}' updated.");
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        $this->authorize('deleteAny', User::class);

        // As in update(): shared system roles are platform-wide and are never
        // deletable from a firm-scoped route -- fail closed first, so shared
        // rows behave exactly like foreign rows (403, no existence signal).
        $firmId = $request->user()->firm_id;
        abort_unless($role->firm_id !== null && $role->firm_id === $firmId, 403);

        // Prevent deleting built-in roles, including the firm's default
        // lawyer row: users must always have a default role to fall back on.
        if (in_array($role->name, self::BUILT_IN_ROLES)) {
            return back()->withErrors(['name' => 'Built-in roles cannot be deleted.']);
        }

        $roleName = $role->name;

        DB::transaction(function () use ($role) {
            $role->users()->detach();
            $role->delete();
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        activity()->causedBy($request->user())->log('role_deleted');

        return redirect()->route('admin.roles.index')->with('success', "Role '{$roleName}' deleted.");
    }

    /**
     * A role may only carry permissions the granting user holds themselves.
     * Without this, any admin could mint a role with the full permission
     * catalogue and assign it onward.
     */
    private function assertGrantable(User $actor, array $permissions): void
    {
        $held = $actor->getAllPermissions()->pluck('name')->all();

        $escalating = array_values(array_diff($permissions, $held));

        abort_if($escalating !== [], 403, 'You cannot grant permissions you do not hold: '.implode(', ', $escalating));
    }
}
