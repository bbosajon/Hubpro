<?php

namespace App\Services\BusinessModule;

use App\Contracts\VendorAccountDeletionGuard;

class NullVendorAccountDeletionGuard implements VendorAccountDeletionGuard
{
    public function blockingReason(int $sellerId): ?string
    {
        return null;
    }
}
