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
        'phone', 'email', 'website', 'timezone', 'default_hourly_rate',
        'invoice_prefix', 'invoice_sequence', 'vat_rate', 'payment_terms_days',
        'file_retention_years', 'invoice_reminders_enabled',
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
            'invoice_reminders_enabled' => 'boolean',
            'file_retention_years' => 'integer',
        ];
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
        // the single choke point all firm creation flows through (signup,
        // superadmin console, seeders, factories). Idempotent by design.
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
}
