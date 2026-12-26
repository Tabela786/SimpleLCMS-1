<?php

namespace App\Services;

use App\Models\Matter;
use App\Models\User;
use App\Services\Compliance\UkDate;

class ClientUpdateRecorder
{
    public function record(Matter $matter, ?User $user, string $note): void
    {
        $summary = trim($note);
        if ($summary === '') {
            $summary = 'Client update recorded.';
        }

        $matter->forceFill([
            'last_client_update_at' => now(),
            'last_client_update_note' => mb_substr($summary, 0, 500),
            'last_client_update_by' => $user?->id,
        ])->save();

        $logger = activity()->performedOn($matter)->withProperties([
            'note' => $matter->last_client_update_note,
            'recorded_on' => UkDate::format($matter->last_client_update_at),
            'firm_id' => $matter->firm_id,
        ]);

        if ($user) {
            $logger->causedBy($user);
        }

        $logger->log('client_update_recorded');
    }
}
