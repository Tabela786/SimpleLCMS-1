<?php

namespace App\Services\Compliance;

use App\Jobs\SendHealthCheckEmail;
use App\Models\Firm;
use App\Models\HealthAlert;
use App\Models\HealthMailLog;
use App\Models\HealthReport;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Queues health-check mail to the firm's own staff and nobody else.
 * Addresses are taken from the user record inside the job, never from a
 * client contact and never from a typed-in address.
 */
class HealthCheckMailer
{
    public function __construct(
        private HealthCheckSettings $settings,
        private HealthCheckVisibility $visibility,
    ) {}

    public function queueSerious(Firm $firm): void
    {
        $alerts = HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->where('severity', HealthAlert::SEVERITY_SERIOUS)
            ->where('status', HealthAlert::STATUS_OPEN)
            ->whereNull('notified_at')
            ->with(['matter.assignees'])
            ->get();

        if ($alerts->isEmpty()) {
            return;
        }

        $resolved = $this->settings->resolved($firm);
        $ids = array_merge(
            $this->settings->firmAdminIds($firm),
            $resolved['monthly_recipient_ids'],
            $resolved['serious_extra_recipient_ids'],
        );

        foreach ($alerts as $alert) {
            if ($alert->area === 'accounts' || ! $alert->matter) {
                continue;
            }
            if ($alert->matter->responsible_user_id) {
                $ids[] = (string) $alert->matter->responsible_user_id;
            }
            foreach ($alert->matter->assignees as $assignee) {
                $ids[] = (string) $assignee->id;
            }
        }

        $sent = $this->dispatch($firm, $this->settings->onlyStaff($firm, $ids), 'serious', $alerts->pluck('id')->all(), null);

        if ($sent !== []) {
            HealthAlert::query()
                ->where('firm_id', $firm->id)
                ->whereIn('id', $sent)
                ->whereNull('notified_at')
                ->update(['notified_at' => now()]);
        }
    }

    public function queueWeekly(Firm $firm): void
    {
        $monday = Carbon::now('Europe/London')->startOfWeek(Carbon::MONDAY)->toDateString();
        $alerts = HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->whereIn('status', [HealthAlert::STATUS_OPEN, HealthAlert::STATUS_REVIEWED])
            ->pluck('id')
            ->all();

        $this->dispatch($firm, $this->settings->resolved($firm)['weekly_recipient_ids'], 'weekly', $alerts, null, $monday);
    }

    public function queueMonthly(Firm $firm, HealthReport $report): void
    {
        if ($report->emailed_at) {
            return;
        }

        $this->dispatch(
            $firm,
            $this->settings->resolved($firm)['monthly_recipient_ids'],
            'monthly',
            [],
            $report->id,
            $report->period_start->toDateString(),
        );

        $report->forceFill(['emailed_at' => now()])->save();
    }

    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $alertIds
     * @return list<string> alert ids that were included in at least one email
     */
    private function dispatch(Firm $firm, array $userIds, string $kind, array $alertIds, ?string $reportId, ?string $periodKey = null): array
    {
        $covered = [];
        $periodKey ??= $kind.'-'.now()->timezone('Europe/London')->format('Y-m-d-His');

        $users = User::query()
            ->where('firm_id', $firm->id)
            ->where('is_active', true)
            ->whereIn('id', $userIds)
            ->get();

        foreach ($users as $user) {
            if ($kind !== 'serious') {
                $already = HealthMailLog::query()
                    ->where('firm_id', $firm->id)
                    ->where('user_id', $user->id)
                    ->where('kind', $kind)
                    ->where('period_key', $periodKey)
                    ->exists();
                if ($already) {
                    continue;
                }
            }

            $visibleIds = $alertIds === []
                ? []
                : HealthAlert::query()
                    ->where('firm_id', $firm->id)
                    ->whereIn('id', $alertIds)
                    ->with(['matter.assignees'])
                    ->get()
                    ->filter(fn (HealthAlert $alert) => $this->visibility->visible($alert, $user))
                    ->pluck('id')
                    ->all();

            if ($kind === 'serious' && $visibleIds === []) {
                continue;
            }

            if ($kind !== 'serious') {
                HealthMailLog::create([
                    'firm_id' => $firm->id,
                    'user_id' => $user->id,
                    'kind' => $kind,
                    'period_key' => $periodKey,
                    'sent_at' => now(),
                ]);
            }

            SendHealthCheckEmail::dispatch($firm->id, $user->id, $kind, $visibleIds, $reportId);

            activity()
                ->causedBy($user)
                ->performedOn($firm)
                ->withProperties([
                    'kind' => $kind,
                    'recipient_id' => $user->id,
                    'alert_count' => count($visibleIds),
                ])
                ->log('health_email_queued');

            $covered = array_merge($covered, $visibleIds);
        }

        return array_values(array_unique($covered));
    }
}
