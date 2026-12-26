<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class AmlVerification extends Model
{
    use BelongsToFirm, HasUuids, LogsActivity;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'contact_id', 'entity_type', 'company_number', 'ubo_notes',
        'id_document_type', 'id_document_reference', 'id_issued_at', 'id_expires_at',
        'document_id', 'proof_of_address_type', 'proof_of_address_date',
        'aml_risk_level', 'source_of_funds_notes', 'pep_sanctions_status',
        'pep_sanctions_checked_at', 'verification_status', 'verified_by', 'verified_at',
        'next_review_at', 'notes', 'external_provider', 'external_reference',
    ];

    protected function casts(): array
    {
        return [
            'id_issued_at' => 'date',
            'id_expires_at' => 'date',
            'proof_of_address_date' => 'date',
            'pep_sanctions_checked_at' => 'date',
            'verified_at' => 'datetime',
            'next_review_at' => 'date',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function effectiveStatus(): string
    {
        if ($this->verification_status === 'verified' && $this->id_expires_at && $this->id_expires_at->lt(now()->startOfDay())) {
            return 'expired';
        }

        return $this->verification_status;
    }

    public function daysUntilExpiry(): ?int
    {
        if (! $this->id_expires_at) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->id_expires_at, false);
    }

    public function expiringSoon(): bool
    {
        $days = $this->daysUntilExpiry();

        return $this->effectiveStatus() === 'verified' && $days !== null && $days >= 0 && $days <= 30;
    }

    public function present(): array
    {
        $status = $this->effectiveStatus();
        $days = $this->daysUntilExpiry();

        return [
            'id' => $this->id,
            'contact_id' => $this->contact_id,
            'entity_type' => $this->entity_type,
            'company_number' => $this->company_number,
            'ubo_notes' => $this->ubo_notes,
            'id_document_type' => $this->id_document_type,
            'id_document_reference' => $this->id_document_reference,
            'id_issued_at' => $this->id_issued_at?->format('Y-m-d'),
            'id_expires_at' => $this->id_expires_at?->format('Y-m-d'),
            'document_id' => $this->document_id,
            'document_name' => $this->document?->name,
            'proof_of_address_type' => $this->proof_of_address_type,
            'proof_of_address_date' => $this->proof_of_address_date?->format('Y-m-d'),
            'aml_risk_level' => $this->aml_risk_level,
            'source_of_funds_notes' => $this->source_of_funds_notes,
            'pep_sanctions_status' => $this->pep_sanctions_status,
            'pep_sanctions_checked_at' => $this->pep_sanctions_checked_at?->format('Y-m-d'),
            'verification_status' => $this->verification_status,
            'effective_status' => $status,
            'expiring_soon' => $this->expiringSoon(),
            'days_until_expiry' => $days,
            'verified_by_name' => $this->verifier?->full_name,
            'verified_at' => $this->verified_at?->timezone('Europe/London')->format('d.m.Y'),
            'next_review_at' => $this->next_review_at?->format('Y-m-d'),
            'notes' => $this->notes,
            'external_provider' => $this->external_provider,
            'external_reference' => $this->external_reference,
            'summary' => $this->summaryLabel(),
        ];
    }

    public function summaryLabel(): string
    {
        if ($this->effectiveStatus() === 'expired') {
            return 'Expired';
        }
        if ($this->expiringSoon()) {
            return 'Expiring in '.$this->daysUntilExpiry().'d';
        }
        if ($this->verification_status === 'verified') {
            return 'Verified · '.ucfirst($this->aml_risk_level).' risk';
        }
        if ($this->verification_status === 'failed') {
            return 'Failed';
        }
        if ($this->verification_status === 'pending') {
            return 'Pending';
        }

        return 'Not yet verified';
    }
}
