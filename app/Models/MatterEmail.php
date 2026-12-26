<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatterEmail extends Model
{
    use BelongsToFirm, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'matter_id', 'user_id', 'direction', 'provider',
        'external_message_id', 'conversation_id', 'from_name', 'from_email',
        'to_recipients', 'cc_recipients', 'subject', 'body_preview',
        'body_html', 'body_text', 'has_attachments', 'attachments_meta',
        'sent_or_received_at', 'filed_at',
    ];

    protected function casts(): array
    {
        return [
            'to_recipients' => 'array',
            'cc_recipients' => 'array',
            'attachments_meta' => 'array',
            'has_attachments' => 'boolean',
            'sent_or_received_at' => 'datetime',
            'filed_at' => 'datetime',
        ];
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function present(bool $withBody = false): array
    {
        $payload = [
            'id' => $this->id,
            'direction' => $this->direction,
            'from_name' => $this->from_name,
            'from_email' => $this->from_email,
            'to_recipients' => $this->to_recipients ?? [],
            'cc_recipients' => $this->cc_recipients ?? [],
            'subject' => $this->subject,
            'body_preview' => $this->body_preview,
            'has_attachments' => $this->has_attachments,
            'attachment_count' => count($this->attachments_meta ?? []),
            'sent_or_received_at' => $this->sent_or_received_at?->timezone('Europe/London')->format('d.m.Y H:i'),
            'external_message_id' => $this->external_message_id,
        ];

        if ($withBody) {
            $payload['body_html'] = $this->body_html;
            $payload['body_text'] = $this->body_text;
            $payload['attachments_meta'] = $this->attachments_meta ?? [];
        }

        return $payload;
    }
}
