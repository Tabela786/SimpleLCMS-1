<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class HealthReport extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'period_start', 'period_end', 'scores', 'top_fixes',
        'open_count', 'serious_count', 'generated_at', 'emailed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'scores' => 'array',
            'top_fixes' => 'array',
            'open_count' => 'integer',
            'serious_count' => 'integer',
            'generated_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly([])->dontLogEmptyChanges();
    }
}
