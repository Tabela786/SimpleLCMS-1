<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class HealthAlert extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    public const STATUS_OPEN = 'open';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_RESOLVED = 'resolved';

    public const SEVERITY_SERIOUS = 'serious';

    public const SEVERITY_ATTENTION = 'attention';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'check_key', 'area', 'severity', 'fingerprint',
        'matter_id', 'title', 'reason', 'suggested_fix', 'amount',
        'meta', 'detected_at', 'last_seen_at', 'status',
        'reviewed_at', 'reviewed_by', 'review_note', 'resolved_at', 'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'meta' => 'array',
            'detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Open, review and resolve are written by hand. An automatic log of
        // every hourly last_seen_at touch would bury the audit trail.
        return LogOptions::defaults()->logOnly([])->dontLogEmptyChanges();
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isSerious(): bool
    {
        return $this->severity === self::SEVERITY_SERIOUS;
    }
}
