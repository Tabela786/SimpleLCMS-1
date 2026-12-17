<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Working papers for a client-account reconciliation (SRA Accounts Rules
 * 2019, rule 8.3): cash-book ticks, an optional statement file, and a
 * locked COFA sign-off. The existing quick balance check is unchanged;
 * its rows stay workflow_status = snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->string('workflow_status', 20)->default('snapshot')->after('status');
            $table->timestamp('signed_off_at')->nullable()->after('workflow_status');
            $table->uuid('signed_off_by')->nullable()->after('signed_off_at');
            $table->string('sign_off_name')->nullable()->after('signed_off_by');
            $table->text('sign_off_comment')->nullable()->after('sign_off_name');
            $table->decimal('adjusted_bank_balance', 12, 2)->nullable()->after('discrepancy');
            $table->decimal('bank_cash_difference', 12, 2)->nullable()->after('adjusted_bank_balance');
            $table->decimal('cash_ledger_difference', 12, 2)->nullable()->after('bank_cash_difference');
            $table->text('bank_difference_explanation')->nullable()->after('notes');
            $table->text('ledger_difference_explanation')->nullable()->after('bank_difference_explanation');
            $table->string('statement_disk_path')->nullable();
            $table->string('statement_original_name')->nullable();
            $table->char('statement_sha256', 64)->nullable();
            $table->string('statement_parse_status', 20)->nullable();
            $table->json('csv_headers')->nullable();
            $table->json('column_mapping')->nullable();
            $table->json('statement_warnings')->nullable();
            $table->decimal('csv_closing_balance', 12, 2)->nullable();
            $table->json('ledger_snapshot')->nullable();

            $table->foreign('signed_off_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['firm_id', 'workflow_status'], 'rec_firm_workflow_idx');
            $table->unique(['firm_id', 'statement_sha256'], 'rec_statement_hash_unique');
        });

        Schema::create('reconciliation_cash_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('bank_reconciliation_id');
            $table->uuid('ledger_posting_id');
            $table->uuid('matter_id')->nullable();
            $table->string('matter_number')->nullable();
            $table->string('matter_name')->nullable();
            $table->date('value_date');
            $table->text('narrative');
            $table->string('reference')->nullable();
            $table->string('entry_type', 10);
            $table->decimal('amount', 12, 2);
            $table->boolean('cleared')->default(false);
            $table->string('cleared_source', 10)->nullable();
            $table->text('explanation')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('bank_reconciliation_id')->references('id')->on('bank_reconciliations')->cascadeOnDelete();
            $table->foreign('ledger_posting_id')->references('id')->on('ledger_postings')->restrictOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->nullOnDelete();
            $table->unique(['bank_reconciliation_id', 'ledger_posting_id'], 'rec_cash_posting_unique');
            $table->index(['firm_id', 'bank_reconciliation_id']);
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('bank_reconciliation_id');
            $table->date('line_date');
            $table->text('description');
            $table->decimal('money_in', 12, 2)->default(0);
            $table->decimal('money_out', 12, 2)->default(0);
            $table->decimal('balance', 12, 2)->nullable();
            $table->string('reference')->nullable();
            $table->text('explanation')->nullable();
            $table->uuid('suggested_cash_item_id')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('bank_reconciliation_id')->references('id')->on('bank_reconciliations')->cascadeOnDelete();
            $table->index(['firm_id', 'bank_reconciliation_id']);
        });

        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->foreign('suggested_cash_item_id')->references('id')->on('reconciliation_cash_items')->nullOnDelete();
        });

        Schema::create('reconciliation_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('bank_reconciliation_id');
            $table->uuid('statement_line_id');
            $table->uuid('cash_item_id');
            $table->decimal('amount', 12, 2);
            $table->string('match_source', 10);
            $table->uuid('created_by');
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('bank_reconciliation_id')->references('id')->on('bank_reconciliations')->cascadeOnDelete();
            $table->foreign('statement_line_id')->references('id')->on('bank_statement_lines')->cascadeOnDelete();
            $table->foreign('cash_item_id')->references('id')->on('reconciliation_cash_items')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->index(['firm_id', 'bank_reconciliation_id']);
        });

        Schema::create('reconciliation_ledger_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('bank_reconciliation_id');
            $table->uuid('matter_id');
            $table->string('matter_number')->nullable();
            $table->string('matter_name')->nullable();
            $table->decimal('balance', 12, 2);
            $table->text('explanation')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('bank_reconciliation_id')->references('id')->on('bank_reconciliations')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->restrictOnDelete();
            $table->unique(['bank_reconciliation_id', 'matter_id'], 'rec_flag_matter_unique');
            $table->index(['firm_id', 'bank_reconciliation_id']);
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'sign_reconciliation', 'guard_name' => 'web']);

        foreach (['super_admin', 'firm_admin'] as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->whereNull('firm_id')->first();
            if ($role) {
                $role->syncPermissions(Permission::where('guard_name', 'web')->pluck('name')->all());
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_ledger_flags');
        Schema::dropIfExists('reconciliation_matches');
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('reconciliation_cash_items');

        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->dropForeign(['signed_off_by']);
            $table->dropUnique('rec_statement_hash_unique');
            $table->dropIndex('rec_firm_workflow_idx');
            $table->dropColumn([
                'workflow_status', 'signed_off_at', 'signed_off_by', 'sign_off_name', 'sign_off_comment',
                'adjusted_bank_balance', 'bank_cash_difference', 'cash_ledger_difference',
                'bank_difference_explanation', 'ledger_difference_explanation',
                'statement_disk_path', 'statement_original_name', 'statement_sha256',
                'statement_parse_status', 'csv_headers', 'column_mapping', 'statement_warnings',
                'csv_closing_balance', 'ledger_snapshot',
            ]);
        });
    }
};
