<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The conflict_checks table already existed (who searched, a single term,
 * and clear / conflict_found / reviewed_and_cleared) but nothing wrote to
 * it. This adds the columns a real check needs, a "do not act" result, and
 * a simple list of the other people on a matter (opponents and so on).
 *
 * Both changes reverse cleanly. Existing rows are left in place.
 */
return new class extends Migration
{
    private const RESULTS = ['clear', 'conflict_found', 'reviewed_and_cleared', 'conflict_confirmed'];

    private const PREVIOUS_RESULTS = ['clear', 'conflict_found', 'reviewed_and_cleared'];

    public function up(): void
    {
        Schema::table('conflict_checks', function (Blueprint $table) {
            $table->foreignUuid('contact_id')->nullable()->after('matter_id')->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('reviewed_by_id')->nullable()->after('performed_by_id')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by_id');
            $table->json('search_terms')->nullable()->after('search_term');
            $table->json('matches')->nullable()->after('search_terms');
            $table->text('review_reason')->nullable()->after('notes');
            $table->index(['firm_id', 'result']);
        });

        $this->setResults(self::RESULTS);
    }

    public function down(): void
    {
        DB::table('conflict_checks')
            ->where('result', 'conflict_confirmed')
            ->update(['result' => 'conflict_found']);

        $this->setResults(self::PREVIOUS_RESULTS);

        Schema::table('conflict_checks', function (Blueprint $table) {
            $table->dropIndex(['firm_id', 'result']);
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropConstrainedForeignId('contact_id');
            $table->dropColumn(['reviewed_at', 'search_terms', 'matches', 'review_reason']);
        });
    }

    /**
     * @param  list<string>  $results
     */
    private function setResults(array $results): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            $list = implode("','", $results);
            DB::statement("ALTER TABLE conflict_checks MODIFY COLUMN result ENUM('{$list}') NOT NULL DEFAULT 'clear'");

            return;
        }

        if ($driver === 'pgsql') {
            $list = "'".implode("','", $results)."'";
            DB::statement('ALTER TABLE conflict_checks DROP CONSTRAINT IF EXISTS conflict_checks_result_check');
            DB::statement("ALTER TABLE conflict_checks ADD CONSTRAINT conflict_checks_result_check CHECK (result IN ({$list}))");
        }
    }
};
