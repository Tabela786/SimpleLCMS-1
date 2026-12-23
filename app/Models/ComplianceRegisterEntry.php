<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class ComplianceRegisterEntry extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    public const TYPES = ['breach', 'complaint', 'undertaking'];

    public const STATUSES = ['open', 'in_progress', 'resolved', 'signed_off'];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'type', 'title', 'details', 'status', 'matter_id',
        'recorded_by', 'occurred_on', 'due_on', 'resolved_at', 'resolved_by',
        'resolution_notes', 'signed_off_at', 'signed_off_by', 'sign_off_name',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'due_on' => 'date',
            'resolved_at' => 'datetime',
            'signed_off_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function signatory(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_off_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true);
    }
}
