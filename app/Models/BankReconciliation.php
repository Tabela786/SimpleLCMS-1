<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class BankReconciliation extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $attributes = [
        'workflow_status' => 'snapshot',
    ];

    /**
     * statement_disk_path and statement_sha256 stay off the page payload.
     * The file itself is only downloaded through the reconciliation screen.
     */
    protected $hidden = [
        'statement_disk_path',
        'statement_sha256',
    ];

    protected $fillable = [
        'firm_id',
        'as_at_date',
        'reconciliation_date',
        'paper_statement_balance',
        'system_cash_sheet_balance',
        'aggregate_client_ledger_balance',
        'discrepancy',
        'adjusted_bank_balance',
        'bank_cash_difference',
        'cash_ledger_difference',
        'status',
        'workflow_status',
        'notes',
        'bank_difference_explanation',
        'ledger_difference_explanation',
        'performed_by',
        'signed_off_at',
        'signed_off_by',
        'sign_off_name',
        'sign_off_comment',
        'statement_disk_path',
        'statement_original_name',
        'statement_sha256',
        'statement_parse_status',
        'csv_headers',
        'column_mapping',
        'statement_warnings',
        'csv_closing_balance',
        'ledger_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'as_at_date' => 'date',
            'reconciliation_date' => 'date',
            'paper_statement_balance' => 'decimal:2',
            'system_cash_sheet_balance' => 'decimal:2',
            'aggregate_client_ledger_balance' => 'decimal:2',
            'discrepancy' => 'decimal:2',
            'adjusted_bank_balance' => 'decimal:2',
            'bank_cash_difference' => 'decimal:2',
            'cash_ledger_difference' => 'decimal:2',
            'csv_closing_balance' => 'decimal:2',
            'signed_off_at' => 'datetime',
            'csv_headers' => 'array',
            'column_mapping' => 'array',
            'statement_warnings' => 'array',
            'ledger_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (BankReconciliation $model) {
            if ($model->getOriginal('workflow_status') === 'signed_off') {
                throw new RuntimeException('A signed-off reconciliation is locked. Start a new reconciliation.');
            }
        });

        static::deleting(function (BankReconciliation $model) {
            if ($model->workflow_status === 'signed_off') {
                throw new RuntimeException('A signed-off reconciliation is locked. Start a new reconciliation.');
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable();
    }

    public function firm(): BelongsTo
    {
        return $this->belongsTo(Firm::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function signatory(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_off_by');
    }

    public function cashItems(): HasMany
    {
        return $this->hasMany(ReconciliationCashItem::class)->orderBy('value_date')->orderBy('created_at');
    }

    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class)->orderBy('sort_order');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class);
    }

    public function ledgerFlags(): HasMany
    {
        return $this->hasMany(ReconciliationLedgerFlag::class)->orderBy('matter_name');
    }

    public function isDraft(): bool
    {
        return $this->workflow_status === 'draft';
    }
}
