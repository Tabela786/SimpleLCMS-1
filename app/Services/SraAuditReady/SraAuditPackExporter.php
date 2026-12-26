<?php

namespace App\Services\SraAuditReady;

use App\Models\BankReconciliation;
use App\Models\ComplianceRegisterEntry;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Services\Compliance\Money;
use App\Services\Compliance\UkDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class SraAuditPackExporter
{
    public function __construct(
        private SraAuditReadyDashboard $dashboard,
    ) {}

    /**
     * @return array{path: string, filename: string}
     */
    public function export(Firm $firm, User $user, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->timezone('Europe/London')->startOfDay();
        $to = $to->copy()->timezone('Europe/London')->endOfDay();
        $dashboard = $this->dashboard->build($firm);
        $generatedAt = Carbon::now('Europe/London');

        $tmp = tempnam(sys_get_temp_dir(), 'sra-pack-');
        $zipPath = $tmp.'.zip';
        @unlink($tmp);

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the SRA Audit Pack ZIP.');
        }

        $pdf = Pdf::loadView('compliance.sra-audit-ready-summary-pdf', [
            'firm' => $firm,
            'dashboard' => $dashboard,
            'period_label' => UkDate::format($from).' to '.UkDate::format($to),
            'generated_at' => $generatedAt->format('d.m.Y H:i').' UK time',
            'generated_by' => $user->full_name,
            'honest_note' => SraRuleCatalogue::HONEST_NOTE,
        ])->setPaper('a4')->output();

        $zip->addFromString('00-SRA-Audit-Ready-Summary.pdf', $pdf);
        $zip->addFromString('01-matters-compliance-checklist.csv', $this->mattersCsv($firm));
        $zip->addFromString('02-client-account-reconciliations.csv', $this->reconciliationsCsv($firm, $from, $to));
        $zip->addFromString('03-client-balances-and-residuals.csv', $this->balancesCsv($firm));
        $zip->addFromString('04-breaches-complaints-undertakings.csv', $this->registersCsv($firm, $from, $to));
        $zip->addFromString('05-audit-trail.csv', $this->auditCsv($firm, $from, $to));
        $zip->close();

        activity()
            ->causedBy($user)
            ->performedOn($firm)
            ->withProperties([
                'from' => UkDate::format($from),
                'to' => UkDate::format($to),
                'firm_id' => $firm->id,
            ])
            ->log('sra_audit_pack_exported');

        $filename = 'SRA-Audit-Pack-'.$from->format('Ymd').'-'.$to->format('Ymd').'.zip';

        return ['path' => $zipPath, 'filename' => $filename];
    }

    private function mattersCsv(Firm $firm): string
    {
        $headers = [
            'client_ref', 'matter_ref', 'matter_name', 'status', 'stage', 'import_source',
            'conflict_check', 'aml_id', 'client_care_letter', 'letter_of_authority',
            'file_review', 'last_client_update_at', 'client_update_status', 'missing_items',
        ];

        $rows = $this->dashboard->matterChecklist($firm)->map(fn (array $row) => [
            $row['client_ref'],
            $row['matter_ref'],
            $row['matter_name'],
            $row['status'],
            $row['stage'],
            $row['import_source'],
            $row['conflict_check'],
            $row['aml_id'],
            $row['client_care_letter'],
            $row['letter_of_authority'],
            $row['file_review'],
            $row['last_client_update_at'],
            $row['client_update_status'],
            $row['missing_items'],
        ])->all();

        return $this->csv($headers, $rows);
    }

    private function reconciliationsCsv(Firm $firm, Carbon $from, Carbon $to): string
    {
        $headers = [
            'reconciliation_date', 'as_at_date', 'bank_statement_balance', 'cash_book_balance',
            'client_ledger_total', 'discrepancy', 'workflow_status', 'signed_off_on', 'signed_off_by',
        ];

        $rows = BankReconciliation::where('firm_id', $firm->id)
            ->whereBetween('reconciliation_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('reconciliation_date')
            ->get()
            ->map(fn (BankReconciliation $row) => [
                UkDate::format($row->reconciliation_date),
                UkDate::format($row->as_at_date),
                Money::of($row->paper_statement_balance),
                Money::of($row->system_cash_sheet_balance),
                Money::of($row->aggregate_client_ledger_balance),
                Money::of($row->discrepancy),
                $row->workflow_status,
                $row->signed_off_at ? UkDate::format($row->signed_off_at) : '',
                $row->sign_off_name ?? '',
            ])->all();

        return $this->csv($headers, $rows);
    }

    private function balancesCsv(Firm $firm): string
    {
        $headers = [
            'client_ref', 'matter_ref', 'matter_name', 'status', 'client_ledger_balance',
            'overdrawn', 'residual_on_closed_or_dormant',
        ];

        $balances = $this->dashboard->clientBalances($firm->id);
        $quietAfter = Carbon::now('Europe/London')->startOfDay()->subDays(90);
        $matters = Matter::withTrashed()
            ->where('firm_id', $firm->id)
            ->with('contacts')
            ->orderBy('matter_number')
            ->get();

        $rows = [];
        foreach ($matters as $matter) {
            $balance = $balances[$matter->id] ?? '0.00';
            $closed = $matter->trashed() || $matter->isClosed();
            $dormant = ! $closed && $matter->updated_at && $matter->updated_at->lt($quietAfter);
            $residual = (bccomp($balance, '0', 2) > 0) && ($closed || $dormant);
            $client = $matter->primaryClientContact();
            $rows[] = [
                $client?->reference ?? '',
                $matter->matter_number,
                $matter->name,
                $matter->status,
                $balance,
                bccomp($balance, '0', 2) < 0 ? 'yes' : 'no',
                $residual ? 'yes' : 'no',
            ];
        }

        return $this->csv($headers, $rows);
    }

    private function registersCsv(Firm $firm, Carbon $from, Carbon $to): string
    {
        $headers = [
            'type', 'title', 'status', 'occurred_on', 'due_on', 'matter_ref',
            'resolved_on', 'signed_off_on', 'sign_off_name',
        ];

        $rows = ComplianceRegisterEntry::where('firm_id', $firm->id)
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->with('matter:id,matter_number')
            ->orderBy('type')
            ->orderBy('occurred_on')
            ->get()
            ->map(fn (ComplianceRegisterEntry $entry) => [
                $entry->type,
                $entry->title,
                $entry->status,
                UkDate::format($entry->occurred_on),
                $entry->due_on ? UkDate::format($entry->due_on) : '',
                $entry->matter?->matter_number ?? '',
                $entry->resolved_at ? UkDate::format($entry->resolved_at) : '',
                $entry->signed_off_at ? UkDate::format($entry->signed_off_at) : '',
                $entry->sign_off_name ?? '',
            ])->all();

        return $this->csv($headers, $rows);
    }

    private function auditCsv(Firm $firm, Carbon $from, Carbon $to): string
    {
        $headers = ['when', 'who', 'event', 'subject_type', 'subject_id'];
        $userIds = User::where('firm_id', $firm->id)->pluck('id');

        $rows = DB::table('activity_log')
            ->whereBetween('created_at', [$from, $to])
            ->where(function ($query) use ($firm, $userIds) {
                $query->whereIn('causer_id', $userIds)
                    ->orWhere(function ($inner) use ($firm) {
                        $inner->where('subject_type', Firm::class)->where('subject_id', $firm->id);
                    });
            })
            ->orderBy('created_at')
            ->get()
            ->map(function ($row) {
                $who = '';
                if ($row->causer_id) {
                    $who = (string) (User::where('id', $row->causer_id)->value('full_name') ?? '');
                }

                return [
                    UkDate::format($row->created_at).' '.Carbon::parse($row->created_at)->timezone('Europe/London')->format('H:i'),
                    $who,
                    $row->description,
                    class_basename((string) $row->subject_type),
                    (string) $row->subject_id,
                ];
            })->all();

        return $this->csv($headers, $rows);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }
}
