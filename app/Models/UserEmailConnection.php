<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserEmailConnection extends Model
{
    use BelongsToFirm, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'firm_id', 'user_id', 'provider', 'email_address', 'display_name',
        'microsoft_user_id', 'tenant_id', 'access_token', 'refresh_token',
        'token_expires_at', 'scopes', 'connected_at', 'last_synced_at', 'last_error',
    ];

    protected $hidden = [
        'access_token', 'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function present(): array
    {
        return [
            'connected' => true,
            'email_address' => $this->email_address,
            'display_name' => $this->display_name,
            'connected_at' => $this->connected_at?->timezone('Europe/London')->format('d.m.Y'),
            'last_error' => $this->last_error,
        ];
    }
}
