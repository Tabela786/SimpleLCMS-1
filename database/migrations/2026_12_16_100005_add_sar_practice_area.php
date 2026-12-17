<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Subject access requests need their own letter template. Existing
     * matters keep their practice area; this only adds a choice.
     */
    private const ENUM_VALUES = [
        'conveyancing', 'family_law', 'litigation', 'employment', 'wills_probate',
        'corporate', 'immigration', 'criminal', 'personal_injury',
        'discrimination', 'civil_litigation', 'custom', 'sar',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();
        $enum = implode("', '", self::ENUM_VALUES);

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE matters MODIFY COLUMN practice_area ENUM('{$enum}') DEFAULT 'litigation'");
        } elseif ($driver === 'pgsql') {
            $typeExists = DB::select("SELECT 1 FROM pg_type WHERE typname = 'matters_practice_area_enum'");
            if (! empty($typeExists)) {
                DB::statement("ALTER TYPE matters_practice_area_enum ADD VALUE IF NOT EXISTS 'sar'");
            }
        }
    }

    public function down(): void
    {
        // Leaving the value in place keeps any SAR matter readable.
    }
};
