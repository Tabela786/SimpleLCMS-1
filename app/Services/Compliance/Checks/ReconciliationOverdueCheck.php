<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Models\Matter;
use App\Services\Compliance\Finding;
use App\Services\Compliance\ReconciliationSignOff;
use App\Services\Compliance\UkDate;
use Illuminate\Support\Carbon;

class ReconciliationOverdueCheck implements Check
{
    public function __construct(private ReconciliationSignOff $signOff) {}

    public function find(Firm $firm, array $settings): array
    {
        if (! Matter::withTrashed()->where('firm_id', $firm->id)->exists()) {
            return [];
        }

        $dates = $this->signOff->dates($firm->id);
        $today = Carbon::now('Europe/London');
        $effective = $dates['uses_sign_off'] ? $dates['signed_off_at'] : $dates['recorded_at'];

        if (! $this->signOff->isOverdue($effective, $today)) {
            return [];
        }

        return [new Finding(
            checkKey: 'reconciliation_overdue',
            area: 'accounts',
            severity: 'serious',
            fingerprint: 'reconciliation_overdue',
            matterId: null,
            title: 'Client account reconciliation is overdue',
            reason: $this->reason($dates),
            suggestedFix: 'Reconcile the client account and have the COFA or a manager sign it off. The SRA requires this at least every five weeks.',
        )];
    }

    /**
     * @param  array{uses_sign_off: bool, signed_off_at: ?Carbon, recorded_at: ?Carbon}  $dates
     */
    private function reason(array $dates): string
    {
        if ($dates['uses_sign_off']) {
            if ($dates['signed_off_at']) {
                return 'The last client account reconciliation was signed off on '.UkDate::format($dates['signed_off_at']).', which is more than five weeks ago.';
            }
            if ($dates['recorded_at']) {
                return 'No client account reconciliation has been signed off. The last one was recorded on '.UkDate::format($dates['recorded_at']).', which is not a sign-off, and the SRA requires a sign-off at least every five weeks.';
            }

            return 'No client account reconciliation has been signed off. The SRA requires a sign-off at least every five weeks.';
        }

        if ($dates['recorded_at']) {
            return 'The last client account reconciliation was recorded on '.UkDate::format($dates['recorded_at']).', which is more than five weeks ago.';
        }

        return 'No client account reconciliation has been recorded. The SRA requires one at least every five weeks.';
    }
}
