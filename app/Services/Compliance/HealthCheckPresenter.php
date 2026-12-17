<?php

namespace App\Services\Compliance;

use App\Models\HealthAlert;
use App\Models\User;

class HealthCheckPresenter
{
    /** @return array<string, mixed> */
    public function present(HealthAlert $alert, User $user): array
    {
        $showMoney = $user->canViewFinances() && $alert->amount !== null && $alert->amount !== '';

        return [
            'id' => $alert->id,
            'check_key' => $alert->check_key,
            'area' => $alert->area,
            'area_label' => HealthCheckCatalogue::areaLabel($alert->area),
            'severity' => $alert->severity,
            'title' => $alert->title,
            'reason' => $alert->reason,
            'suggested_fix' => $alert->suggested_fix,
            'amount_label' => $showMoney ? Money::label((string) $alert->amount) : null,
            'status' => $alert->status,
            'detected_on' => UkDate::format($alert->detected_at),
            'reviewed_on' => $alert->reviewed_at ? UkDate::format($alert->reviewed_at) : null,
            'review_note' => $alert->review_note,
            'matter' => $alert->matter ? [
                'id' => $alert->matter->id,
                'number' => $alert->matter->matter_number,
                'name' => $alert->matter->name,
            ] : null,
        ];
    }
}
