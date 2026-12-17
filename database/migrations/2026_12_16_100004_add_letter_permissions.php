<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds letter permissions without resetting any role.
 *
 * send_letters is given to every lawyer role (the fee-earner default) and
 * to firm admins. manage_letter_templates is given to firm admins only.
 * Custom roles are left as they are; a firm admin can grant them on the
 * Roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (['send_letters', 'manage_letter_templates'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        Role::query()
            ->where('guard_name', 'web')
            ->where('name', 'lawyer')
            ->each(function (Role $role) {
                $role->givePermissionTo('send_letters');
            });

        Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', ['firm_admin', 'super_admin'])
            ->each(function (Role $role) {
                $role->givePermissionTo(['send_letters', 'manage_letter_templates']);
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Leave the permissions in place so a rollback cannot lock a firm
        // out of letters that are already on their matters.
    }
};
