<?php

namespace App\Services\CloudImport;

use App\Models\Firm;
use App\Models\User;

class CloudImportAccess
{
    public function firmEnabled(?Firm $firm): bool
    {
        return (bool) $firm?->fresh()?->cloud_import_enabled;
    }

    public function canUse(?User $user): bool
    {
        return $user !== null
            && $user->canUseCloudImport()
            && $this->firmEnabled($user->firm);
    }

    public function abortUnlessCanBrowse(User $user): void
    {
        abort_unless($user->canUseCloudImport(), 403);
        abort_unless($this->firmEnabled($user->firm), 403);
    }
}
