<?php

use App\Models\Firm;
use App\Support\DefaultRoles;
use App\Support\ProvisionsFirmRoles;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Partner, COFA and Accounts, one set per firm. Safe to run more than once.
 * Existing permission sets on a firm's roles are not overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = array_unique(array_merge(
            DefaultRoles::PARTNER_PERMISSIONS,
            DefaultRoles::COFA_PERMISSIONS,
            DefaultRoles::ACCOUNTS_PERMISSIONS,
        ));

        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        foreach (Firm::query()->cursor() as $firm) {
            ProvisionsFirmRoles::for($firm);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Roles stay. Removing them would detach people who already hold them.
    }
};
