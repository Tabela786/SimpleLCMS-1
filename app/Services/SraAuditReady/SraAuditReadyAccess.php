<?php

namespace App\Services\SraAuditReady;

use App\Models\Firm;
use App\Models\User;

/**
 * Who may open the paid SRA Audit Ready add-on.
 *
 * The existing role model has Firm Admin, Partner, COFA and Accounts.
 * There is no separate COLP role: a COLP is typically a Firm Admin or Partner.
 */
class SraAuditReadyAccess
{
    public function firmEnabled(?Firm $firm): bool
    {
        if ($firm === null) {
            return false;
        }

        return (bool) $firm->fresh()?->sra_audit_ready_enabled;
    }

    public function canOversee(User $user): bool
    {
        if (! $user->is_active || ! $user->firm_id || ! $user->firm) {
            return false;
        }

        if (! $this->firmEnabled($user->firm)) {
            return false;
        }

        return $user->isFirmAdmin()
            || $user->hasAnyRole(['partner', 'cofa', 'accounts']);
    }

    public function canSeeStageGuidance(User $user): bool
    {
        return $user->is_active
            && $user->firm_id
            && $this->firmEnabled($user->firm);
    }

    public function abortUnlessEnabled(User $user): Firm
    {
        abort_unless($user->is_active && $user->firm_id && $user->firm, 403);
        abort_unless($this->firmEnabled($user->firm), 403);

        return $user->firm;
    }

    public function abortUnlessOverseer(User $user): Firm
    {
        $firm = $this->abortUnlessEnabled($user);
        abort_unless($this->canOversee($user), 403);

        return $firm;
    }
}
