<?php

use App\Http\Controllers\Api\V1\BulkUploadController;
use App\Http\Controllers\Api\V1\ImportController;
use Illuminate\Support\Facades\Route;

/*
| Import API. Tokens are created in Settings → API guide, can only import,
| and always write into the firm of the person who created the token.
*/
Route::middleware(['auth:sanctum', 'set.tenant', 'throttle:import-api'])
    ->prefix('v1/import')
    ->group(function () {
        Route::post('{type}', [ImportController::class, 'store'])
            ->whereIn('type', ['contacts', 'matters', 'tasks', 'time-entries', 'opening-balances']);
    });

Route::middleware(['firm.api', 'throttle:import-api'])
    ->prefix('v1')
    ->group(function () {
        Route::post('bulk-upload', [BulkUploadController::class, 'store']);
    });
