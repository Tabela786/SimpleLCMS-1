<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->unsignedSmallInteger('client_update_interval_days')->default(28)->after('file_retention_years');
        });

        Schema::table('matters', function (Blueprint $table) {
            $table->timestamp('last_client_update_at')->nullable()->after('imported_at');
            $table->string('last_client_update_note', 500)->nullable()->after('last_client_update_at');
            $table->uuid('last_client_update_by')->nullable()->after('last_client_update_note');
            $table->foreign('last_client_update_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('matters', function (Blueprint $table) {
            $table->dropForeign(['last_client_update_by']);
            $table->dropColumn(['last_client_update_at', 'last_client_update_note', 'last_client_update_by']);
        });

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn('client_update_interval_days');
        });
    }
};
