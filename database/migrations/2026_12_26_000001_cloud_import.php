<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-firm OneDrive / SharePoint Direct Import switch (off by default)
 * and encrypted Microsoft Graph connections for read-only file browse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->boolean('cloud_import_enabled')->default(false)->after('sra_audit_ready_enabled');
        });

        Schema::create('user_cloud_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('user_id');
            $table->string('provider', 40)->default('microsoft');
            $table->string('email_address')->nullable();
            $table->string('display_name')->nullable();
            $table->string('microsoft_user_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->text('scopes')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider']);
            $table->index(['firm_id', 'user_id']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_cloud_connections');

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn('cloud_import_enabled');
        });
    }
};
