<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\BulkUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BulkUploadController extends Controller
{
    public function store(Request $request, BulkUploadService $uploads): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        $payload = $request->all();
        if ($request->isJson() === false && $request->filled('payload')) {
            $decoded = json_decode((string) $request->input('payload'), true);
            if (is_array($decoded)) {
                $payload = array_merge($payload, $decoded);
            }
        }

        $dryRun = $request->boolean('dry_run');
        $file = $request->file('file') ?: $request->file('document');

        $result = $uploads->handle($user, $payload, $dryRun, $file);

        return response()->json($result);
    }
}
