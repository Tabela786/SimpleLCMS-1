<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paid SRA Audit Ready add-on: per-firm switch (off by default) and the
 * breaches, complaints and undertakings registers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->boolean('sra_audit_ready_enabled')->default(false)->after('subscription_status');
        });

        Schema::create('compliance_register_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->string('type', 20);
            $table->string('title');
            $table->text('details');
            $table->string('status', 20)->default('open');
            $table->uuid('matter_id')->nullable();
            $table->uuid('recorded_by')->nullable();
            $table->date('occurred_on');
            $table->date('due_on')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamp('signed_off_at')->nullable();
            $table->uuid('signed_off_by')->nullable();
            $table->string('sign_off_name')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->nullOnDelete();
            $table->foreign('recorded_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('signed_off_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['firm_id', 'type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_register_entries');

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn('sra_audit_ready_enabled');
        });
    }
};
