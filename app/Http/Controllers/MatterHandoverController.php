<?php

namespace App\Http\Controllers;

use App\Models\Matter;
use App\Models\MatterHandover;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MatterHandoverController extends Controller
{
    public function update(Request $request, Matter $matter, MatterHandover $handover): RedirectResponse
    {
        $this->authorize('view', $matter);
        $this->owns($matter, $handover);
        $this->editableBy($request->user(), $matter, $handover);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);

        $handover->update(['body' => $validated['body']]);

        activity()
            ->causedBy($request->user())
            ->performedOn($matter)
            ->withProperties(['handover_id' => $handover->id])
            ->log('handover_updated');

        return back()->with('success', 'Handover note saved.');
    }

    public function markRead(Request $request, Matter $matter, MatterHandover $handover): RedirectResponse
    {
        $this->authorize('view', $matter);
        $this->owns($matter, $handover);

        $user = $request->user();
        abort_unless(
            $user->isFirmAdmin() || (string) $handover->to_user_id === (string) $user->id,
            403,
            'Only the new fee earner can mark this handover as read.'
        );

        if ($request->filled('body')) {
            $this->editableBy($user, $matter, $handover);
            $validated = $request->validate(['body' => ['required', 'string', 'max:20000']]);
            $handover->body = $validated['body'];
        }

        $handover->status = 'read';
        $handover->read_at = $handover->read_at ?? now();
        $handover->save();

        activity()
            ->causedBy($user)
            ->performedOn($matter)
            ->withProperties(['handover_id' => $handover->id])
            ->log('handover_marked_read');

        return back()->with('success', 'Handover note marked as read.');
    }

    private function owns(Matter $matter, MatterHandover $handover): void
    {
        abort_unless(
            $handover->matter_id === $matter->id && $handover->firm_id === $matter->firm_id,
            404
        );
    }

    private function editableBy(User $user, Matter $matter, MatterHandover $handover): void
    {
        $matter->ensureMutableBy($user);
        abort_unless(
            $user->isFirmAdmin() || (string) $handover->to_user_id === (string) $user->id,
            403,
            'Only the new fee earner can edit this handover note.'
        );
    }
}
