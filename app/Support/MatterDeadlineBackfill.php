<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Copies the deadline staff could already see — the earliest open task
 * due date — onto the matter's own deadline column.
 *
 * Tasks are not changed. A matter that already has a deadline is left
 * alone, so running this again cannot overwrite a date staff have set.
 * Done, completed and deleted tasks are ignored, matching the old
 * "next deadline" rule (open tasks only: to do or in progress).
 */
class MatterDeadlineBackfill
{
    public static function copyFromOpenTasks(): void
    {
        DB::statement(<<<'SQL'
            UPDATE matters
            SET deadline = (
                SELECT MIN(DATE(due_date))
                FROM tasks
                WHERE tasks.matter_id = matters.id
                  AND tasks.deleted_at IS NULL
                  AND tasks.status IN ('todo', 'in_progress')
                  AND tasks.completed_at IS NULL
                  AND tasks.due_date IS NOT NULL
            )
            WHERE deadline IS NULL
        SQL);
    }
}
