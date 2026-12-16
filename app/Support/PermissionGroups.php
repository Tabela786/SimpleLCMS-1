<?php

namespace App\Support;

/**
 * Groups permission names for the Roles screen. Most names are
 * verb_thing ("view_matters" → matters). conflicts.clear is the
 * exception: partners use it to clear a possible conflict.
 */
class PermissionGroups
{
    public static function entity(string $name): string
    {
        if ($name === 'conflicts.clear') {
            return 'conflicts';
        }

        $parts = explode('_', $name, 2);

        return $parts[1] ?? 'other';
    }
}
