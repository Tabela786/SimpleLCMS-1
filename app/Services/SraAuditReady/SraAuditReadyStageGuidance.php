<?php

namespace App\Services\SraAuditReady;

use App\Models\Invoice;
use App\Models\LedgerPosting;
use App\Models\Matter;
use App\Services\Compliance\Money;
use App\Services\SraMatterReadiness;
use Illuminate\Support\Carbon;

/**
 * Stage-by-stage SRA guidance for one matter.
 *
 * Stages map onto the existing matter lifecycle:
 * Intake (fresh open), Opening (other opened statuses), Active (progress
 * and waiting statuses), Billing / Client Money, Closing (closed/archived).
 */
class SraAuditReadyStageGuidance
{
    public function __construct(
        private SraMatterReadiness $sra,
    ) {}

    public function stageFor(Matter $matter): string
    {
        if ($matter->isClosed()) {
            return 'Closing';
        }

        $balance = $this->clientBalance($matter);
        $hasMoney = bccomp($balance, '0', 2) !== 0;
        $hasInvoice = Invoice::where('matter_id', $matter->id)->exists();
        if ($hasMoney || $hasInvoice) {
            return 'Billing / Client Money';
        }

        if (in_array($matter->status, Matter::PROGRESS_STATUSES, true)
            || in_array($matter->status, ['on_hold', 'awaiting_client', 'awaiting_opponent', 'awaiting_response', 'awaiting_third_party', 'awaiting_respondent_solicitors', 'awaiting_claimant_solicitors'], true)) {
            return 'Active';
        }

        $opened = $matter->opened_at ? Carbon::parse($matter->opened_at) : $matter->created_at;
        if ($matter->status === 'open' && $opened && $opened->gte(Carbon::now('Europe/London')->subDays(14))) {
            return 'Intake';
        }

        return 'Opening';
    }

