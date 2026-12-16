<?php

use App\Support\MatterDeadlineBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matters', function (Blueprint $table) {
            // Staff-set matter deadline. A date, not a task due date, and
            // not a limitation date.
            $table->date('deadline')->nullable()->after('closed_at')->index();
        });

        MatterDeadlineBackfill::copyFromOpenTasks();
    }

    public function down(): void
    {
        Schema::table('matters', function (Blueprint $table) {
            $table->dropIndex(['deadline']);
            $table->dropColumn('deadline');
        });
    }
};
