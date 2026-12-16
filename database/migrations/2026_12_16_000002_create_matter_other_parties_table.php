<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other people on a matter who are not the client: the opponent, the
 * respondent, their solicitor, an employer, and so on. Matters already
 * link contacts with a short role list; this is the simple extra list
 * staff fill in at intake so a conflict search has something to look at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matter_other_parties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained('firms')->cascadeOnDelete();
            $table->foreignUuid('matter_id')->constrained('matters')->cascadeOnDelete();
            $table->string('name');
            $table->string('type');
            $table->string('role');
            $table->string('company_number')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('postcode')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('added_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['firm_id', 'matter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matter_other_parties');
    }
};
