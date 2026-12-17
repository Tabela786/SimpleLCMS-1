<?php

return [

    /*
    |--------------------------------------------------------------------------
    | How long uploaded import files are kept
    |--------------------------------------------------------------------------
    |
    | Files sit on the private disk, under a folder for that firm only.
    | The daily tidy-up deletes the file after this many days. The import
    | record (who ran it, and the counts) is kept.
    |
    */

    'retention_days' => (int) env('IMPORT_FILE_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Rows handled together
    |--------------------------------------------------------------------------
    |
    | Large spreadsheets are read in a stream and saved in batches of this
    | size so a file of tens of thousands of rows does not exhaust memory.
    |
    */

    'chunk_size' => (int) env('IMPORT_CHUNK_SIZE', 500),

    /** How many records one API call may send. */
    'max_api_records' => (int) env('IMPORT_MAX_API_RECORDS', 1000),

    /** Sample of rows shown on the screen before and after a run. */
    'preview_rows' => 20,

    /** How many problem rows to list on the screen. The count is still exact. */
    'error_list_limit' => 200,

];
