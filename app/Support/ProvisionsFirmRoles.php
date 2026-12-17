<?php

namespace App\Support;

use App\Models\Firm;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Gives every firm its own lawyer, partner, COFA and accounts roles.
 *
 * The shared rows (firm_id NULL) are templates. A firm admin must never
 * edit one, because a shared row would change every firm. Each firm owns
 * its own rows. Users are always assigned their own firm's row.
 *
 * Idempotent: safe on firm creation and from the backfill migration.
 * A role that already has permissions is left alone, so a firm's own
 * edits are not wiped when this runs again.
 */
class ProvisionsFirmRoles
{
    public static function for(Firm $firm): Role
    {
        foreach (DefaultRoles::firmRoles() as $name => $definition) {
            foreach ($definition['permissions'] as $permission) {
                Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            }

            $role = Role::firstOrNew([
                'name' => $name,
                'guard_name' => 'web',
                'firm_id' => $firm->id,
            ]);

            if (! $role->exists) {
                $role->fill([
                    'description' => $definition['description'],
                    'is_system' => true,
                ]);
                $role->save();
            }

            if ($role->permissions()->count() === 0) {
                $role->syncPermissions($definition['permissions']);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return Role::query()
            ->where('name', 'lawyer')
            ->where('guard_name', 'web')
            ->where('firm_id', $firm->id)
            ->firstOrFail();
    }
}
