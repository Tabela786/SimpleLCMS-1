<?php

namespace App\Policies;

use App\Models\Matter;
use App\Models\User;

class MatterPolicy
{
    /**
     * Everyone working in the firm can open every matter of that firm.
     * Money is a separate check (User::canSeeMatterMoney). Another firm is
     * refused here and also by the tenant scope (404). Closed files stay
     * read-only for everyone except a firm admin.
     */
    public function viewAny(User $user): bool
    {
        return (bool) ($user->is_active && ($user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('view_all_matters')
            || $user->canViewFinances()));
    }

    public function view(User $user, Matter $matter): bool
    {
        if (! $user->is_active || (string) $matter->firm_id !== (string) $user->firm_id) {
            return false;
        }

        return $user->hasRole('firm_admin')
            || $user->canViewFinances()
            || $user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('view_all_matters');
    }

    public function create(User $user): bool
    {
        return (bool) ($user->is_active && $user->hasPermissionTo('create_matters'));
    }

    public function update(User $user, Matter $matter): bool
    {
        if (! $user->is_active || $matter->firm_id !== $user->firm_id) {
            return false;
        }
        if ($user->hasRole('firm_admin')) {
            return true;
        }

        // Closed files stay read-only except for a firm admin.
        // Assignment is not required: any colleague with edit rights can
        // work on any open file in the firm.
        return ! $matter->isClosed() && (
            $user->hasPermissionTo('edit_matters')
            || $user->hasPermissionTo('manage_matters')
            || $user->hasPermissionTo('edit_all_matters')
        );
    }

    public function delete(User $user, Matter $matter): bool
    {
        if (! $user->is_active || $matter->firm_id !== $user->firm_id) {
            return false;
        }
        if ($user->hasRole('firm_admin')) {
            return true;
        }

        return ! $matter->isClosed() && (
            $user->hasPermissionTo('delete_matters')
            || $user->hasPermissionTo('delete_all_matters')
        );
    }

    /**
     * File reviews. Firm admins hold manage_supervision; a partner is given
     * the same permission without becoming a firm admin. Assignment is not
     * required: supervision is of the firm's files, not only one's own.
     */
    public function supervise(User $user, Matter $matter): bool
    {
        if (! $user->is_active || ! $user->firm_id || $matter->firm_id !== $user->firm_id) {
            return false;
        }

        return $user->isFirmAdmin() || $user->hasPermissionTo('manage_supervision');
    }
}
