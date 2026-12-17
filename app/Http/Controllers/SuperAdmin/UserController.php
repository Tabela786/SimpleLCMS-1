<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Firm;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /**
     * Roles the platform console may see and manage. Firm end-users
     * (solicitors, secretaries, …) are managed by their own firm admins —
     * listing them here would expose every firm's staff directory to
     * platform operators. Fellow super_admins stay visible so platform
     * ownership remains auditable.
     */
    private const MANAGEABLE_ROLES = ['firm_admin', 'super_admin'];

    public function index(Request $request): Response
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);

        $query = User::role(self::MANAGEABLE_ROLES)
            ->with('firm')
            ->orderBy('created_at', 'desc');

        if ($request->filled('firm_id')) {
            $query->where('firm_id', $request->firm_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        $users = $query->paginate(25)->withQueryString();
        $firms = Firm::orderBy('name')->get(['id', 'name']);

        return Inertia::render('SuperAdmin/Users/Index', [
            'users' => $users,
            'firms' => $firms,
            'filters' => $request->only(['firm_id', 'search', 'role']),
        ]);
    }

    /**
     * Filtering the list alone would be theater — direct URLs must fail
     * closed too, without confirming the account exists.
     */
    private function ensureManageable(User $user): void
    {
        abort_unless($user->hasAnyRole(self::MANAGEABLE_ROLES), 404);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $this->ensureManageable($user);

        $validated = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            // Console manages platform/firm-admin accounts only: firm roles
            // (lawyer, customs) are assigned from the firm itself. Besides
            // matching the console's purpose, this keeps name-based attach
            // unambiguous -- MANAGEABLE_ROLES rows are unique platform-wide,
            // while firm role names repeat per firm.
            'role' => ['sometimes', 'string', Rule::in(self::MANAGEABLE_ROLES)],
            'is_active' => ['sometimes', 'boolean'],
            'firm_id' => ['sometimes', 'nullable', 'string', 'exists:firms,id'],
        ]);

        $user->update($validated);

        if (isset($validated['role'])) {
            // Nobody may strip their own top-level role -- that would lock
            // them out of the console with no way back.
            abort_if($user->id === $request->user()->id
                && ! $request->user()->hasRole($validated['role']), 403,
                'You cannot change your own role.');
            $user->syncRoles([$validated['role']]);
        }

        activity()->causedBy($request->user())->performedOn($user)->log('user_updated_by_superadmin');

        return back()->with('success', "User '{$user->full_name}' updated.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $this->ensureManageable($user);

        if ($user->id === $request->user()->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $userName = $user->full_name;
        $user->delete();

        activity()->causedBy($request->user())->log('user_deleted_by_superadmin');

        return back()->with('success', "User '{$userName}' deleted.");
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $this->ensureManageable($user);

        // Never mint a plaintext password and echo it back -- a flash message
        // travels through the session into the page payload and any log or APM
        // that captures response bodies. Send a signed, expiring link instead.
        $status = Password::sendResetLink(['email' => $user->email]);

        activity()->causedBy($request->user())->performedOn($user)->log('password_reset_link_sent_by_superadmin');

        if ($status !== Password::RESET_LINK_SENT) {
            return back()->with('error', "Could not send a reset link to {$user->email}.");
        }

        return back()->with('success', "A password reset link has been emailed to {$user->email}.");
    }

    /**
     * Lost phone and lost recovery codes for a firm admin. Firm admins reset
     * their own staff; only the platform super admin may reset a firm admin.
     * The firm admin sets two-step login up again at the next sign-in.
     */
    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $this->ensureManageable($user);

        $actor = $request->user();

        abort_if($user->id === $actor->id, 403, 'You cannot reset your own two-step login here.');
        abort_unless(
            $user->hasRole('firm_admin'),
            403,
            'Only a firm admin can have two-step login reset from the platform console.'
        );

        $had2fa = (bool) $user->totp_enabled;

        $user->forceFill([
            'totp_enabled' => false,
            'totp_secret' => null,
            'totp_recovery_codes' => null,
            'totp_last_timestamp' => null,
            'totp_failed_count' => 0,
            'locked_until' => null,
        ])->save();

        activity()->causedBy($actor)->performedOn($user)
            ->withProperties([
                'ip' => $request->ip(),
                'had_2fa' => $had2fa,
                'firm_id' => $user->firm_id,
            ])
            ->log('totp_reset_by_superadmin');

        return back()->with('success', "Two-step login has been reset for {$user->full_name}. They will set it up again at their next sign-in.");
    }
}
