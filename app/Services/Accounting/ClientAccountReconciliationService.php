<?php

namespace App\Services\Accounting;

use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Firm;
use App\Models\LedgerPosting;
use App\Models\ReconciliationCashItem;
use App\Models\ReconciliationLedgerFlag;
use App\Models\ReconciliationMatch;
use App\Models\User;
use App\Support\BankStatementCsv;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Client-account reconciliation (SRA Accounts Rules 2019, rule 8.3).
 *
 * Adjusted bank balance =
 *     statement balance
 *   + cash-book receipts not ticked (not yet on the statement)
 *   − cash-book payments not ticked (not yet on the statement)
 *
 * That adjusted figure, the client cash book and the total of the client
 * ledgers are the three-way check. A difference can be signed off only
 * with a written explanation. Nothing here posts money or sends anything.
 */
class ClientAccountReconciliationService
{
    protected LedgerService $ledger;

    public function __construct(
        protected string $firmId,
        protected string $userId,
    ) {
        $this->ledger = new LedgerService($firmId, $userId);
    }

    public function prepare(string $asAtDate, string $paperBalance, ?string $notes = null): BankReconciliation
    {
        $open = BankReconciliation::query()
            ->where('firm_id', $this->firmId)
            ->where('workflow_status', 'draft')
            ->first();
        if ($open) {
            throw ValidationException::withMessages([
                'as_at_date' => 'A reconciliation is already in progress (as at '.$open->as_at_date->format('d.m.Y').'). Open that one and finish it. You can change its date and the statement balance.',
            ]);
        }

        return DB::transaction(function () use ($asAtDate, $paperBalance, $notes) {
            $rec = BankReconciliation::create([
                'firm_id' => $this->firmId,
                'as_at_date' => $asAtDate,
                'reconciliation_date' => now()->toDateString(),
                'paper_statement_balance' => $this->normalizePaper($paperBalance),
                'system_cash_sheet_balance' => '0.00',
                'aggregate_client_ledger_balance' => '0.00',
                'discrepancy' => '0.00',
                'status' => 'balanced',
                'workflow_status' => 'draft',
                'notes' => $notes,
                'performed_by' => $this->userId,
            ]);
            $this->syncBooks($rec);
            $this->audit($rec, 'reconciliation_prepared', [
                'as_at_date' => $asAtDate,
                'paper_statement_balance' => $this->money($rec->paper_statement_balance),
            ]);

            return $rec->fresh();
        });
    }

