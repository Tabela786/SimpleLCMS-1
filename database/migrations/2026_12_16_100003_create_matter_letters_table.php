<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matter_letters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('matter_id');
            $table->string('kind', 32);
            $table->uuid('document_id')->nullable();
            $table->uuid('template_id')->nullable();
            $table->boolean('used_sample_template')->default(false);
            $table->string('status', 32)->default('draft');
            $table->timestamp('sent_at')->nullable();
            $table->uuid('sent_by_id')->nullable();
            $table->string('sent_to')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->uuid('posted_by_id')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->uuid('signed_by_id')->nullable();
            $table->uuid('signed_document_id')->nullable();
            $table->uuid('chaser_document_id')->nullable();
            $table->boolean('chaser_pending')->default(false);
            $table->unsignedTinyInteger('chasers_prepared')->default(0);
            $table->unsignedTinyInteger('chasers_sent')->default(0);
            $table->timestamp('chaser_prepared_at')->nullable();
            $table->timestamp('last_chaser_sent_at')->nullable();
            $table->uuid('last_chaser_sent_by_id')->nullable();
            $table->timestamps();

            $table->unique(['matter_id', 'kind']);
            $table->index(['firm_id', 'status']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('template_id')->references('id')->on('letter_templates')->nullOnDelete();
            $table->foreign('signed_document_id')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('chaser_document_id')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('sent_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('posted_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('signed_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('last_chaser_sent_by_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matter_letters');
    }
};
