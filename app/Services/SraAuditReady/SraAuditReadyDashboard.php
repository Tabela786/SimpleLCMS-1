<?php

namespace App\Services\SraAuditReady;

use App\Models\BankReconciliation;
use App\Models\ComplianceRegisterEntry;
use App\Models\Firm;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Models\User;
use App\Services\Compliance\HealthCheckSettings;
use App\Services\Compliance\Money;
use App\Services\Compliance\ReconciliationSignOff;
use App\Services\Compliance\UkDate;
use App\Services\SraMatterReadiness;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Live Green / Amber / Red checklist for the SRA Audit Ready add-on.
 */
class SraAuditReadyDashboard
{
    public const FILE_REVIEW_OVERDUE_DAYS = 90;

    public const RECONCILIATION_AMBER_FROM_DAYS = 28;

    public function __construct(
        private ReconciliationSignOff $signOff,
        private SraMatterReadiness $sra,
        private SraAuditReadyAccess $access,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Firm $firm): array
    {
        $today = Carbon::now('Europe/London')->startOfDay();
        $items = [
            $this->reconciliationItem($firm, $today),
            $this->residualItem($firm),
            $this->overdrawnItem($firm),
            $this->conflictItem($firm),
            $this->amlItem($firm),
            $this->lettersItem($firm),
            $this->fileReviewItem($firm, $today),
            $this->registerItem($firm, 'breach', 'Breaches register', SraRuleCatalogue::breaches(), 'Record, investigate and sign off each breach. Correct Accounts Rules breaches promptly upon discovery.'),
            $this->registerItem($firm, 'complaint', 'Complaints register', SraRuleCatalogue::complaints(), 'Record each complaint, keep the client informed, and sign the complaint off when it is closed.'),
            $this->registerItem($firm, 'undertaking', 'Undertakings register', SraRuleCatalogue::undertakings(), 'Record each undertaking, diarise the due date, and sign it off when it has been performed.'),
            $this->importedItem($firm),
            $this->clientUpdateItem($firm, $today),
        ];

        $overall = 'green';
        foreach ($items as $item) {
            if ($item['status'] === 'red') {
                $overall = 'red';
                break;
            }
            if ($item['status'] === 'amber') {
                $overall = 'amber';
            }
        }

        $alerts = [];
        foreach ($items as $item) {
            if ($item['status'] === 'red' || ($item['key'] === 'reconciliations' && $item['status'] !== 'green')) {
                $alerts[] = [
                    'key' => $item['key'],
                    'status' => $item['status'],
                    'title' => $item['title'],
                    'detail' => $item['summary'],
                ];
            }
        }

        return [
            'overall' => $overall,
            'overall_label' => match ($overall) {
                'red' => 'Red — action needed',
                'amber' => 'Amber — approaching a deadline or incomplete items',
                default => 'Green — no live red or amber items',
            },
            'generated_on' => UkDate::format($today),
            'items' => $items,
            'alerts' => $alerts,
            'honest_note' => SraRuleCatalogue::HONEST_NOTE,
            'register_totals' => [
                'breach' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'breach')->count(),
                'complaint' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'complaint')->count(),
                'undertaking' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'undertaking')->count(),
            ],
        ];
    }

    /**
     * @return array{show: bool, status: string, message: string, href: string}|null
     */
    public function alertFor(?User $user): ?array
    {
        if (! $user || ! $this->access->canOversee($user) || ! $user->firm) {
            return null;
        }

        $dashboard = $this->build($user->firm);
        if ($dashboard['alerts'] === []) {
            return null;
        }

        $red = collect($dashboard['alerts'])->contains(fn (array $alert) => $alert['status'] === 'red');

        return [
            'show' => true,
            'status' => $red ? 'red' : 'amber',
            'message' => $red
                ? 'SRA Audit Ready has red items that need attention from the COFA, COLP or a partner.'
                : 'A five-weekly client account reconciliation is approaching or needs sign-off.',
            'href' => '/compliance/sra-audit-ready',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reconciliationItem(Firm $firm, Carbon $today): array
    {
        $dates = $this->signOff->dates($firm->id);
        $effective = $dates['uses_sign_off'] ? $dates['signed_off_at'] : $dates['recorded_at'];
        $days = $effective ? $effective->copy()->timezone('Europe/London')->startOfDay()->diffInDays($today) : null;
        $unsigned = BankReconciliation::where('firm_id', $firm->id)
            ->where(function ($query) {
                $query->whereNull('signed_off_at')->orWhere('workflow_status', '!=', 'signed_off');
            })
            ->orderByDesc('reconciliation_date')
            ->get();

        $status = 'green';
        $summary = 'A signed-off client account reconciliation is within the five-week period.';
        if ($effective === null || $this->signOff->isOverdue($effective, $today)) {
            $status = 'red';
            $summary = $effective
                ? 'The last signed-off reconciliation was on '.UkDate::format($effective).', which is more than 35 days ago.'
                : 'No signed-off client account reconciliation is on record. Rule 8.3 requires one at least every five weeks.';
        } elseif ($days !== null && $days >= self::RECONCILIATION_AMBER_FROM_DAYS) {
            $status = 'amber';
            $summary = 'The last signed-off reconciliation was on '.UkDate::format($effective).' ('.$days.' days ago). The five-week deadline is approaching.';
        }

        if ($unsigned->isNotEmpty() && $status === 'green') {
            $status = 'amber';
            $summary = 'A reconciliation is recorded but still needs COFA or manager sign-off.';
        } elseif ($unsigned->isNotEmpty() && $status !== 'red') {
            $status = 'red';
            $summary .= ' A reconciliation is also waiting for COFA or manager sign-off.';
        }

        $records = $unsigned->take(8)->map(fn (BankReconciliation $row) => [
            'id' => $row->id,
            'label' => 'Reconciliation '.UkDate::format($row->reconciliation_date).' awaiting sign-off',
            'href' => '/ledger/reconciliations/'.$row->id,
        ])->values()->all();

        if ($records === []) {
            $records[] = [
                'id' => 'reconciliations',
                'label' => 'Open client account reconciliations',
                'href' => '/ledger/reconciliations',
            ];
        }

        $rule = SraRuleCatalogue::reconciliation();

        return $this->item(
            'reconciliations',
            'Five-weekly client account reconciliations',
            $status,
            ($status === 'green' ? 0 : max(1, $unsigned->count())),
            $summary,
            'Prepare the three-way reconciliation and have the COFA or a manager sign it off. Rule 8.3 requires this at least every five weeks.',
            $rule,
            $records,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function residualItem(Firm $firm): array
    {
        $balances = $this->clientBalances($firm->id);
        $quietAfter = Carbon::now('Europe/London')->startOfDay()->subDays(HealthCheckSettings::DORMANT_DAYS);
        $records = [];

        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->whereIn('id', array_keys($balances))
            ->get();

        foreach ($matters as $matter) {
            $balance = $balances[$matter->id] ?? '0.00';
            if (bccomp($balance, '0', 2) <= 0) {
                continue;
            }
            $closed = $matter->trashed() || $matter->isClosed();
            $dormant = ! $closed && $matter->updated_at && $matter->updated_at->lt($quietAfter);
            if (! $closed && ! $dormant) {
                continue;
            }
            $records[] = [
                'id' => $matter->id,
                'label' => $matter->matter_number.' — residual '.Money::label($balance).($closed ? ' on a closed matter' : ' on a dormant matter'),
                'href' => '/matters/'.$matter->id,
            ];
        }

        $count = count($records);
        $rule = SraRuleCatalogue::residualBalances();

        return $this->item(
            'residual_balances',
            'Residual client balances',
            $count > 0 ? 'red' : 'green',
            $count,
            $count > 0
                ? $count.' closed or dormant '.($count === 1 ? 'matter still holds' : 'matters still hold').' client money.'
                : 'No closed or dormant matter is holding residual client money.',
            'Return client money promptly when there is no longer a proper reason to hold it, or follow the residual-balance process.',
            $rule,
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function overdrawnItem(Firm $firm): array
    {
        $balances = $this->clientBalances($firm->id);
        $records = [];
        $matters = Matter::withTrashed()->where('firm_id', $firm->id)->whereIn('id', array_keys($balances))->get()->keyBy('id');

        foreach ($balances as $matterId => $balance) {
            if (bccomp($balance, '0', 2) >= 0) {
                continue;
            }
            $matter = $matters->get($matterId);
            if (! $matter) {
                continue;
            }
            $records[] = [
                'id' => $matter->id,
                'label' => $matter->matter_number.' — '.Money::label($balance),
                'href' => '/ledger/matters/'.$matter->id,
            ];
        }

        $count = count($records);
        $rule = SraRuleCatalogue::overdrawnLedgers();

        return $this->item(
            'overdrawn_ledgers',
            'Overdrawn client ledgers',
            $count > 0 ? 'red' : 'green',
            $count,
            $count > 0
                ? $count.' client '.($count === 1 ? 'ledger is' : 'ledgers are').' overdrawn.'
                : 'No client ledger is overdrawn.',
            'Do not withdraw client money unless sufficient funds are held for that client. Put any shortfall right immediately.',
            $rule,
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function conflictItem(Firm $firm): array
    {
        $records = [];
        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->with('contacts')
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use (&$records) {
                $ready = $this->sra->forMatter($matter);
                if ($ready['conflict_recorded']) {
                    return;
                }
                $records[] = [
                    'id' => $matter->id,
                    'label' => $matter->matter_number.' — '.$matter->name.($matter->imported_via ? ' (imported)' : ''),
                    'href' => '/matters/'.$matter->id,
                ];
            });

        $count = count($records);

        return $this->item(
            'conflict_checks',
            'Conflict checks',
            $count > 0 ? 'red' : 'green',
            $count,
            $count > 0
                ? $count.' open '.($count === 1 ? 'matter has' : 'matters have').' no conflict check recorded.'
                : 'Every open matter has a conflict check on the file.',
            'Run a conflict check before acting, including on matters brought in by bulk upload or ZIP import.',
            SraRuleCatalogue::conflicts(),
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function amlItem(Firm $firm): array
    {
        $records = [];
        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->with('contacts')
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use (&$records) {
                $ready = $this->sra->forMatter($matter);
                if ($ready['aml_recorded']) {
                    return;
                }
                $records[] = [
                    'id' => $matter->id,
                    'label' => $matter->matter_number.' — '.$matter->name.($matter->imported_via ? ' (imported)' : ''),
                    'href' => '/matters/'.$matter->id,
                ];
            });

        $count = count($records);

        return $this->item(
            'aml_cdd',
            'AML / Client ID and CDD checks',
            $count > 0 ? 'red' : 'green',
            $count,
            $count > 0
                ? $count.' open '.($count === 1 ? 'matter is' : 'matters are').' missing a recorded ID / AML check.'
                : 'Every open matter has an ID / AML check recorded for the client.',
            'Complete customer due diligence and record the ID / AML check on the client before the matter proceeds.',
            SraRuleCatalogue::aml(),
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function lettersItem(Firm $firm): array
    {
        $records = [];
        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->with('contacts')
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use (&$records) {
                $ready = $this->sra->forMatter($matter);
                $missing = [];
                if (! $ready['client_care_prepared']) {
                    $missing[] = 'Client Care Letter';
                }
                if (! $ready['authority_prepared']) {
                    $missing[] = 'Letter of Authority';
                }
                if ($missing === []) {
                    return;
                }
                $records[] = [
                    'id' => $matter->id,
                    'label' => $matter->matter_number.' — missing '.implode(' and ', $missing).($matter->imported_via ? ' (imported)' : ''),
                    'href' => '/matters/'.$matter->id,
                ];
            });

        $count = count($records);

        return $this->item(
            'engagement_letters',
            'Client Care Letter and Letter of Authority',
            $count > 0 ? 'amber' : 'green',
            $count,
            $count > 0
                ? $count.' open '.($count === 1 ? 'matter is' : 'matters are').' missing a sent Client Care Letter or Letter of Authority.'
                : 'Every open matter has a Client Care Letter and Letter of Authority that staff have sent.',
            'Prepare the letters, review them, and click Send. Nothing is emailed automatically.',
            SraRuleCatalogue::clientCare(),
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fileReviewItem(Firm $firm, Carbon $today): array
    {
        $cutoff = $today->copy()->subDays(self::FILE_REVIEW_OVERDUE_DAYS);
        $records = [];
        $hasMissing = false;
        $hasOverdue = false;

        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->with(['fileReviews' => fn ($q) => $q->orderByDesc('reviewed_on')])
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use ($cutoff, &$records, &$hasMissing, &$hasOverdue) {
                $latest = $matter->fileReviews->first();
                if (! $latest) {
                    $hasMissing = true;
                    $records[] = [
                        'id' => $matter->id,
                        'label' => $matter->matter_number.' — no file review recorded',
                        'href' => '/matters/'.$matter->id,
                    ];

                    return;
                }
                if ($latest->reviewed_on && $latest->reviewed_on->lt($cutoff)) {
                    $hasOverdue = true;
                    $records[] = [
                        'id' => $matter->id,
                        'label' => $matter->matter_number.' — last review '.UkDate::format($latest->reviewed_on),
                        'href' => '/matters/'.$matter->id,
                    ];
                }
            });

        $count = count($records);
        $status = $hasMissing ? 'red' : ($hasOverdue ? 'amber' : 'green');

        return $this->item(
            'file_reviews',
            'File and supervision reviews',
            $status,
            $count,
            $count > 0
                ? $count.' open '.($count === 1 ? 'matter needs' : 'matters need').' a file or supervision review.'
                : 'Every open matter has a current file review.',
            'Record a supervision review on each open matter. Paragraph 4.4 requires an effective system for supervising clients\' matters. This screen treats a review older than 90 days as overdue firm practice, not as an SRA day-count.',
            SraRuleCatalogue::fileReviews(),
            array_slice($records, 0, 12),
        );
    }

    /**
     * @param  array{citation: string, url: string, extra_url: string|null}  $rule
     * @return array<string, mixed>
     */
    private function registerItem(Firm $firm, string $type, string $title, array $rule, string $tip): array
    {
        $open = ComplianceRegisterEntry::where('firm_id', $firm->id)
            ->where('type', $type)
            ->whereIn('status', ['open', 'in_progress'])
            ->orderBy('occurred_on')
            ->get();

        $overdue = $open->filter(function (ComplianceRegisterEntry $entry) {
            return $entry->due_on && $entry->due_on->lt(Carbon::now('Europe/London')->startOfDay());
        });

        $status = $overdue->isNotEmpty() ? 'red' : ($open->isNotEmpty() ? 'amber' : 'green');
        $records = $open->take(12)->map(fn (ComplianceRegisterEntry $entry) => [
            'id' => $entry->id,
            'label' => $entry->title.' — '.UkDate::format($entry->occurred_on),
            'href' => '/compliance/registers?type='.$type,
        ])->values()->all();

        return $this->item(
            $type.'_register',
            $title,
            $status,
            $open->count(),
            $open->isEmpty()
                ? 'No open '.$type.' entries.'
                : $open->count().' open '.$type.($open->count() === 1 ? '' : 's').($overdue->isNotEmpty() ? ', including overdue items' : '').'.',
            $tip,
            $rule,
            $records !== [] ? $records : [[
                'id' => $type,
                'label' => 'Open the '.$title,
                'href' => '/compliance/registers?type='.$type,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function clientUpdateItem(Firm $firm, Carbon $today): array
    {
        $interval = $firm->clientUpdateIntervalDays();
        $redAfter = $interval + 14;
        $records = [];
        $hasRed = false;
        $hasAmber = false;

        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use ($today, $interval, $redAfter, &$records, &$hasRed, &$hasAmber) {
                $status = $this->clientUpdateStatus($matter, $today, $interval, $redAfter);
                if ($status === 'green') {
                    return;
                }
                if ($status === 'red') {
                    $hasRed = true;
                } else {
                    $hasAmber = true;
                }
                $when = $matter->last_client_update_at
                    ? UkDate::format($matter->last_client_update_at)
                    : 'not yet recorded';
                $records[] = [
                    'id' => $matter->id,
                    'label' => $matter->matter_number.' — last client update '.$when,
                    'href' => '/matters/'.$matter->id,
                ];
            });

        $count = count($records);
        $status = $hasRed ? 'red' : ($hasAmber ? 'amber' : 'green');

        return $this->item(
            'client_updates',
            'Regular client updates',
            $status,
            $count,
            $count > 0
                ? $count.' open '.($count === 1 ? 'matter needs' : 'matters need').' a client update. Firm practice is every '.$interval.' days; more than '.$redAfter.' days is treated as red.'
                : 'Every open matter has a client update within the firm’s '.$interval.'-day practice.',
            'Log a client update on the matter, or send a letter or invoice. Staff always click Send. The '.$interval.'-day / '.$redAfter.'-day thresholds are firm practice, not an SRA day-count.',
            SraRuleCatalogue::clientUpdates(),
            array_slice($records, 0, 12),
        );
    }

    public function clientUpdateStatus(Matter $matter, Carbon $today, int $interval, int $redAfter): string
    {
        if (! $matter->last_client_update_at) {
            return 'red';
        }

        $days = $matter->last_client_update_at->copy()->timezone('Europe/London')->startOfDay()->diffInDays($today);
        if ($days > $redAfter) {
            return 'red';
        }
        if ($days > $interval) {
            return 'amber';
        }

        return 'green';
    }

    /**
     * @return array<string, mixed>
     */
    private function importedItem(Firm $firm): array
    {
        $records = [];
        Matter::query()
            ->where('firm_id', $firm->id)
            ->open()
            ->whereNotNull('imported_via')
            ->with('contacts')
            ->orderBy('matter_number')
            ->each(function (Matter $matter) use (&$records) {
                $ready = $this->sra->forMatter($matter);
                if ($ready['missing'] === []) {
                    return;
                }
                $source = $matter->imported_via === 'zip_import' ? 'ZIP import' : 'bulk upload';
                $labels = collect($ready['missing'])->pluck('label')->implode(', ');
                $records[] = [
                    'id' => $matter->id,
                    'label' => $matter->matter_number.' — '.$source.' — missing '.$labels,
                    'href' => '/matters/'.$matter->id,
                ];
            });

        $count = count($records);

        return $this->item(
            'imported_matters',
            'Bulk-imported matters',
            $count > 0 ? 'red' : 'green',
            $count,
            $count > 0
                ? $count.' imported open '.($count === 1 ? 'matter still has' : 'matters still have').' missing SRA file-opening items.'
                : 'No imported open matter is missing conflict, AML, Client Care Letter or Letter of Authority items.',
            'Open each imported matter and complete the missing conflict check, ID / AML check, Client Care Letter and Letter of Authority. Staff still click Send.',
            SraRuleCatalogue::conflicts(),
            array_slice($records, 0, 12),
        );
    }

    /**
     * @return array<string, string>
     */
    public function clientBalances(string $firmId): array
    {
        $rows = LedgerPosting::query()
            ->where('firm_id', $firmId)
            ->where('account_type', 'matter_client')
            ->groupBy('matter_id')
            ->selectRaw("matter_id, SUM(CASE WHEN entry_type = 'credit' THEN amount ELSE -amount END) as balance")
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $balances[$row->matter_id] = Money::of($row->balance);
        }

        return $balances;
    }

    /**
     * @param  array{citation: string, url: string, extra_url: string|null}  $rule
     * @param  list<array{id: string, label: string, href: string}>  $records
     * @return array<string, mixed>
     */
    private function item(
        string $key,
        string $title,
        string $status,
        int $count,
        string $summary,
        string $tip,
        array $rule,
        array $records,
    ): array {
        return [
            'key' => $key,
            'title' => $title,
            'status' => $status,
            'count' => $count,
            'summary' => $summary,
            'tip' => $tip,
            'citation' => $rule['citation'],
            'rule_url' => $rule['url'],
            'extra_url' => $rule['extra_url'],
            'records' => $records,
        ];
    }

    /**
     * Matter-level flags used by the Audit Pack CSV.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function matterChecklist(Firm $firm): Collection
    {
        $today = Carbon::now('Europe/London')->startOfDay();
        $cutoff = $today->copy()->subDays(self::FILE_REVIEW_OVERDUE_DAYS);

        return Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->with(['contacts', 'fileReviews' => fn ($q) => $q->orderByDesc('reviewed_on')])
            ->orderBy('matter_number')
            ->get()
            ->map(function (Matter $matter) use ($cutoff) {
                $ready = $this->sra->forMatter($matter);
                $latest = $matter->fileReviews->first();
                $reviewStatus = 'missing';
                if ($latest) {
                    $reviewStatus = ($latest->reviewed_on && $latest->reviewed_on->lt($cutoff)) ? 'overdue' : 'current';
                }
                $client = $matter->primaryClientContact();
                $missing = [];
                if (! $ready['conflict_recorded']) {
                    $missing[] = 'conflict_check';
                }
                if (! $ready['aml_recorded']) {
                    $missing[] = 'aml_id';
                }
                if (! $ready['client_care_prepared']) {
                    $missing[] = 'client_care_letter';
                }
                if (! $ready['authority_prepared']) {
                    $missing[] = 'letter_of_authority';
                }
                if ($reviewStatus !== 'current' && ! $matter->isClosed()) {
                    $missing[] = 'file_review';
                }

                $firm = Firm::query()->find($matter->firm_id);
                $interval = $firm?->clientUpdateIntervalDays() ?? 28;
                $updateStatus = $matter->isClosed()
                    ? 'not_applicable'
                    : $this->clientUpdateStatus($matter, Carbon::now('Europe/London')->startOfDay(), $interval, $interval + 14);
                if (in_array($updateStatus, ['amber', 'red'], true)) {
                    $missing[] = 'client_update';
                }

                return [
                    'client_ref' => $client?->reference ?? '',
                    'matter_ref' => $matter->matter_number,
                    'matter_name' => $matter->name,
                    'status' => $matter->status,
                    'stage' => app(SraAuditReadyStageGuidance::class)->stageFor($matter),
                    'import_source' => $matter->imported_via ?? '',
                    'conflict_check' => $ready['conflict_recorded'] ? 'recorded' : 'missing',
                    'aml_id' => $ready['aml_recorded'] ? 'recorded' : 'missing',
                    'client_care_letter' => $ready['client_care_prepared'] ? 'sent' : 'missing',
                    'letter_of_authority' => $ready['authority_prepared'] ? 'sent' : 'missing',
                    'file_review' => $reviewStatus,
                    'last_client_update_at' => $matter->last_client_update_at ? UkDate::format($matter->last_client_update_at) : '',
                    'client_update_status' => $updateStatus,
                    'missing_items' => implode('|', $missing),
                    'matter_id' => $matter->id,
                ];
            });
    }
}
