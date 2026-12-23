<?php

use App\Services\ClientReferenceGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff-set next step on a matter, a per-firm matter reference format,
 * and a sequential client reference. Existing matter numbers stay as they
 * are. Contacts that already have a reference keep it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->string('matter_reference_format', 40)->default('prefix_year_sequence')->after('matter_sequence');
            $table->unsignedInteger('client_sequence')->default(0)->after('matter_reference_format');
            $table->unsignedInteger('client_code_sequence')->default(0)->after('client_sequence');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('file_code', 20)->nullable()->after('reference');
            $table->unique(['firm_id', 'file_code']);
        });

        Schema::table('matters', function (Blueprint $table) {
            $table->string('next_step', 255)->nullable()->after('deadline');
            $table->date('next_step_due')->nullable()->after('next_step');
        });

        app(ClientReferenceGenerator::class)->backfillMissing();
    }

    public function down(): void
    {
        Schema::table('matters', function (Blueprint $table) {
            $table->dropColumn(['next_step', 'next_step_due']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropUnique(['firm_id', 'file_code']);
            $table->dropColumn('file_code');
        });

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn(['matter_reference_format', 'client_sequence', 'client_code_sequence']);
        });
    }
};
