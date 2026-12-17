<?php

namespace App\Services\Compliance;

use App\Models\Firm;
use App\Models\User;

/**
 * Firm choices for the health check, stored on firms.settings.health_check.
 *
 * Serious checks are not in this list: they always run. An empty recipient
 * list means "the firm's admins", who stand in for the partners and the COFA
 * until the firm picks people.
 */
class HealthCheckSettings
{
    public const DORMANT_DAYS = 90;

    public const DEADLINE_WARNING_DAYS = 14;

    public const UNBILLED_TIME_DAYS = 60;

    /** SRA Accounts Rules require a reconciliation at least every five weeks. */
    public const RECONCILIATION_DAYS = 35;

    /** @return array<string, mixed> */
    public function raw(Firm $firm): array
    {
        $block = ($firm->settings ?? [])['health_check'] ?? [];

        return is_array($block) ? $block : [];
    }

    /**
     * @return array{
     *     weekly_recipient_ids: list<string>,
     *     monthly_recipient_ids: list<string>,
     *     serious_extra_recipient_ids: list<string>,
     *     thresholds: array{dormant_days: int, deadline_warning_days: int, unbilled_time_days: int},
     *     checks: array{overdue_tasks: bool, unbilled_time: bool}
     * }
     */
    public function resolved(Firm $firm): array
    {
        $raw = $this->raw($firm);
        $thresholds = is_array($raw['thresholds'] ?? null) ? $raw['thresholds'] : [];
        $checks = is_array($raw['checks'] ?? null) ? $raw['checks'] : [];

        return [
            'weekly_recipient_ids' => $this->recipientIds($firm, $raw['weekly_recipient_ids'] ?? null),
            'monthly_recipient_ids' => $this->recipientIds($firm, $raw['monthly_recipient_ids'] ?? null),
            'serious_extra_recipient_ids' => $this->onlyStaff($firm, $raw['serious_extra_recipient_ids'] ?? []),
            'thresholds' => [
                'dormant_days' => $this->clamp($thresholds['dormant_days'] ?? null, 14, 365, self::DORMANT_DAYS),
                'deadline_warning_days' => $this->clamp($thresholds['deadline_warning_days'] ?? null, 1, 90, self::DEADLINE_WARNING_DAYS),
                'unbilled_time_days' => $this->clamp($thresholds['unbilled_time_days'] ?? null, 7, 365, self::UNBILLED_TIME_DAYS),
            ],
            'checks' => [
                'overdue_tasks' => (bool) ($checks['overdue_tasks'] ?? true),
                'unbilled_time' => (bool) ($checks['unbilled_time'] ?? true),
            ],
        ];
    }

    /** @param  list<string>|mixed  $stored */
    public function recipientIds(Firm $firm, mixed $stored): array
    {
        if (is_array($stored) && $stored !== []) {
            $ids = $this->onlyStaff($firm, $stored);
            if ($ids !== []) {
                return $ids;
            }
        }

        return $this->firmAdminIds($firm);
    }

    /** @return list<string> */
    public function firmAdminIds(Firm $firm): array
    {
        return User::query()
            ->where('firm_id', $firm->id)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'firm_admin'))
            ->orderBy('full_name')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Active users of this firm only. Ids from another firm, clients, or
     * inactive staff are dropped.
     *
     * @return list<string>
     */
    public function onlyStaff(Firm $firm, mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            $ids,
            fn ($id) => is_string($id) && $id !== ''
        )));

        if ($ids === []) {
            return [];
        }

        return User::query()
            ->where('firm_id', $firm->id)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->orderBy('full_name')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Partners and the COFA, plus every firm admin. Cheap enough for the
     * shared page data: firm admins return before any extra query, and a
     * saved list is read from the firm row already in memory.
     */
    public function canViewReport(User $user): bool
    {
        if (! $user->is_active || ! $user->firm_id || ! $user->firm) {
            return false;
        }

        if (! $user->canViewFinances()) {
            return false;
        }

        if ($user->isFirmAdmin() || $user->hasAnyRole(['partner', 'cofa', 'accounts'])) {
            return true;
        }

        $stored = ($user->firm->settings ?? [])['health_check']['monthly_recipient_ids'] ?? null;
        if (! is_array($stored) || $stored === []) {
            return false;
        }

        return in_array((string) $user->id, $stored, true);
    }

    private function clamp(mixed $value, int $min, int $max, int $default): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
