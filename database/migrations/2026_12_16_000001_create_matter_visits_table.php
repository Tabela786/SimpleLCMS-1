<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matter_visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('user_id');
            $table->uuid('matter_id');
            $table->timestamp('last_viewed_at');
            // Activity row the user had already reached. The next visit lists
            // only rows after this, so a change in the same second is not lost
            // and is not shown twice.
            $table->unsignedBigInteger('last_activity_id')->default(0);
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->unique(['user_id', 'matter_id']);
            $table->index('firm_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matter_visits');
    }
};
