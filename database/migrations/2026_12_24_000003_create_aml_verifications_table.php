<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aml_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('contact_id');
            $table->string('entity_type', 20)->default('individual');
            $table->string('company_number', 30)->nullable();
            $table->text('ubo_notes')->nullable();
            $table->string('id_document_type', 40)->nullable();
            $table->string('id_document_reference', 80)->nullable();
            $table->date('id_issued_at')->nullable();
            $table->date('id_expires_at')->nullable();
            $table->uuid('document_id')->nullable();
            $table->string('proof_of_address_type', 40)->nullable();
            $table->date('proof_of_address_date')->nullable();
            $table->string('aml_risk_level', 20)->default('low');
            $table->text('source_of_funds_notes')->nullable();
            $table->string('pep_sanctions_status', 30)->default('pending');
            $table->date('pep_sanctions_checked_at')->nullable();
            $table->string('verification_status', 20)->default('unverified');
            $table->uuid('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->date('next_review_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('external_provider', 40)->nullable();
            $table->string('external_reference', 80)->nullable();
            $table->timestamps();

            $table->index(['firm_id', 'contact_id']);
            $table->index(['firm_id', 'id_expires_at']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('verified_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aml_verifications');
    }
};
