<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    /**
     * The firm-wide billing list. People working on a matter can open
     * that matter's invoices without this.
     */
    public function viewAny(User $user): bool
    {
        return (bool) ($user->is_active && $user->canViewFinances());
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if (! $user->is_active || (string) $user->firm_id !== (string) $invoice->firm_id) {
            return false;
        }

        if ($user->canViewFinances()) {
            return true;
        }

        return $invoice->matter && $user->worksOn($invoice->matter);
    }

    public function create(User $user): bool
    {
        return (bool) ($user->is_active && (
            $user->canManageFinances()
            || $user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('edit_matters')
        ));
    }

    /**
     * Finance staff can update any invoice in the firm. Everyone else can
     * edit a draft on a matter they work on. Status changes that number
     * or send the invoice are refused in the controller.
     */
    public function update(User $user, Invoice $invoice): bool
    {
        if (! $user->is_active || (string) $user->firm_id !== (string) $invoice->firm_id) {
            return false;
        }

        if ($invoice->matter && $invoice->matter->isClosed() && ! $user->isFirmAdmin()) {
            return false;
        }

        if ($user->isFirmAdmin() || $user->canManageFinances()) {
            return true;
        }

        return $invoice->status === 'draft'
            && $invoice->matter
            && $user->worksOn($invoice->matter);
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $this->update($user, $invoice);
    }
}
