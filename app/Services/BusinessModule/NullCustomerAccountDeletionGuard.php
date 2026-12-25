<?php

namespace App\Services\BusinessModule;

use App\Contracts\CustomerAccountDeletionGuard;

class NullCustomerAccountDeletionGuard implements CustomerAccountDeletionGuard
{
    public function blockingReason(int $customerId): ?string
    {
        return null;
    }
}
