<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Firm admins may bring in data from another system. Lawyers do not receive
 * this permission. Custom roles are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'manage_data_import', 'guard_name' => 'web']);

        foreach (['super_admin', 'firm_admin'] as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->whereNull('firm_id')->first();
            if ($role && ! $role->hasPermissionTo('manage_data_import')) {
                $role->givePermissionTo('manage_data_import');
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Shared reference data. Rolling back does not strip the permission.
    }
};
