<?php

namespace App\Services\Compliance;

/**
 * Which diary items count as a limitation or key date.
 *
 * Ordinary overdue tasks are a separate, optional check. A key date is the
 * matter deadline the file screen writes (title starts with "Deadline"),
 * anything titled as a limitation or key date, a calendar event of type
 * deadline, or a court hearing.
 */
class KeyDates
{
    public static function taskTitle(string $title): bool
    {
        $title = mb_strtolower(trim($title));

        return str_contains($title, 'limitation')
            || str_contains($title, 'key date')
            || str_starts_with($title, 'deadline');
    }

    /**
     * Missed hearings drop off after the warning window. A missed limitation
     * or deadline stays until the matter is closed or the date is cleared.
     */
    public static function missedStaysOpen(string $title, string $type): bool
    {
        $title = mb_strtolower($title);

        return $type === 'deadline' || str_contains($title, 'limitation') || str_starts_with(trim($title), 'deadline');
    }
}
