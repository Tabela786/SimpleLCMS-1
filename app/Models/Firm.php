<?php

namespace App\Models;

use App\Support\ProvisionsFirmRoles;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Firm extends Model
{
    use HasFactory, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * setup_token / setup_token_expires_at / setup_completed_at are
     * deliberately NOT fillable: the setup token is a credential (whoever
     * holds it can set the firm admin password), so every write goes through
     * forceFill in SuperAdmin\FirmController and FirmSetupController.
     */
    protected $fillable = [
        'name', 'slug', 'plan', 'vat_number', 'sra_number', 'company_number',
        'logo_path', 'signature_path', 'settings', 'subscription_status', 'trial_ends_at',
        'address_line1', 'address_line2', 'city', 'county', 'postcode',
        'phone', 'email', 'letter_from_email', 'website', 'timezone', 'default_hourly_rate',
        'invoice_prefix', 'invoice_sequence', 'matter_prefix', 'matter_sequence', 'matter_reference_format', 'client_sequence', 'client_code_sequence', 'credit_note_sequence', 'vat_rate', 'vat_registered', 'payment_terms_days',
        'file_retention_years', 'client_update_interval_days', 'invoice_reminders_enabled', 'invoice_from_email',
        'bank_name', 'bank_sort_code', 'bank_account_number', 'bank_account_name',
        'bank_iban', 'bank_swift_code', 'payment_instructions',
    ];

    /** The setup token is a credential; never serialise it with the model. */
    protected $hidden = ['setup_token'];

    protected $attributes = [
        'settings' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'trial_ends_at' => 'datetime',
            'setup_completed_at' => 'datetime',
            'setup_token_expires_at' => 'datetime',
            'default_hourly_rate' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'vat_registered' => 'boolean',
            'invoice_reminders_enabled' => 'boolean',
            'sra_audit_ready_enabled' => 'boolean',
            'cloud_import_enabled' => 'boolean',
            'credit_note_sequence' => 'integer',
            'matter_sequence' => 'integer',
            'client_sequence' => 'integer',
            'client_code_sequence' => 'integer',
            'file_retention_years' => 'integer',
            'client_update_interval_days' => 'integer',
        ];
    }

    /** Output VAT is charged only when the firm says it is VAT registered. */
    public function chargesVat(): bool
    {
        return (bool) ($this->vat_registered ?? true);
    }

    /**
     * The rate used on a new draft. Not registered means no VAT, whatever
     * rate is stored. A blank rate on a registered firm falls back to 20%.
     */
    public function effectiveVatRate(): float
    {
        if (! $this->chargesVat()) {
            return 0.0;
        }

        return $this->vat_rate === null ? 20.0 : (float) $this->vat_rate;
    }

    /**
     * Address invoices and chasers are sent from. Falls back to the
     * application's mail-from when the firm has not set one.
     */
    public function invoiceSendingAddress(): string
    {
        $candidate = trim((string) ($this->invoice_from_email ?? ''));

        if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            return $candidate;
        }

        return (string) config('mail.from.address');
    }

    /**
     * Letters used at the start of a new matter reference, such as GA in
     * GA-2026-0001. A saved prefix wins. Otherwise the initials of the
     * firm's name, never the invoice prefix (that would look like an
     * invoice number). Existing matter numbers are never rewritten.
     */
    public function matterReferencePrefix(): string
    {
        $stored = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $this->matter_prefix));
        if ($stored !== '') {
            return substr($stored, 0, 8);
        }

        $skip = ['solicitors', 'solicitor', 'ltd', 'limited', 'llp', 'law', 'co', 'company', 'plc', 'inc', 'and', 'the', 'of'];
        $words = preg_split('/[^A-Za-z0-9]+/', (string) $this->name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach ($words as $word) {
            if (in_array(strtolower($word), $skip, true)) {
                continue;
            }
            $initials .= strtoupper($word[0]);
            if (strlen($initials) === 4) {
                break;
            }
        }

        return $initials !== '' ? $initials : 'MAT';
    }

    /**
     * Format used for newly opened matters. Firms that have not chosen keep
     * the current PREFIX-YEAR-SEQUENCE form, for example GA-2026-0001.
     */
    public function matterReferenceFormat(): string
    {
        $format = (string) ($this->matter_reference_format ?: \App\Services\MatterReferenceGenerator::DEFAULT_FORMAT);

        return in_array($format, \App\Services\MatterReferenceGenerator::FORMATS, true)
            ? $format
            : \App\Services\MatterReferenceGenerator::DEFAULT_FORMAT;
    }

    /** Firm practice for how often a client should be updated. Default 28 days. */
    public function clientUpdateIntervalDays(): int
    {
        $days = (int) ($this->client_update_interval_days ?: 28);

        return ($days >= 1 && $days <= 365) ? $days : 28;
    }

    /** Years a closed file is kept. The closure checklist starts from this. */
    public function retentionYears(): int
    {
        $years = (int) ($this->file_retention_years ?: 6);

        return ($years >= 1 && $years <= 100) ? $years : 6;
    }

    public function defaultRetentionDate(): string
    {
        return now()->addYears($this->retentionYears())->toDateString();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    protected static function booted(): void
    {
        // Every firm owns an editable lawyer role from birth: the shared
        // template row must never be assigned, so it is provisioned here at
        // the single choke point all firm creation flows through (the
        // super-admin console, seeders and factories). Public signup is
        // closed. Idempotent by design.
        static::created(fn (Firm $firm) => ProvisionsFirmRoles::for($firm));
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function matters(): HasMany
    {
        return $this->hasMany(Matter::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function nextInvoiceNumber(): string
    {
        $number = str_pad($this->invoice_sequence, 4, '0', STR_PAD_LEFT);

        return "{$this->invoice_prefix}-".now()->year."-{$number}";
    }

    /**
     * Off unless a firm admin turns it on. Even then, the person who entered
     * a payment may approve it only when they are the firm's only approver.
     */
    public function allowsClientPaymentSelfApproval(): bool
    {
        $settings = $this->settings ?? [];

        return (bool) ($settings['allow_client_payment_self_approval'] ?? false);
    }

    /** Active people who may approve a client-account payment, including firm admins. */
    public function clientPaymentApproverCount(): int
    {
        return $this->users()
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $user->canApproveClientAccountPayments())
            ->count();
    }
}
