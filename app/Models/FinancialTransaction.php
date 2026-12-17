<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class FinancialTransaction extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    public const TYPES = [
        'client_receipt',
        'client_payment',
        'client_to_office_transfer',
        'reversal',
    ];

    /** Money leaving the client account. These wait for a second approval. */
    public const CLIENT_OUTFLOW_TYPES = [
        'client_payment',
        'client_to_office_transfer',
    ];

    protected $fillable = [
        'firm_id',
        'matter_id',
        'transaction_date',
        'reference',
        'narrative',
        'transaction_type',
        'amount',
        'approval_status',
        'payee_kind',
        'reversal_of_id',
        'created_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'self_approved',
        'self_approval_reason',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'self_approved' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function firm(): BelongsTo
    {
        return $this->belongsTo(Firm::class);
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function isClientOutflow(): bool
    {
        return in_array($this->transaction_type, self::CLIENT_OUTFLOW_TYPES, true);
    }

    /**
     * Payments still waiting. Approvers and firm admins see the whole firm;
     * everyone else sees only the matters they can open.
     */
    public static function awaitingFor(User $user): Builder
    {
        $query = static::query()
            ->where('firm_id', $user->firm_id)
            ->where('approval_status', 'awaiting_approval')
            ->whereIn('transaction_type', self::CLIENT_OUTFLOW_TYPES);

        if (! $user->isFirmAdmin() && ! $user->canApproveClientAccountPayments()) {
            $query->whereHas('matter', fn ($matter) => $matter->visibleTo($user));
        }

        return $query;
    }

    /** Plain label for staff, including refunds and third-party payments. */
    public function outflowLabel(): string
    {
        return match ($this->transaction_type) {
            'client_receipt' => 'Receipt',
            'client_to_office_transfer' => 'Transfer to office',
            'reversal' => 'Reversal',
            'client_payment' => match ($this->payee_kind) {
                'third_party' => 'Payment to third party',
                'refund' => 'Refund',
                default => 'Payment to client',
            },
            default => 'Entry',
        };
    }

    public function reversedTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function postings(): HasMany
    {
        return $this->hasMany(LedgerPosting::class, 'transaction_id');
    }
}
