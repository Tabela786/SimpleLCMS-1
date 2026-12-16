<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('letter_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->string('kind', 32);
            $table->string('matter_type', 32);
            $table->string('original_name');
            $table->text('storage_path');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->uuid('uploaded_by_id')->nullable();
            $table->timestamps();

            $table->unique(['firm_id', 'kind', 'matter_type']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('uploaded_by_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('letter_templates');
    }
};
