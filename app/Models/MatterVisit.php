<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When this user last opened this matter. One row per person per file,
 * kept inside the firm so one firm's visits can never be read from another.
 */
class MatterVisit extends Model
{
    use BelongsToFirm, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'user_id', 'matter_id', 'last_viewed_at', 'last_activity_id',
    ];

    protected function casts(): array
    {
        return [
            'last_viewed_at' => 'datetime',
            'last_activity_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }
}
