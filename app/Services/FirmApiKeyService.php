<?php

namespace App\Services;

use App\Models\FirmApiKey;
use App\Models\User;
use Illuminate\Support\Str;

class FirmApiKeyService
{
    /**
     * @return array{key: FirmApiKey, plain: string}
     */
    public function issue(User $user, string $name): array
    {
        $plain = 'flk_'.Str::lower(Str::random(40));

        $key = FirmApiKey::create([
            'firm_id' => $user->firm_id,
            'created_by_id' => $user->id,
            'name' => $name,
            'key_prefix' => substr($plain, 0, 12),
            'key_hash' => hash('sha256', $plain),
        ]);

        activity('import')
            ->causedBy($user)
            ->performedOn($key)
            ->withProperties(['name' => $name, 'prefix' => $key->key_prefix])
            ->log('Created a firm API key');

        return ['key' => $key, 'plain' => $plain];
    }

    public function revoke(FirmApiKey $key, User $user): void
    {
        if ($key->revoked_at) {
            return;
        }

        $key->forceFill([
            'revoked_at' => now(),
            'revoked_by_id' => $user->id,
        ])->save();

        activity('import')
            ->causedBy($user)
            ->performedOn($key)
            ->withProperties(['name' => $key->name, 'prefix' => $key->key_prefix])
            ->log('Revoked a firm API key');
    }

    public function findActive(string $plain): ?FirmApiKey
    {
        if ($plain === '' || ! str_starts_with($plain, 'flk_')) {
            return null;
        }

        return FirmApiKey::acrossAllFirms()
            ->where('key_hash', hash('sha256', $plain))
            ->whereNull('revoked_at')
            ->first();
    }
}