    /**
     * @return array<string, mixed>
     */
    public function forMatter(Matter $matter): array
    {
        $stage = $this->stageFor($matter);
        $ready = $this->sra->forMatter($matter);
        $balance = $this->clientBalance($matter);
        $latestReview = $matter->fileReviews()->orderByDesc('reviewed_on')->first();
        $reviewCurrent = $latestReview && $latestReview->reviewed_on
            && $latestReview->reviewed_on->gte(Carbon::now('Europe/London')->subDays(SraAuditReadyDashboard::FILE_REVIEW_OVERDUE_DAYS));
        $matter->loadMissing('firm');
        $interval = $matter->firm?->clientUpdateIntervalDays() ?? 28;
        $updateStatus = app(SraAuditReadyDashboard::class)->clientUpdateStatus(
            $matter,
            Carbon::now('Europe/London')->startOfDay(),
            $interval,
            $interval + 14,
        );
        $updateOk = $updateStatus === 'green';

        $items = match ($stage) {
            'Intake' => [
                $this->flag('conflict', 'Conflict check', $ready['conflict_recorded'], 'Run and record a conflict check before acting.', SraRuleCatalogue::conflicts()),
                $this->flag('aml', 'ID / AML check', $ready['aml_recorded'], 'Complete customer due diligence and record the ID / AML check.', SraRuleCatalogue::aml()),
                $this->flag('client_update', 'Regular client update', $updateOk, 'Log a client update, or send a letter. Staff always click Send. The day threshold is firm practice.', SraRuleCatalogue::clientUpdates()),
            ],
            'Opening' => [
                $this->flag('conflict', 'Conflict check', $ready['conflict_recorded'], 'Keep the conflict check on the file.', SraRuleCatalogue::conflicts()),
                $this->flag('aml', 'ID / AML check', $ready['aml_recorded'], 'Record the client ID and CDD check.', SraRuleCatalogue::aml()),
                $this->flag('client_care', 'Client Care Letter', $ready['client_care_prepared'], 'Review the Client Care Letter and click Send. Nothing is emailed automatically.', SraRuleCatalogue::clientCare()),
                $this->flag('authority', 'Letter of Authority', $ready['authority_prepared'], 'Review the Letter of Authority and click Send. Nothing is emailed automatically.', SraRuleCatalogue::authority()),
                $this->flag('client_update', 'Regular client update', $updateOk, 'Log a client update, or send a letter. Staff always click Send. The day threshold is firm practice.', SraRuleCatalogue::clientUpdates()),
            ],
            'Active' => [
                $this->flag('conflict', 'Conflict check', $ready['conflict_recorded'], 'A conflict check should remain on the file throughout the retainer.', SraRuleCatalogue::conflicts()),
                $this->flag('file_review', 'File / supervision review', (bool) $reviewCurrent, 'Record a current supervision review on this open matter.', SraRuleCatalogue::fileReviews()),
                $this->flag('aml', 'ID / AML check', $ready['aml_recorded'], 'Keep the ID / AML record complete if the client or risk changes.', SraRuleCatalogue::aml()),
                $this->flag('client_update', 'Regular client update', $updateOk, 'Log a client update, or send a letter or invoice. Staff always click Send. The day threshold is firm practice.', SraRuleCatalogue::clientUpdates()),
            ],
            'Billing / Client Money' => [
                $this->moneyFlag('overdrawn', 'Client ledger not overdrawn', bccomp($balance, '0', 2) >= 0, 'A client ledger must not go overdrawn. Only withdraw if sufficient funds are held for that client.', SraRuleCatalogue::overdrawnLedgers()),
                $this->flag('client_care', 'Client Care Letter', $ready['client_care_prepared'], 'Costs information belongs with the Client Care Letter. Staff click Send.', SraRuleCatalogue::clientCare()),
                $this->flag('file_review', 'File / supervision review', (bool) $reviewCurrent, 'Keep supervision current while client money or bills are on the file.', SraRuleCatalogue::fileReviews()),
                $this->flag('client_update', 'Regular client update', $updateOk, 'Log a client update, or send a letter or invoice. Staff always click Send. The day threshold is firm practice.', SraRuleCatalogue::clientUpdates()),
            ],
            default => [
                $this->moneyFlag('residual', 'Client money returned', bccomp($balance, '0', 2) === 0, 'Return residual client money promptly when there is no longer a proper reason to hold it. Balance now: '.Money::label($balance).'.', SraRuleCatalogue::residualBalances()),
                $this->flag('file_review', 'File / supervision review', (bool) $latestReview, 'A closing file should show that supervision took place.', SraRuleCatalogue::fileReviews()),
                $this->flag('client_care', 'Client Care Letter', $ready['client_care_prepared'], 'The engagement letters should already have been sent.', SraRuleCatalogue::clientCare()),
            ],
        };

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

        return [
            'stage' => $stage,
            'overall' => $overall,
            'items' => $items,
            'honest_note' => 'This panel supports SRA Accounts Rules and Code of Conduct compliance. It does not guarantee compliance on its own.',
        ];
    }

    /**
     * @param  array{citation: string, url: string, extra_url: string|null}  $rule
     * @return array<string, mixed>
     */
    private function flag(string $key, string $label, bool $ok, string $tip, array $rule): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $ok ? 'green' : 'red',
            'tip' => $ok ? $label.' is recorded on this matter.' : $tip,
            'citation' => $rule['citation'],
            'rule_url' => $rule['url'],
            'extra_url' => $rule['extra_url'],
        ];
    }

    /**
     * @param  array{citation: string, url: string, extra_url: string|null}  $rule
     * @return array<string, mixed>
     */
    private function moneyFlag(string $key, string $label, bool $ok, string $tip, array $rule): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $ok ? 'green' : 'red',
            'tip' => $tip,
            'citation' => $rule['citation'],
            'rule_url' => $rule['url'],
            'extra_url' => $rule['extra_url'],
        ];
    }

    private function clientBalance(Matter $matter): string
    {
        $row = LedgerPosting::query()
            ->where('firm_id', $matter->firm_id)
            ->where('matter_id', $matter->id)
            ->where('account_type', 'matter_client')
            ->selectRaw("SUM(CASE WHEN entry_type = 'credit' THEN amount ELSE -amount END) as balance")
            ->value('balance');

        return Money::of($row);
    }
}
