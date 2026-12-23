<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClientUpdateIntervalController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->firm_id && $user->firm, 403);
        abort_unless($user->isFirmAdmin() || $user->hasRole('partner'), 403);

        $data = $request->validate([
            'client_update_interval_days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $firm = $user->firm;
        $firm->forceFill([
            'client_update_interval_days' => $data['client_update_interval_days'],
        ])->save();

        activity()
            ->causedBy($user)
            ->performedOn($firm)
            ->withProperties(['client_update_interval_days' => $data['client_update_interval_days']])
            ->log('client_update_interval_updated');

        return back()->with('success', 'Client update interval saved. This is firm practice.');
    }
}
