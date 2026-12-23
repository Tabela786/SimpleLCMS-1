<?php

namespace App\Services\Compliance;

use App\Models\Firm;
use App\Models\HealthAlert;
use App\Services\Compliance\Checks\ClientCareUnsentCheck;
use App\Services\Compliance\Checks\ClientLedgerDebitCheck;
use App\Services\Compliance\Checks\DormantClientMoneyCheck;
use App\Services\Compliance\Checks\ImportedMatterSraCheck;
use App\Services\Compliance\Checks\KeyDateCheck;
use App\Services\Compliance\Checks\MissingAmlCheck;
use App\Services\Compliance\Checks\OverdueTaskCheck;
use App\Services\Compliance\Checks\ReconciliationOverdueCheck;
use App\Services\Compliance\Checks\UnbilledTimeCheck;
use App\Services\Compliance\Checks\UnbilledTransferCheck;
use Illuminate\Support\Carbon;

/**
 * Compares the firm's records with the fixed rules and keeps one open alert
 * per problem. A problem that has cleared is marked resolved, not deleted,
 * so the audit trail still shows that it happened.
 *
 * ID / AML checks and unsent client care letters are not run. The system
 * does not record them yet, and a check with nothing to read would only
 * raise false alarms. See HealthCheckCatalogue::forSettings().
 */
class HealthCheckScanner
{
    public function __construct(private HealthCheckSettings $settings) {}

    public function scan(Firm $firm): void
    {
        $resolved = $this->settings->resolved($firm);
        $findings = [];

        foreach ([
            ClientLedgerDebitCheck::class,
            ReconciliationOverdueCheck::class,
            DormantClientMoneyCheck::class,
            KeyDateCheck::class,
            UnbilledTransferCheck::class,
        ] as $check) {
            $findings = array_merge($findings, app($check)->find($firm, $resolved));
        }

        if ($resolved['checks']['overdue_tasks']) {
            $findings = array_merge($findings, app(OverdueTaskCheck::class)->find($firm, $resolved));
        }
        if ($resolved['checks']['unbilled_time']) {
            $findings = array_merge($findings, app(UnbilledTimeCheck::class)->find($firm, $resolved));
        }

        $findings = array_merge(
            $findings,
            app(MissingAmlCheck::class)->find($firm, $resolved),
            app(ClientCareUnsentCheck::class)->find($firm, $resolved),
            app(ImportedMatterSraCheck::class)->find($firm, $resolved),
        );

        $seen = [];
        foreach ($findings as $finding) {
            $seen[$finding->fingerprint] = true;
            $this->upsert($firm, $finding);
        }

        $watched = [
            'client_ledger_debit', 'reconciliation_overdue', 'dormant_client_money',
            'key_date', 'unbilled_client_transfer', 'overdue_tasks', 'unbilled_time',
            'missing_aml', 'client_care_unsent', 'imported_sra_conflict', 'imported_sra_authority',
        ];

        HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->whereIn('status', [HealthAlert::STATUS_OPEN, HealthAlert::STATUS_REVIEWED])
            ->whereIn('check_key', $watched)
            ->get()
            ->each(function (HealthAlert $alert) use ($seen) {
                if (isset($seen[$alert->fingerprint])) {
                    return;
                }
                $alert->forceFill([
                    'status' => HealthAlert::STATUS_RESOLVED,
                    'resolved_at' => now(),
                ])->save();
                $this->audit('health_alert_resolved', $alert);
            });
    }

    private function upsert(Firm $firm, Finding $finding): void
    {
        $alert = HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->where('fingerprint', $finding->fingerprint)
            ->first();

        $now = Carbon::now();
        $fields = [
            'check_key' => $finding->checkKey,
            'area' => $finding->area,
            'severity' => $finding->severity,
            'matter_id' => $finding->matterId,
            'title' => $finding->title,
            'reason' => $finding->reason,
            'suggested_fix' => $finding->suggestedFix,
            'amount' => $finding->amount,
            'meta' => $finding->meta,
            'last_seen_at' => $now,
        ];

        if (! $alert) {
            $alert = HealthAlert::create($fields + [
                'firm_id' => $firm->id,
                'fingerprint' => $finding->fingerprint,
                'status' => HealthAlert::STATUS_OPEN,
                'detected_at' => $now,
            ]);
            $this->audit('health_alert_opened', $alert);

            return;
        }

        $reopened = $alert->status === HealthAlert::STATUS_RESOLVED;
        $alert->fill($fields);
        if ($reopened) {
            $alert->forceFill([
                'status' => HealthAlert::STATUS_OPEN,
                'resolved_at' => null,
                'reviewed_at' => null,
                'reviewed_by' => null,
                'review_note' => null,
                'notified_at' => null,
                'detected_at' => $now,
            ]);
        }
        $alert->save();

        if ($reopened) {
            $this->audit('health_alert_reopened', $alert);
        }
    }

    private function audit(string $event, HealthAlert $alert): void
    {
        activity()
            ->performedOn($alert)
            ->withProperties([
                'check_key' => $alert->check_key,
                'matter_id' => $alert->matter_id,
                'severity' => $alert->severity,
                'amount' => $alert->amount,
            ])
            ->log($event);
    }
}
