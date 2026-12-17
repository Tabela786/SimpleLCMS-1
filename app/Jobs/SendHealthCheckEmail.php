<?php

namespace App\Jobs;

use App\Mail\HealthCheckMail;
use App\Models\Firm;
use App\Models\HealthAlert;
use App\Models\HealthReport;
use App\Models\User;
use App\Services\Compliance\HealthCheckPresenter;
use App\Services\Compliance\HealthCheckVisibility;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Spatie\Multitenancy\Jobs\NotTenantAware;

/**
 * Sends one health-check email to one member of staff.
 *
 * Not tenant-aware: this app scopes firms with TenantContext, not Spatie's
 * current-tenant id, and the ids in the payload are unguessable UUIDs.
 * The address is read from that staff user here. A client contact is never
 * a recipient.
 */
class SendHealthCheckEmail implements NotTenantAware, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    /**
     * @param  list<string>  $alertIds
     */
    public function __construct(
        public string $firmId,
        public string $userId,
        public string $kind,
        public array $alertIds,
        public ?string $reportId = null,
    ) {}

    public function handle(HealthCheckPresenter $presenter, HealthCheckVisibility $visibility): void
    {
        $firm = Firm::query()->find($this->firmId);
        $user = User::query()->find($this->userId);

        if (! $firm || ! $user || ! $user->is_active || (string) $user->firm_id !== (string) $firm->id) {
            return;
        }

        if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $alerts = HealthAlert::query()
            ->where('firm_id', $firm->id)
            ->whereIn('id', $this->alertIds === [] ? ['__none__'] : $this->alertIds)
            ->with(['matter.assignees'])
            ->get()
            ->filter(fn (HealthAlert $alert) => $visibility->visible($alert, $user))
            ->sortBy(fn (HealthAlert $alert) => $alert->isSerious() ? 0 : 1)
            ->values();

        if ($this->kind === 'serious' && $alerts->isEmpty()) {
            return;
        }

        $rows = $alerts->map(fn (HealthAlert $alert) => $presenter->present($alert, $user))->all();

        $report = null;
        if ($this->kind === 'monthly' && $this->reportId) {
            $saved = HealthReport::query()->where('firm_id', $firm->id)->find($this->reportId);
            if ($saved) {
                $report = [
                    'period_start' => $saved->period_start->toDateString(),
                    'period_end' => $saved->period_end->toDateString(),
                    'period_label' => $saved->period_start->format('d.m.Y').' to '.$saved->period_end->format('d.m.Y'),
                    'scores' => $saved->scores,
                    'top_fixes' => $saved->top_fixes,
                    'open_count' => $saved->open_count,
                    'serious_count' => $saved->serious_count,
                ];
            }
        }

        Mail::to($user->email)->send(new HealthCheckMail($firm, $user, $this->kind, $rows, $report));
    }
}
