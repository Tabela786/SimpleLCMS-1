<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use App\Models\Concerns\LocksSignedReconciliation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class ReconciliationCashItem extends Model
{
    use BelongsToFirm, HasUuids, LocksSignedReconciliation, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id',
        'bank_reconciliation_id',
        'ledger_posting_id',
        'matter_id',
        'matter_number',
        'matter_name',
        'value_date',
        'narrative',
        'reference',
        'entry_type',
        'amount',
        'cleared',
        'cleared_source',
        'explanation',
    ];

    protected function casts(): array
    {
        return [
            'value_date' => 'date',
            'amount' => 'decimal:2',
            'cleared' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function posting(): BelongsTo
    {
        return $this->belongsTo(LedgerPosting::class, 'ledger_posting_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class, 'cash_item_id');
    }
}
