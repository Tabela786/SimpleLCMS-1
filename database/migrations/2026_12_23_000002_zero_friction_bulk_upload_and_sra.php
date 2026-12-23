<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('id_verification_checked_at')->nullable()->after('id_verification_status');
            $table->string('id_verification_notes', 500)->nullable()->after('id_verification_checked_at');
            $table->string('imported_via', 30)->nullable()->after('source_detail');
            $table->timestamp('imported_at')->nullable()->after('imported_via');
        });

        Schema::table('matters', function (Blueprint $table) {
            $table->string('imported_via', 30)->nullable()->after('custom_fields');
            $table->timestamp('imported_at')->nullable()->after('imported_via');
            $table->string('starter_pack', 40)->nullable()->after('imported_at');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->string('imported_via', 30)->nullable()->after('folder');
            $table->timestamp('imported_at')->nullable()->after('imported_via');
        });

        Schema::create('firm_api_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('created_by_id');
            $table->string('name', 80);
            $table->string('key_prefix', 16);
            $table->string('key_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->uuid('revoked_by_id')->nullable();
            $table->timestamps();

            $table->index(['firm_id', 'revoked_at']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('created_by_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firm_api_keys');

        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['imported_via', 'imported_at']);
        });
        Schema::table('matters', function (Blueprint $table) {
            $table->dropColumn(['imported_via', 'imported_at', 'starter_pack']);
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn([
                'id_verification_checked_at',
                'id_verification_notes',
                'imported_via',
                'imported_at',
            ]);
        });
    }
};
