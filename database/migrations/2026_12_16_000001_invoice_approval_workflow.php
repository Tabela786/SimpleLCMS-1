<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Draft invoices are prepared without a number. Approval (a separate
 * permission) numbers them, marks the work billed and posts the bill.
 * Credit notes reverse that bill. Chasers are counted, never auto-sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->boolean('vat_registered')->default(true)->after('vat_number');
            $table->string('invoice_from_email')->nullable()->after('invoice_reminders_enabled');
            $table->unsignedInteger('credit_note_sequence')->default(0)->after('invoice_sequence');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->boolean('vatable')->default(false)->after('vat_amount');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('sent_at');
            $table->uuid('approved_by')->nullable()->after('approved_at');
            $table->uuid('sent_by')->nullable()->after('approved_by');
            $table->unsignedTinyInteger('chasers_sent')->default(0)->after('emails_sent_count');
            $table->timestamp('last_chaser_at')->nullable()->after('chasers_sent');
            $table->uuid('ledger_transaction_id')->nullable()->after('last_chaser_at');
            $table->string('credit_note_number')->nullable()->after('ledger_transaction_id');
            $table->timestamp('credited_at')->nullable()->after('credit_note_number');
            $table->uuid('credited_by')->nullable()->after('credited_at');
        });

        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->boolean('vatable')->default(true)->after('vat_amount');
        });

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE invoices ALTER COLUMN invoice_number DROP NOT NULL');
            DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_status_check');
            DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_status_check CHECK (status IN ('draft', 'approved', 'sent', 'partial', 'paid', 'written_off', 'cancelled', 'credited'))");
            DB::statement('ALTER TABLE financial_transactions DROP CONSTRAINT IF EXISTS financial_transactions_transaction_type_check');
            DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT financial_transactions_transaction_type_check CHECK (transaction_type IN ('client_receipt', 'client_payment', 'client_to_office_transfer', 'reversal', 'bill'))");
        } else {
            DB::statement('ALTER TABLE invoices MODIFY invoice_number VARCHAR(255) NULL');
            DB::statement("ALTER TABLE financial_transactions MODIFY transaction_type ENUM('client_receipt', 'client_payment', 'client_to_office_transfer', 'reversal', 'bill') NOT NULL");
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'approve_invoices', 'guard_name' => 'web']);

        foreach (['super_admin', 'firm_admin'] as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->whereNull('firm_id')->first();
            if ($role && ! $role->hasPermissionTo('approve_invoices')) {
                $role->givePermissionTo('approve_invoices');
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('invoice_line_items', function (Blueprint $table) {
            $table->dropColumn('vatable');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn([
                'approved_at', 'approved_by', 'sent_by', 'chasers_sent', 'last_chaser_at',
                'ledger_transaction_id', 'credit_note_number', 'credited_at', 'credited_by',
            ]);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('vatable');
        });

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn(['vat_registered', 'invoice_from_email', 'credit_note_sequence']);
        });

        $permission = Permission::where('name', 'approve_invoices')->where('guard_name', 'web')->first();
        $permission?->delete();
    }
};
