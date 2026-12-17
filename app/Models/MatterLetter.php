<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatterLetter extends Model
{
    use BelongsToFirm, HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_POSTED = 'posted';

    public const STATUS_SIGNED = 'signed';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id',
        'matter_id',
        'kind',
        'document_id',
        'template_id',
        'used_sample_template',
        'status',
        'sent_at',
        'sent_by_id',
        'sent_to',
        'posted_at',
        'posted_by_id',
        'signed_at',
        'signed_by_id',
        'signed_document_id',
        'chaser_document_id',
        'chaser_pending',
        'chasers_prepared',
        'chasers_sent',
        'chaser_prepared_at',
        'last_chaser_sent_at',
        'last_chaser_sent_by_id',
    ];

    protected function casts(): array
    {
        return [
            'used_sample_template' => 'boolean',
            'chaser_pending' => 'boolean',
            'sent_at' => 'datetime',
            'posted_at' => 'datetime',
            'signed_at' => 'datetime',
            'chaser_prepared_at' => 'datetime',
            'last_chaser_sent_at' => 'datetime',
        ];
    }

    public function firm(): BelongsTo
    {
        return $this->belongsTo(Firm::class);
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(LetterTemplate::class, 'template_id');
    }

    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'signed_document_id');
    }

    public function chaserDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'chaser_document_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by_id');
    }

    public function lastChaserSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_chaser_sent_by_id');
    }
}
