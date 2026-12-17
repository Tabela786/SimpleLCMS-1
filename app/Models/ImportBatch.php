<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportBatch extends Model
{
    use BelongsToFirm, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'user_id', 'type', 'source', 'original_filename', 'stored_path',
        'status', 'duplicate_mode', 'dry_run', 'column_map', 'headers',
        'total_rows', 'processed_rows', 'created_count', 'updated_count',
        'skipped_count', 'failed_count', 'failure_reason', 'undo_notes',
        'started_at', 'completed_at', 'undone_at', 'undone_by', 'file_delete_after',
    ];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'column_map' => 'array',
            'headers' => 'array',
            'undo_notes' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'undone_at' => 'datetime',
            'file_delete_after' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(ImportBatchRecord::class);
    }

    public function rowResults(): HasMany
    {
        return $this->hasMany(ImportRowResult::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['validating', 'importing'], true);
    }
}
