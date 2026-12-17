<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class CoverAssignment extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'fee_earner_id', 'cover_user_id', 'matter_id',
        'item_type', 'item_id', 'period_start', 'period_end',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function feeEarner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fee_earner_id');
    }

    public function coverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cover_user_id');
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }
}
