<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per outbound invoice/reminder email.
 *
 * This is the delivery ledger behind "last emailed" on the invoice page and
 * the dedupe guard for scheduled reminders. It deliberately stores the
 * recipient and subject as they were at send time: contacts and invoice
 * numbers can change afterwards, and the history must not.
 */
class InvoiceEmail extends Model
{
    use BelongsToFirm, HasUuids;

    public const TYPE_INVOICE = 'invoice';

    public const TYPE_REMINDER_MANUAL = 'reminder_manual';

    public const TYPE_REMINDER_DUE_SOON = 'reminder_due_soon';

    public const TYPE_REMINDER_DUE_TODAY = 'reminder_due_today';

    public const TYPE_REMINDER_OVERDUE_7 = 'reminder_overdue_7';

    public const TYPE_REMINDER_OVERDUE_14 = 'reminder_overdue_14';

    public const TYPE_REMINDER_OVERDUE_30 = 'reminder_overdue_30';

    public const TYPE_PAYMENT_RECEIPT = 'payment_receipt';

    public const TYPE_CHASER_1 = 'chaser_1';

    public const TYPE_CHASER_2 = 'chaser_2';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const REMINDER_TYPES = [
        self::TYPE_REMINDER_MANUAL,
        self::TYPE_REMINDER_DUE_SOON,
        self::TYPE_REMINDER_DUE_TODAY,
        self::TYPE_REMINDER_OVERDUE_7,
        self::TYPE_REMINDER_OVERDUE_14,
        self::TYPE_REMINDER_OVERDUE_30,
        self::TYPE_CHASER_1,
        self::TYPE_CHASER_2,
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'invoice_id', 'payment_id', 'user_id', 'type', 'recipient_email',
        'recipient_name', 'subject', 'message', 'status', 'attempts',
        'last_error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isReminder(): bool
    {
        return in_array($this->type, self::REMINDER_TYPES, true);
    }

    public function label(): string
    {
        return match ($this->type) {
            self::TYPE_INVOICE => 'Invoice',
            self::TYPE_REMINDER_MANUAL => 'Manual reminder',
            self::TYPE_REMINDER_DUE_SOON => 'Due soon reminder',
            self::TYPE_REMINDER_DUE_TODAY => 'Due today reminder',
            self::TYPE_REMINDER_OVERDUE_7 => '7 days overdue reminder',
            self::TYPE_REMINDER_OVERDUE_14 => '14 days overdue reminder',
            self::TYPE_REMINDER_OVERDUE_30 => '30 days overdue reminder',
            self::TYPE_PAYMENT_RECEIPT => 'Payment receipt',
            self::TYPE_CHASER_1 => 'Chaser 1',
            self::TYPE_CHASER_2 => 'Chaser 2',
            default => ucfirst(str_replace('_', ' ', $this->type)),
        };
    }
}
