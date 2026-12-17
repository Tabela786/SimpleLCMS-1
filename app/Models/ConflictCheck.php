<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use App\Support\ConflictSearchName;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class ConflictCheck extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    public const RESULT_CLEAR = 'clear';

    public const RESULT_FOUND = 'conflict_found';

    public const RESULT_CLEARED = 'reviewed_and_cleared';

    public const RESULT_CONFIRMED = 'conflict_confirmed';

    /** Results that allow a matter to be opened. */
    public const OPENING_RESULTS = [
        self::RESULT_CLEAR,
        self::RESULT_CLEARED,
    ];

    public const RESULT_LABELS = [
        self::RESULT_CLEAR => 'Clear',
        self::RESULT_FOUND => 'Possible conflict — awaiting review',
        self::RESULT_CLEARED => 'Reviewed and cleared',
        self::RESULT_CONFIRMED => 'Conflict confirmed — do not act',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'matter_id', 'contact_id', 'performed_by_id', 'reviewed_by_id',
        'search_term', 'search_terms', 'matches', 'result', 'notes', 'review_reason',
        'performed_at', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'search_terms' => 'array',
            'matches' => 'array',
            'performed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new RuntimeException('Conflict checks are kept permanently and cannot be deleted.');
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function allowsOpening(): bool
    {
        return in_array($this->result, self::OPENING_RESULTS, true);
    }

    /**
     * @param  list<string>  $names
     */
    public function coversNames(array $names): bool
    {
        $searched = collect($this->search_terms['subjects'] ?? [])
            ->pluck('name')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->map(fn (string $name) => ConflictSearchName::key($name));

        foreach ($names as $name) {
            $wanted = ConflictSearchName::key($name);
            if ($wanted === '') {
                continue;
            }
            if (! $searched->contains($wanted)) {
                return false;
            }
        }

        return true;
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'result' => $this->result,
            'result_label' => self::RESULT_LABELS[$this->result] ?? $this->result,
            'search_term' => $this->search_term,
            'search_terms' => $this->search_terms,
            'matches' => $this->matches ?? [],
            'notes' => $this->notes,
            'review_reason' => $this->review_reason,
            'performed_at' => $this->performed_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'performed_by' => $this->performer?->full_name,
            'reviewed_by' => $this->reviewer?->full_name,
            'contact_id' => $this->contact_id,
            'matter_id' => $this->matter_id,
            'matter' => $this->relationLoaded('matter') && $this->matter ? [
                'id' => $this->matter->id,
                'matter_number' => $this->matter->matter_number,
                'name' => $this->matter->name,
            ] : ($this->matter_id ? [
                'id' => $this->matter_id,
                'matter_number' => $this->matter?->matter_number,
                'name' => $this->matter?->name,
            ] : null),
        ];
    }
}
