<?php

namespace App\Http\Controllers;

use App\Models\Matter;
use App\Services\ClientUpdateRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MatterClientUpdateController extends Controller
{
    public function store(Request $request, Matter $matter, ClientUpdateRecorder $recorder): RedirectResponse
    {
        $this->authorize('update', $matter);

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $recorder->record(
            $matter,
            $request->user(),
            filled($data['note'] ?? null) ? (string) $data['note'] : 'Client update logged by staff.',
        );

        return back()->with('success', 'Client update recorded.');
    }
}
