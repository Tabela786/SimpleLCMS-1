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

class BankStatementLine extends Model
{
    use BelongsToFirm, HasUuids, LocksSignedReconciliation, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id',
        'bank_reconciliation_id',
        'line_date',
        'description',
        'money_in',
        'money_out',
        'balance',
        'reference',
        'explanation',
        'suggested_cash_item_id',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'line_date' => 'date',
            'money_in' => 'decimal:2',
            'money_out' => 'decimal:2',
            'balance' => 'decimal:2',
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

    public function suggestedCashItem(): BelongsTo
    {
        return $this->belongsTo(ReconciliationCashItem::class, 'suggested_cash_item_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class, 'statement_line_id');
    }
}