    public function updateStatement(string $id, string $asAtDate, string $paperBalance, ?string $notes): BankReconciliation
    {
        return DB::transaction(function () use ($id, $asAtDate, $paperBalance, $notes) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $rec->as_at_date = $asAtDate;
            $rec->paper_statement_balance = $this->normalizePaper($paperBalance);
            $rec->notes = $notes;
            $rec->save();
            $this->syncBooks($rec);
            $this->audit($rec, 'reconciliation_statement_updated', [
                'as_at_date' => $asAtDate,
                'paper_statement_balance' => $this->money($rec->paper_statement_balance),
            ]);

            return $rec->fresh();
        });
    }

    public function refresh(string $id): BankReconciliation
    {
        return DB::transaction(function () use ($id) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $this->syncBooks($rec);
            $this->audit($rec, 'reconciliation_cash_book_refreshed');

            return $rec->fresh();
        });
    }

    public function tick(string $id, string $itemId, bool $cleared): void
    {
        DB::transaction(function () use ($id, $itemId, $cleared) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $item = $this->cashItem($rec, $itemId);
            $item->cleared = $cleared;
            $item->cleared_source = $cleared ? 'manual' : null;
            $item->save();
            if (! $cleared) {
                $this->dropMatchesForItem($item);
            }
            $this->recompute($rec);
            $this->audit($rec, $cleared ? 'reconciliation_item_ticked' : 'reconciliation_item_unticked', [
                'cash_item_id' => $item->id,
                'amount' => $this->money($item->amount),
                'narrative' => $item->narrative,
                'value_date' => $item->value_date->toDateString(),
            ]);
        });
    }

    public function tickAll(string $id, bool $cleared): void
    {
        DB::transaction(function () use ($id, $cleared) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $items = ReconciliationCashItem::query()
                ->where('firm_id', $this->firmId)
                ->where('bank_reconciliation_id', $rec->id)
                ->get();
            foreach ($items as $item) {
                $item->cleared = $cleared;
                $item->cleared_source = $cleared ? 'manual' : null;
                $item->save();
                if (! $cleared) {
                    $this->dropMatchesForItem($item);
                }
            }
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_items_ticked', [
                'cleared' => $cleared,
                'count' => $items->count(),
            ]);
        });
    }

    public function explainItem(string $id, string $itemId, ?string $explanation): void
    {
        DB::transaction(function () use ($id, $itemId, $explanation) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $item = $this->cashItem($rec, $itemId);
            $item->explanation = $this->blankToNull($explanation);
            $item->save();
            $this->audit($rec, 'reconciliation_item_explanation', [
                'cash_item_id' => $item->id,
                'explanation' => $item->explanation,
            ]);
        });
    }

    public function explainLine(string $id, string $lineId, ?string $explanation): void
    {
        DB::transaction(function () use ($id, $lineId, $explanation) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $line = $this->statementLine($rec, $lineId);
            $line->explanation = $this->blankToNull($explanation);
            $line->save();
            $this->audit($rec, 'reconciliation_line_explanation', [
                'statement_line_id' => $line->id,
                'explanation' => $line->explanation,
            ]);
        });
    }

    public function explainLedger(string $id, string $flagId, ?string $explanation): void
    {
        DB::transaction(function () use ($id, $flagId, $explanation) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $flag = ReconciliationLedgerFlag::query()
                ->where('firm_id', $this->firmId)
                ->where('bank_reconciliation_id', $rec->id)
                ->findOrFail($flagId);
            $flag->explanation = $this->blankToNull($explanation);
            $flag->save();
            $this->audit($rec, 'reconciliation_ledger_explanation', [
                'matter_id' => $flag->matter_id,
                'balance' => $this->money($flag->balance),
                'explanation' => $flag->explanation,
            ]);
        });
    }

    public function explainDifferences(string $id, ?string $bankExplanation, ?string $ledgerExplanation): void
    {
        DB::transaction(function () use ($id, $bankExplanation, $ledgerExplanation) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $rec->bank_difference_explanation = $this->blankToNull($bankExplanation);
            $rec->ledger_difference_explanation = $this->blankToNull($ledgerExplanation);
            $rec->save();
            $this->audit($rec, 'reconciliation_difference_explanation', [
                'bank_difference_explanation' => $rec->bank_difference_explanation,
                'ledger_difference_explanation' => $rec->ledger_difference_explanation,
            ]);
        });
    }

    public function upload(string $id, UploadedFile $file, bool $remember): BankReconciliation
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $this->assertCsv($contents, (string) $file->getClientOriginalName());

        return DB::transaction(function () use ($id, $file, $contents, $remember) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $hash = hash('sha256', $contents);
            $this->assertNewHash($rec, $hash);
            $table = $this->readTable($contents);
            $mapping = BankStatementCsv::guessMapping($table['headers']);
            if ($mapping === null) {
                $saved = $this->savedMapping();
                if ($saved !== null && $this->mappingFits($saved, $table['headers'])) {
                    $mapping = $saved;
                }
            }

            $parsed = null;
            if ($mapping !== null) {
                $parsed = $this->parseOrFail($table['rows'], $mapping, $rec->as_at_date->toDateString(), $rec);
            }

            $this->storeFile($rec, $contents, (string) $file->getClientOriginalName(), $hash, $table['headers']);

            if ($parsed === null) {
                $rec->statement_parse_status = 'needs_mapping';
                $rec->column_mapping = null;
                $rec->statement_warnings = ['Choose which column is the date, the description, money in and money out.'];
                $rec->csv_closing_balance = null;
                $rec->save();
                $this->audit($rec, 'reconciliation_statement_uploaded', [
                    'filename' => $rec->statement_original_name,
                    'needs_mapping' => true,
                ]);

                return $rec->fresh();
            }

            $this->replaceLines($rec, $parsed, $mapping);
            if ($remember) {
                $this->rememberMapping($mapping);
            }
            $result = $this->runAutoMatch($rec);
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_statement_uploaded', [
                'filename' => $rec->statement_original_name,
                'lines' => count($parsed['lines']),
                'needs_mapping' => false,
            ]);
            $this->audit($rec, 'reconciliation_auto_matched', $result);

            return $rec->fresh();
        });
    }

    /** @param  array<string, string|null>  $mapping */
    public function applyMapping(string $id, array $mapping, bool $remember): BankReconciliation
    {
        return DB::transaction(function () use ($id, $mapping, $remember) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            if (! $rec->statement_disk_path || ! Storage::disk('local')->exists($rec->statement_disk_path)) {
                throw ValidationException::withMessages([
                    'mapping' => 'Upload a CSV file before choosing the columns.',
                ]);
            }
            $headers = $rec->csv_headers ?? [];
            $clean = $this->cleanMapping($mapping, $headers);
            $contents = (string) Storage::disk('local')->get($rec->statement_disk_path);
            $table = $this->readTable($contents);
            $parsed = $this->parseOrFail($table['rows'], $clean, $rec->as_at_date->toDateString(), $rec);
            $this->replaceLines($rec, $parsed, $clean);
            if ($remember) {
                $this->rememberMapping($clean);
            }
            $result = $this->runAutoMatch($rec);
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_statement_mapped', [
                'mapping' => $clean,
                'lines' => count($parsed['lines']),
            ]);
            $this->audit($rec, 'reconciliation_auto_matched', $result);

            return $rec->fresh();
        });
    }

    public function removeStatement(string $id): void
    {
        DB::transaction(function () use ($id) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $name = $rec->statement_original_name;
            $this->clearStatement($rec);
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_statement_removed', ['filename' => $name]);
        });
    }

    /** @return array{matched: int, suggested: int, pairs: list<array<string, string>>} */
    public function suggestMatches(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $result = $this->runAutoMatch($rec);
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_auto_matched', $result);

            return $result;
        });
    }

    public function match(string $id, string $lineId, string $itemId, string $amount): void
    {
        DB::transaction(function () use ($id, $lineId, $itemId, $amount) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $line = $this->statementLine($rec, $lineId);
            $item = $this->cashItem($rec, $itemId);
            $match = $this->addMatch($rec, $line, $item, $this->money($amount), 'manual');
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_matched', [
                'match_id' => $match->id,
                'statement_line_id' => $line->id,
                'cash_item_id' => $item->id,
                'amount' => $this->money($match->amount),
                'source' => 'manual',
            ]);
        });
    }

    public function confirmSuggestion(string $id, string $lineId): void
    {
        DB::transaction(function () use ($id, $lineId) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $line = $this->statementLine($rec, $lineId);
            if (! $line->suggested_cash_item_id) {
                throw ValidationException::withMessages(['statement_line_id' => 'There is no suggested match on that line.']);
            }
            $item = $this->cashItem($rec, $line->suggested_cash_item_id);
            $amount = $this->lineAmount($line);
            $match = $this->addMatch($rec, $line, $item, $amount, 'manual');
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_suggestion_confirmed', [
                'match_id' => $match->id,
                'statement_line_id' => $line->id,
                'cash_item_id' => $item->id,
                'amount' => $amount,
            ]);
        });
    }

    public function dismissSuggestion(string $id, string $lineId): void
    {
        DB::transaction(function () use ($id, $lineId) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $line = $this->statementLine($rec, $lineId);
            $line->suggested_cash_item_id = null;
            $line->save();
            $this->audit($rec, 'reconciliation_suggestion_dismissed', [
                'statement_line_id' => $line->id,
            ]);
        });
    }

    public function unmatch(string $id, string $matchId): void
    {
        DB::transaction(function () use ($id, $matchId) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $match = ReconciliationMatch::query()
                ->where('firm_id', $this->firmId)
                ->where('bank_reconciliation_id', $rec->id)
                ->findOrFail($matchId);
            $itemId = $match->cash_item_id;
            $amount = $this->money($match->amount);
            $lineId = $match->statement_line_id;
            $match->delete();
            $item = ReconciliationCashItem::query()->where('firm_id', $this->firmId)->find($itemId);
            if ($item) {
                $this->refreshClearedFromMatches($item);
            }
            $this->recompute($rec);
            $this->audit($rec, 'reconciliation_unmatched', [
                'match_id' => $matchId,
                'statement_line_id' => $lineId,
                'cash_item_id' => $itemId,
                'amount' => $amount,
            ]);
        });
    }

    public function signOff(string $id, string $name, string $comment): BankReconciliation
    {
        DB::transaction(function () use ($id) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $this->syncBooks($rec);
        });

        return DB::transaction(function () use ($id, $name, $comment) {
            $rec = $this->locked($id);
            $this->assertDraft($rec);
            $this->syncBooks($rec);
            $rec->refresh();
            $rec->load(['cashItems', 'statementLines.matches', 'ledgerFlags']);
            $blockers = $this->signOffBlockers($rec);
            if ($blockers !== []) {
                throw ValidationException::withMessages([
                    'sign_off' => implode(' ', $blockers),
                ]);
            }

            $rec->workflow_status = 'signed_off';
            $rec->signed_off_at = now();
            $rec->signed_off_by = $this->userId;
            $rec->sign_off_name = trim($name);
            $rec->sign_off_comment = trim($comment);
            $rec->save();
            $this->audit($rec, 'reconciliation_signed_off', [
                'sign_off_name' => $rec->sign_off_name,
                'sign_off_comment' => $rec->sign_off_comment,
                'signed_off_at' => $rec->signed_off_at->toIso8601String(),
                'adjusted_bank_balance' => $this->money($rec->adjusted_bank_balance),
                'system_cash_sheet_balance' => $this->money($rec->system_cash_sheet_balance),
                'aggregate_client_ledger_balance' => $this->money($rec->aggregate_client_ledger_balance),
                'bank_cash_difference' => $this->money($rec->bank_cash_difference),
                'cash_ledger_difference' => $this->money($rec->cash_ledger_difference),
            ]);

            return $rec->fresh(['performer', 'signatory']);
        });
    }

    /** @return list<string> */
    public function signOffBlockers(BankReconciliation $rec): array
    {
        $blockers = [];
        foreach ($rec->cashItems as $item) {
            if (! $item->cleared && blank($item->explanation)) {
                $blockers[] = 'Cash book item on '.$item->value_date->format('d.m.Y')
                    .' for £'.$this->money($item->amount)
                    .' ('.$item->narrative.') is not ticked and needs a reason.';
            }
        }
        foreach ($rec->statementLines as $line) {
            if (! $this->lineFullyMatched($line) && blank($line->explanation)) {
                $blockers[] = 'Bank line on '.$line->line_date->format('d.m.Y')
                    .' for £'.$this->lineAmount($line)
                    .' is not fully matched and needs a reason.';
            }
        }
        if (bccomp($this->money($rec->bank_cash_difference), '0', 2) !== 0 && blank($rec->bank_difference_explanation)) {
            $blockers[] = 'The adjusted bank balance does not equal the cash book. Write an explanation for that difference.';
        }
        if (bccomp($this->money($rec->cash_ledger_difference), '0', 2) !== 0 && blank($rec->ledger_difference_explanation)) {
            $blockers[] = 'The cash book does not equal the total of the client ledgers. Write an explanation for that difference.';
        }
        foreach ($rec->ledgerFlags as $flag) {
            if (blank($flag->explanation)) {
                $blockers[] = 'Client ledger '.($flag->matter_name ?: 'a matter')
                    .' is overdrawn by £'.$this->money(ltrim((string) $flag->balance, '-'))
                    .'. This is serious and needs a written explanation.';
            }
        }
        if ($rec->statement_parse_status === 'needs_mapping') {
            $blockers[] = 'A statement file is waiting for its columns to be chosen. Choose them, or remove the file, before sign-off.';
        }

        return $blockers;
    }

    /** @return array<string, mixed> */
    public function present(BankReconciliation $rec): array
    {
        $rec->load([
            'cashItems.matches',
            'statementLines.matches',
            'statementLines.suggestedCashItem',
            'ledgerFlags',
            'performer:id,full_name',
            'signatory:id,full_name',
        ]);

        $cashItems = $rec->cashItems->map(function (ReconciliationCashItem $item) {
            $allocated = $this->sumAmounts($item->matches);

            return [
                'id' => $item->id,
                'matter_number' => $item->matter_number,
                'matter_name' => $item->matter_name,
                'value_date' => $item->value_date->toDateString(),
                'value_date_display' => $item->value_date->format('d.m.Y'),
                'narrative' => $item->narrative,
                'reference' => $item->reference,
                'entry_type' => $item->entry_type,
                'amount' => $this->money($item->amount),
                'allocated' => $allocated,
                'remaining' => bcsub($this->money($item->amount), $allocated, 2),
                'cleared' => (bool) $item->cleared,
                'explanation' => $item->explanation,
            ];
        })->values()->all();

        $statementLines = $rec->statementLines->map(function (BankStatementLine $line) {
            $allocated = $this->sumAmounts($line->matches);
            $suggested = $line->suggestedCashItem;

            return [
                'id' => $line->id,
                'line_date' => $line->line_date->toDateString(),
                'line_date_display' => $line->line_date->format('d.m.Y'),
                'description' => $line->description,
                'money_in' => $this->money($line->money_in),
                'money_out' => $this->money($line->money_out),
                'balance' => $line->balance !== null ? $this->money($line->balance) : null,
                'reference' => $line->reference,
                'explanation' => $line->explanation,
                'side' => $this->lineSide($line),
                'amount' => $this->lineAmount($line),
                'allocated' => $allocated,
                'remaining' => bcsub($this->lineAmount($line), $allocated, 2),
                'fully_matched' => $this->lineFullyMatched($line),
                'suggested' => $suggested ? [
                    'id' => $suggested->id,
                    'label' => trim(($suggested->value_date?->format('d.m.Y') ?? '').' '.$suggested->narrative.' £'.$this->money($suggested->amount)),
                ] : null,
                'matches' => $line->matches->map(fn (ReconciliationMatch $match) => [
                    'id' => $match->id,
                    'cash_item_id' => $match->cash_item_id,
                    'amount' => $this->money($match->amount),
                    'source' => $match->match_source,
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'id' => $rec->id,
            'workflow_status' => $rec->workflow_status,
            'status' => $rec->status,
            'as_at_date' => $rec->as_at_date->toDateString(),
            'as_at_display' => $rec->as_at_date->format('d.m.Y'),
            'reconciliation_date_display' => $rec->reconciliation_date->format('d.m.Y'),
            'paper_statement_balance' => $this->money($rec->paper_statement_balance),
            'adjusted_bank_balance' => $rec->workflow_status === 'snapshot' ? null : $this->money($rec->adjusted_bank_balance),
            'system_cash_sheet_balance' => $this->money($rec->system_cash_sheet_balance),
            'aggregate_client_ledger_balance' => $this->money($rec->aggregate_client_ledger_balance),
            'discrepancy' => $this->money($rec->discrepancy),
            'bank_cash_difference' => $this->money($rec->bank_cash_difference),
            'cash_ledger_difference' => $this->money($rec->cash_ledger_difference),
            'bank_difference_explanation' => $rec->bank_difference_explanation,
            'ledger_difference_explanation' => $rec->ledger_difference_explanation,
            'notes' => $rec->notes,
            'performer_name' => $rec->performer?->full_name,
            'sign_off_name' => $rec->sign_off_name,
            'sign_off_comment' => $rec->sign_off_comment,
            'signed_off_display' => $rec->signed_off_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            'has_statement' => filled($rec->statement_disk_path),
            'statement_name' => $rec->statement_original_name,
            'needs_mapping' => $rec->statement_parse_status === 'needs_mapping',
            'csv_headers' => $rec->csv_headers ?? [],
            'column_mapping' => $rec->column_mapping,
            'warnings' => $rec->statement_warnings ?? [],
            'csv_closing_balance' => $rec->csv_closing_balance !== null ? $this->money($rec->csv_closing_balance) : null,
            'cash_items' => $cashItems,
            'statement_lines' => $statementLines,
            'ledger_lines' => $rec->ledger_snapshot ?? [],
            'overdrawn' => $rec->ledgerFlags->map(fn (ReconciliationLedgerFlag $flag) => [
                'id' => $flag->id,
                'matter_number' => $flag->matter_number,
                'matter_name' => $flag->matter_name,
                'balance' => $this->money($flag->balance),
                'explanation' => $flag->explanation,
            ])->values()->all(),
            'sign_off_blockers' => $rec->workflow_status === 'draft' ? $this->signOffBlockers($rec) : [],
            'locked' => $rec->workflow_status !== 'draft',
        ];
    }

    public static function maskAccount(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);
        if ($digits === null || $digits === '') {
            return null;
        }

        return '····'.substr($digits, -4);
    }

    protected function syncBooks(BankReconciliation $rec): void
    {
        $asAt = $rec->as_at_date->toDateString();
        $rec->system_cash_sheet_balance = $this->ledger->cashSheetBalance($asAt);
        $rec->aggregate_client_ledger_balance = $this->ledger->aggregateClientLedgerBalance($asAt);
        $rec->ledger_snapshot = $this->ledger->clientLedgerLines($asAt);
        $rec->save();

        $this->syncCashItems($rec, $asAt);
        $this->syncLedgerFlags($rec);
        $this->recompute($rec);
    }

    protected function syncCashItems(BankReconciliation $rec, string $asAt): void
    {
        $postings = LedgerPosting::query()
            ->where('firm_id', $this->firmId)
            ->where('account_type', 'cash_sheet_client')
            ->where('value_date', '<=', $asAt)
            ->with(['transaction:id,narrative,reference', 'matter:id,name,matter_number'])
            ->orderBy('value_date')
            ->orderBy('created_at')
            ->get();

        $clearedElsewhere = ReconciliationCashItem::query()
            ->where('firm_id', $this->firmId)
            ->where('cleared', true)
            ->where('bank_reconciliation_id', '!=', $rec->id)
            ->whereHas('reconciliation', fn ($q) => $q->where('workflow_status', 'signed_off'))
            ->pluck('ledger_posting_id')
            ->all();

        $keep = [];
        foreach ($postings as $posting) {
            if (in_array($posting->id, $clearedElsewhere, true)) {
                continue;
            }
            $keep[] = $posting->id;
            $item = ReconciliationCashItem::query()
                ->where('firm_id', $this->firmId)
                ->where('bank_reconciliation_id', $rec->id)
                ->where('ledger_posting_id', $posting->id)
                ->first();
            $attrs = [
                'matter_id' => $posting->matter_id,
                'matter_number' => $posting->matter?->matter_number,
                'matter_name' => $posting->matter?->name,
                'value_date' => $posting->value_date->toDateString(),
                'narrative' => $posting->transaction?->narrative ?: 'Cash book entry',
                'reference' => $posting->transaction?->reference,
                'entry_type' => $posting->entry_type,
                'amount' => $this->money($posting->amount),
            ];
            if ($item) {
                $item->fill($attrs);
                $item->save();
            } else {
                ReconciliationCashItem::create($attrs + [
                    'firm_id' => $this->firmId,
                    'bank_reconciliation_id' => $rec->id,
                    'ledger_posting_id' => $posting->id,
                    'cleared' => false,
                ]);
            }
        }

        $stale = ReconciliationCashItem::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->when($keep !== [], fn ($q) => $q->whereNotIn('ledger_posting_id', $keep))
            ->get();
        foreach ($stale as $item) {
            $this->dropMatchesForItem($item);
            $item->delete();
        }
    }

    protected function syncLedgerFlags(BankReconciliation $rec): void
    {
        $existing = ReconciliationLedgerFlag::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->get()
            ->keyBy('matter_id');

        $keep = [];
        foreach ($rec->ledger_snapshot ?? [] as $line) {
            if (bccomp((string) $line['balance'], '0', 2) >= 0) {
                continue;
            }
            $keep[] = $line['matter_id'];
            $flag = $existing->get($line['matter_id']);
            $attrs = [
                'matter_number' => $line['matter_number'] ?? null,
                'matter_name' => $line['matter_name'] ?? null,
                'balance' => $this->money($line['balance']),
            ];
            if ($flag) {
                $flag->fill($attrs);
                $flag->save();
            } else {
                ReconciliationLedgerFlag::create($attrs + [
                    'firm_id' => $this->firmId,
                    'bank_reconciliation_id' => $rec->id,
                    'matter_id' => $line['matter_id'],
                ]);
            }
        }

        $drop = ReconciliationLedgerFlag::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->when($keep !== [], fn ($q) => $q->whereNotIn('matter_id', $keep))
            ->get();
        foreach ($drop as $flag) {
            $flag->delete();
        }
    }

    protected function recompute(BankReconciliation $rec): void
    {
        $items = ReconciliationCashItem::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->get();

        $unclearedIn = '0.00';
        $unclearedOut = '0.00';
        foreach ($items as $item) {
            if ($item->cleared) {
                continue;
            }
            if ($item->entry_type === 'debit') {
                $unclearedIn = bcadd($unclearedIn, $this->money($item->amount), 2);
            } else {
                $unclearedOut = bcadd($unclearedOut, $this->money($item->amount), 2);
            }
        }

        $paper = $this->money($rec->paper_statement_balance);
        $cash = $this->money($rec->system_cash_sheet_balance);
        $ledgers = $this->money($rec->aggregate_client_ledger_balance);
        $adjusted = bcsub(bcadd($paper, $unclearedIn, 2), $unclearedOut, 2);

        $rec->adjusted_bank_balance = $adjusted;
        $rec->bank_cash_difference = bcsub($adjusted, $cash, 2);
        $rec->cash_ledger_difference = bcsub($cash, $ledgers, 2);
        $rec->discrepancy = bcsub($paper, $cash, 2);
        $rec->status = (bccomp($rec->bank_cash_difference, '0', 2) === 0 && bccomp($rec->cash_ledger_difference, '0', 2) === 0)
            ? 'balanced'
            : 'discrepancy_found';
        $rec->save();
    }

    /** @param  list<array<string, string>>  $rows
     * @param  array<string, string>  $mapping
     * @return array{lines: list<array<string, mixed>>, warnings: list<string>, closing_balance: ?string}
     */
    protected function parseOrFail(array $rows, array $mapping, string $asAt, BankReconciliation $rec): array
    {
        $parsed = BankStatementCsv::mapRows($rows, $mapping, $asAt);
        if ($parsed['lines'] === []) {
            throw ValidationException::withMessages([
                'statement' => 'None of the rows could be read. Check that the date column uses a UK date such as 16.12.2026.',
            ]);
        }
        if ($parsed['closing_balance'] !== null && bccomp($parsed['closing_balance'], $this->money($rec->paper_statement_balance), 2) !== 0) {
            $parsed['warnings'][] = 'The last balance in the file is £'.$parsed['closing_balance']
                .'. The statement balance you typed is £'.$this->money($rec->paper_statement_balance)
                .'. The typed balance is the one used in the three-way check.';
        }

        return $parsed;
    }

    /** @param  array{lines: list<array<string, mixed>>, warnings: list<string>, closing_balance: ?string}  $parsed
     * @param  array<string, string>  $mapping
     */
    protected function replaceLines(BankReconciliation $rec, array $parsed, array $mapping): void
    {
        $this->deleteLines($rec);
        foreach ($parsed['lines'] as $line) {
            BankStatementLine::create([
                'firm_id' => $this->firmId,
                'bank_reconciliation_id' => $rec->id,
                'line_date' => $line['line_date'],
                'description' => $line['description'],
                'money_in' => $line['money_in'],
                'money_out' => $line['money_out'],
                'balance' => $line['balance'],
                'reference' => $line['reference'],
                'sort_order' => $line['sort_order'],
            ]);
        }
        $rec->column_mapping = $mapping;
        $rec->statement_parse_status = 'parsed';
        $rec->statement_warnings = array_values(array_unique($parsed['warnings']));
        $rec->csv_closing_balance = $parsed['closing_balance'];
        $rec->save();
    }

    /** @return array{matched: int, suggested: int, pairs: list<array<string, string>>} */
    protected function runAutoMatch(BankReconciliation $rec): array
    {
        $rec->unsetRelation('statementLines');
        $rec->unsetRelation('cashItems');
        $rec->load(['statementLines.matches', 'cashItems.matches']);

        $matched = [];
        $suggested = 0;

        foreach ($rec->statementLines as $line) {
            if (filled($line->explanation) || $line->matches->isNotEmpty()) {
                continue;
            }
            $side = $this->lineSide($line);
            $amount = $this->lineAmount($line);
            if ($side === null || bccomp($amount, '0', 2) <= 0) {
                continue;
            }

            $candidates = $rec->cashItems->filter(function (ReconciliationCashItem $item) use ($side, $amount) {
                if ($item->cleared || $item->entry_type !== $side || $item->matches->isNotEmpty()) {
                    return false;
                }

                return bccomp($this->money($item->amount), $amount, 2) === 0;
            })->values();

            $strong = $candidates->filter(fn (ReconciliationCashItem $item) => $item->value_date->toDateString() === $line->line_date->toDateString()
                && $this->referencesAgree($item->reference, $line));

            if ($strong->count() === 1) {
                /** @var ReconciliationCashItem $item */
                $item = $strong->first();
                $this->addMatch($rec, $line, $item, $amount, 'auto');
                $item->cleared = true;
                $item->setRelation('matches', collect([new ReconciliationMatch(['amount' => $amount])]));
                $line->setRelation('matches', collect([new ReconciliationMatch(['amount' => $amount])]));
                $matched[] = [
                    'statement_line_id' => $line->id,
                    'cash_item_id' => $item->id,
                    'amount' => $amount,
                ];

                continue;
            }

            $dated = $candidates->filter(fn (ReconciliationCashItem $item) => $item->value_date->toDateString() === $line->line_date->toDateString()
                && ! $this->referencesContradict($item->reference, $line));

            if ($strong->isEmpty() && $dated->count() === 1) {
                $line->suggested_cash_item_id = $dated->first()->id;
                $line->save();
                $suggested++;
            }
        }

        return ['matched' => count($matched), 'suggested' => $suggested, 'pairs' => $matched];
    }

    protected function addMatch(BankReconciliation $rec, BankStatementLine $line, ReconciliationCashItem $item, string $amount, string $source): ReconciliationMatch
    {
        $amount = $this->money($amount);
        if (bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount greater than zero.']);
        }
        $side = $this->lineSide($line);
        if ($side === null) {
            throw ValidationException::withMessages([
                'statement_line_id' => 'This bank line has both money in and money out, so it cannot be matched. Give it a reason instead.',
            ]);
        }
        if ($side !== $item->entry_type) {
            throw ValidationException::withMessages([
                'cash_item_id' => 'Money in on the statement can only match money in on the cash book, and the same for money out.',
            ]);
        }

        $lineRemaining = bcsub($this->lineAmount($line), $this->allocatedToLine($line->id), 2);
        $itemRemaining = bcsub($this->money($item->amount), $this->allocatedToItem($item->id), 2);
        if (bccomp($amount, $lineRemaining, 2) > 0 || bccomp($amount, $itemRemaining, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'That amount is higher than the unmatched part of the bank line or the cash book item.',
            ]);
        }

        $match = ReconciliationMatch::create([
            'firm_id' => $this->firmId,
            'bank_reconciliation_id' => $rec->id,
            'statement_line_id' => $line->id,
            'cash_item_id' => $item->id,
            'amount' => $amount,
            'match_source' => $source,
            'created_by' => $this->userId,
        ]);
        $line->suggested_cash_item_id = null;
        $line->save();
        $this->refreshClearedFromMatches($item->fresh());

        return $match;
    }

    protected function refreshClearedFromMatches(ReconciliationCashItem $item): void
    {
        $allocated = $this->allocatedToItem($item->id);
        $amount = $this->money($item->amount);
        if (bccomp($amount, '0', 2) > 0 && bccomp($allocated, $amount, 2) === 0) {
            $item->cleared = true;
            $item->cleared_source = 'match';
            $item->save();

            return;
        }
        if ($item->cleared_source === 'match') {
            $item->cleared = false;
            $item->cleared_source = null;
            $item->save();
        }
    }

    protected function dropMatchesForItem(ReconciliationCashItem $item): void
    {
        foreach ($item->matches()->get() as $match) {
            $match->delete();
        }
        BankStatementLine::query()
            ->where('firm_id', $this->firmId)
            ->where('suggested_cash_item_id', $item->id)
            ->update(['suggested_cash_item_id' => null]);
    }

    protected function deleteLines(BankReconciliation $rec): void
    {
        foreach (ReconciliationMatch::query()->where('firm_id', $this->firmId)->where('bank_reconciliation_id', $rec->id)->get() as $match) {
            $match->delete();
        }
        foreach (BankStatementLine::query()->where('firm_id', $this->firmId)->where('bank_reconciliation_id', $rec->id)->get() as $line) {
            $line->delete();
        }
        ReconciliationCashItem::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->where('cleared_source', 'match')
            ->update(['cleared' => false, 'cleared_source' => null]);
    }

    protected function clearStatement(BankReconciliation $rec): void
    {
        $this->deleteLines($rec);
        if ($rec->statement_disk_path) {
            Storage::disk('local')->delete($rec->statement_disk_path);
        }
        $rec->statement_disk_path = null;
        $rec->statement_original_name = null;
        $rec->statement_sha256 = null;
        $rec->statement_parse_status = null;
        $rec->csv_headers = null;
        $rec->column_mapping = null;
        $rec->statement_warnings = null;
        $rec->csv_closing_balance = null;
        $rec->save();
    }

    protected function storeFile(BankReconciliation $rec, string $contents, string $originalName, string $hash, array $headers): void
    {
        if ($rec->statement_disk_path) {
            Storage::disk('local')->delete($rec->statement_disk_path);
            $this->deleteLines($rec);
        }
        $path = 'reconciliations/'.$this->firmId.'/'.$rec->id.'.csv';
        Storage::disk('local')->put($path, $contents);
        $rec->statement_disk_path = $path;
        $rec->statement_original_name = mb_substr($originalName, 0, 255);
        $rec->statement_sha256 = $hash;
        $rec->csv_headers = $headers;
        $rec->save();
    }

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    protected function readTable(string $contents): array
    {
        $table = BankStatementCsv::table($contents);
        if ($table['headers'] === []) {
            throw ValidationException::withMessages([
                'statement' => 'That file has no header row. The first row should name the columns, for example Date, Description, Money In, Money Out, Balance.',
            ]);
        }
        if (count($table['rows']) === 0) {
            throw ValidationException::withMessages([
                'statement' => 'The file has a header row but no transactions.',
            ]);
        }
        if (count($table['rows']) > BankStatementCsv::MAX_ROWS) {
            throw ValidationException::withMessages([
                'statement' => 'That file has more than '.BankStatementCsv::MAX_ROWS.' lines. Split it into a shorter statement.',
            ]);
        }

        return $table;
    }

    protected function assertCsv(string $contents, string $filename): void
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $sample = substr($contents, 0, 8192);
        if ($ext !== 'csv' || $contents === '' || str_contains($sample, "\0") || str_starts_with($contents, "PK\x03\x04") || str_starts_with($contents, '%PDF')) {
            throw ValidationException::withMessages([
                'statement' => 'Only a CSV file can be uploaded. Word and PDF files cannot be read. The dummy Metro Bank file is a .csv.',
            ]);
        }
    }

    protected function assertNewHash(BankReconciliation $rec, string $hash): void
    {
        if ($rec->statement_sha256 === $hash) {
            throw ValidationException::withMessages([
                'statement' => 'This file is already uploaded on this reconciliation.',
            ]);
        }
        $used = BankReconciliation::query()
            ->where('firm_id', $this->firmId)
            ->where('statement_sha256', $hash)
            ->where('id', '!=', $rec->id)
            ->exists();
        if ($used) {
            throw ValidationException::withMessages([
                'statement' => 'This file has already been uploaded before. A statement cannot be used twice.',
            ]);
        }
    }

    /** @param  array<string, string|null>  $mapping
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    protected function cleanMapping(array $mapping, array $headers): array
    {
        $clean = [];
        foreach (['date', 'description', 'money_in', 'money_out', 'balance', 'reference'] as $field) {
            $header = trim((string) ($mapping[$field] ?? ''));
            if ($header === '') {
                continue;
            }
            if (! in_array($header, $headers, true)) {
                throw ValidationException::withMessages([
                    'mapping' => 'Choose columns from the file. "'.$header.'" is not a column in this file.',
                ]);
            }
            $clean[$field] = $header;
        }
        if (! isset($clean['date'], $clean['description']) || (! isset($clean['money_in']) && ! isset($clean['money_out']))) {
            throw ValidationException::withMessages([
                'mapping' => 'Choose the date, the description, and at least one of money in or money out.',
            ]);
        }
        if (count($clean) !== count(array_unique($clean))) {
            throw ValidationException::withMessages([
                'mapping' => 'Each column can only be used once.',
            ]);
        }

        return $clean;
    }

    /** @param  array<string, string>  $mapping
     * @param  list<string>  $headers
     */
    protected function mappingFits(array $mapping, array $headers): bool
    {
        foreach (['date', 'description'] as $field) {
            if (empty($mapping[$field]) || ! in_array($mapping[$field], $headers, true)) {
                return false;
            }
        }
        $money = false;
        foreach (['money_in', 'money_out'] as $field) {
            if (! empty($mapping[$field]) && in_array($mapping[$field], $headers, true)) {
                $money = true;
            }
        }

        return $money;
    }

    /** @return array<string, string>|null */
    protected function savedMapping(): ?array
    {
        $firm = Firm::query()->find($this->firmId);
        $saved = $firm?->settings['client_account_csv_mapping'] ?? null;

        return is_array($saved) ? $saved : null;
    }

    /** @param  array<string, string>  $mapping */
    protected function rememberMapping(array $mapping): void
    {
        $firm = Firm::query()->find($this->firmId);
        if (! $firm) {
            return;
        }
        $settings = $firm->settings ?? [];
        $settings['client_account_csv_mapping'] = $mapping;
        $firm->settings = $settings;
        $firm->save();
    }

    protected function lineSide(BankStatementLine $line): ?string
    {
        $in = bccomp($this->money($line->money_in), '0', 2) > 0;
        $out = bccomp($this->money($line->money_out), '0', 2) > 0;
        if ($in && ! $out) {
            return 'debit';
        }
        if ($out && ! $in) {
            return 'credit';
        }

        return null;
    }

    protected function lineAmount(BankStatementLine $line): string
    {
        $side = $this->lineSide($line);
        if ($side === 'debit') {
            return $this->money($line->money_in);
        }
        if ($side === 'credit') {
            return $this->money($line->money_out);
        }

        return '0.00';
    }

    protected function lineFullyMatched(BankStatementLine $line): bool
    {
        $amount = $this->lineAmount($line);
        if (bccomp($amount, '0', 2) <= 0) {
            return false;
        }

        return bccomp($this->sumAmounts($line->matches), $amount, 2) === 0;
    }

    protected function allocatedToLine(string $lineId): string
    {
        $sum = ReconciliationMatch::query()->where('statement_line_id', $lineId)->sum('amount');

        return $this->money($sum);
    }

    protected function allocatedToItem(string $itemId): string
    {
        $sum = ReconciliationMatch::query()->where('cash_item_id', $itemId)->sum('amount');

        return $this->money($sum);
    }

    protected function sumAmounts(iterable $matches): string
    {
        $total = '0.00';
        foreach ($matches as $match) {
            $total = bcadd($total, $this->money($match->amount), 2);
        }

        return $total;
    }

    protected function referencesAgree(?string $cashRef, BankStatementLine $line): bool
    {
        $cashRef = trim((string) $cashRef);
        if (strlen($cashRef) < 3) {
            return false;
        }
        $haystack = strtolower(trim((string) $line->reference.' '.$line->description));

        return str_contains($haystack, strtolower($cashRef));
    }

    protected function referencesContradict(?string $cashRef, BankStatementLine $line): bool
    {
        $cash = strtolower(trim((string) $cashRef));
        $bank = strtolower(trim((string) $line->reference));
        if (strlen($cash) < 3 || strlen($bank) < 3) {
            return false;
        }
        if (str_contains(strtolower($line->description), $cash) || str_contains($cash, $bank) || str_contains($bank, $cash)) {
            return false;
        }

        return true;
    }

    protected function locked(string $id): BankReconciliation
    {
        return BankReconciliation::query()
            ->where('firm_id', $this->firmId)
            ->lockForUpdate()
            ->findOrFail($id);
    }

    protected function assertDraft(BankReconciliation $rec): void
    {
        if ($rec->workflow_status !== 'draft') {
            throw ValidationException::withMessages([
                'reconciliation' => 'This reconciliation is locked. Start a new one to make a correction.',
            ]);
        }
    }

    protected function cashItem(BankReconciliation $rec, string $itemId): ReconciliationCashItem
    {
        return ReconciliationCashItem::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->findOrFail($itemId);
    }

    protected function statementLine(BankReconciliation $rec, string $lineId): BankStatementLine
    {
        return BankStatementLine::query()
            ->where('firm_id', $this->firmId)
            ->where('bank_reconciliation_id', $rec->id)
            ->findOrFail($lineId);
    }

    protected function normalizePaper(mixed $amount): string
    {
        if (! is_numeric($amount)) {
            throw ValidationException::withMessages([
                'paper_statement_balance' => 'Enter the statement balance as a number, for example 1500.00.',
            ]);
        }
        $normal = bcadd((string) $amount, '0', 2);
        if (bccomp($normal, '-999999999.99', 2) < 0 || bccomp($normal, '999999999.99', 2) > 0) {
            throw ValidationException::withMessages([
                'paper_statement_balance' => 'That balance is too large.',
            ]);
        }

        return $normal;
    }

    protected function money(mixed $amount): string
    {
        if ($amount === null || $amount === '') {
            return '0.00';
        }

        return bcadd((string) $amount, '0', 2);
    }

    protected function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @param  array<string, mixed>  $properties */
    protected function audit(BankReconciliation $rec, string $event, array $properties = []): void
    {
        activity()
            ->causedBy(User::query()->find($this->userId))
            ->performedOn($rec)
            ->withProperties($properties)
            ->log($event);
    }
}
