<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class MatterOtherParty extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    public const TYPES = ['individual', 'company'];

    public const ROLES = [
        'opponent',
        'respondent',
        'employer',
        'other_side_solicitor',
        'related_party',
        'witness',
        'other',
    ];

    public const ROLE_LABELS = [
        'opponent' => 'Other Party',
        'respondent' => 'Respondent',
        'employer' => 'Employer',
        'other_side_solicitor' => "Other side's solicitor",
        'related_party' => 'Related party',
        'witness' => 'Witness',
        'other' => 'Other',
        'client' => 'Client',
        'claimant' => 'Client',
        'applicant' => 'Client',
        'petitioner' => 'Client',
        'opposing_party' => 'Other Party',
        'expert' => 'Expert',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'matter_id', 'name', 'type', 'role', 'company_number',
        'email', 'phone', 'postcode', 'date_of_birth', 'notes', 'added_by_id',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
        ];
    }

    protected $appends = ['role_label'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_id');
    }

    public function getRoleLabelAttribute(): string
    {
        return self::ROLE_LABELS[$this->role] ?? 'Other party';
    }
}
