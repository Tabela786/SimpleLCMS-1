<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Payments out of the client account wait for a second person before they
 * are posted. Receipts and existing rows stay posted (the column default).
 * The new permission is added for firm admins; other roles are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->nullable()->after('transaction_type');
            $table->string('approval_status', 32)->default('posted')->after('amount');
            $table->string('payee_kind', 32)->nullable()->after('approval_status');
            $table->uuid('approved_by')->nullable()->after('created_by');
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->uuid('rejected_by')->nullable()->after('approved_at');
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('rejection_reason')->nullable()->after('rejected_at');
            $table->boolean('self_approved')->default(false)->after('rejection_reason');
            $table->text('self_approval_reason')->nullable()->after('self_approved');

            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();
            $table->index(['firm_id', 'approval_status']);
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate([
            'name' => 'approve_client_account_payments',
            'guard_name' => 'web',
        ]);

        foreach (['super_admin', 'firm_admin'] as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->whereNull('firm_id')->first();
            $role?->givePermissionTo('approve_client_account_payments');
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropForeign(['approved_by']);
            $table->dropForeign(['rejected_by']);
            $table->dropIndex(['firm_id', 'approval_status']);
            $table->dropColumn([
                'amount',
                'approval_status',
                'payee_kind',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'self_approved',
                'self_approval_reason',
            ]);
        });
    }
};
