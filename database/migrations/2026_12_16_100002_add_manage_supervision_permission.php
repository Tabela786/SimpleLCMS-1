<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Supervision is a new permission. Firm admins (and the platform owner)
 * receive it; lawyer roles are left untouched so a partner is granted it
 * on purpose from the Roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'manage_supervision', 'guard_name' => 'web']);

        Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', ['super_admin', 'firm_admin'])
            ->each(function (Role $role) {
                $role->givePermissionTo('manage_supervision');
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Leave the permission in place: removing it could lock a partner
        // out of reviews already recorded. Drop it by hand if ever needed.
    }
};
