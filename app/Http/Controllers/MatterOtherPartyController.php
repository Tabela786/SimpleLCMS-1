<?php

namespace App\Http\Controllers;

use App\Models\Matter;
use App\Models\MatterOtherParty;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MatterOtherPartyController extends Controller
{
    public function __construct(private ConflictCheckController $checks) {}

    public function store(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());
        abort_unless($matter->firm_id === $request->user()->firm_id, 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(MatterOtherParty::TYPES)],
            'role' => ['required', Rule::in(MatterOtherParty::ROLES)],
            'company_number' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'conflict_check_id' => ['nullable', 'uuid'],
        ]);

        // Open files (and any file still being changed) need a fresh check
        // that covers this person. Existing matters are not blocked for
        // ordinary edits; adding someone new is the point that is.
        $check = $this->checks->assertPartyCheck(
            $request->user(),
            $matter,
            $validated['conflict_check_id'] ?? null,
            $validated['name'],
        );

        $party = $matter->otherParties()->create([
            'firm_id' => $matter->firm_id,
            'name' => $validated['name'],
            'type' => $validated['type'],
            'role' => $validated['role'],
            'company_number' => $validated['company_number'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'postcode' => $validated['postcode'] ?? null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'added_by_id' => $request->user()->id,
        ]);

        if ($check->matter_id === null) {
            $check->update(['matter_id' => $matter->id]);
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($matter)
            ->withProperties(['party' => $party->name, 'role' => $party->role, 'conflict_check_id' => $check->id])
            ->log('other_party_added');

        return back()->with('success', 'Other party added. The conflict check is kept on the matter.');
    }
}
