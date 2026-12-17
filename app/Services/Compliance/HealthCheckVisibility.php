<?php

namespace App\Services\Compliance;

use App\Models\HealthAlert;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Who may see an alert.
 *
 * Firm admins, and the people named as partners or the COFA, see the whole
 * firm. Everyone else sees alerts on matters they are assigned to. Accounts
 * alerts are hidden from people who cannot see finances, except the partner
 * and COFA list, who see the words but not the figures (figures are removed
 * by the presenter).
 */
class HealthCheckVisibility
{
    public function __construct(private HealthCheckSettings $settings) {}

    public function visible(HealthAlert $alert, User $user): bool
    {
        if (! $user->is_active || (string) $user->firm_id !== (string) $alert->firm_id) {
            return false;
        }

        $firmWide = $user->isFirmAdmin() || $this->settings->canViewReport($user);

        // Money checks are firm-wide finance. Working on a matter does not
        // reveal the client account, reconciliation or dormant-money alerts.
        if ($alert->area === 'accounts' && ! $user->canViewFinances()) {
            return false;
        }

        if ($firmWide) {
            return true;
        }

        if ($alert->matter_id === null) {
            return $alert->area === 'accounts' && $user->canViewFinances();
        }

        $matter = $alert->relationLoaded('matter') ? $alert->matter : $alert->matter()->first();
        if (! $matter) {
            return false;
        }

        if ($user->hasPermissionTo('view_all_matters')) {
            return true;
        }

        return $matter->isAssignedTo($user);
    }

    public function openCount(User $user): int
    {
        if (! $user->is_active || ! $user->firm_id) {
            return 0;
        }

        return HealthAlert::query()
            ->where('firm_id', $user->firm_id)
            ->whereIn('status', [HealthAlert::STATUS_OPEN, HealthAlert::STATUS_REVIEWED])
            ->with(['matter.assignees'])
            ->get()
            ->filter(fn (HealthAlert $alert) => $this->visible($alert, $user) && $this->shownOnToday($alert))
            ->count();
    }

    /**
     * The Health check page opens on Today. A serious problem stays on that
     * list however old it is. Anything else is listed only when it was
     * flagged today or yesterday. The dashboard uses this same rule.
     */
    public function shownOnToday(HealthAlert $alert): bool
    {
        if ($alert->isSerious()) {
            return true;
        }

        $detected = $alert->detected_at?->copy()->timezone('Europe/London');
        if (! $detected) {
            return false;
        }

        return $detected->gte(Carbon::now('Europe/London')->startOfDay()->subDay());
    }
}
