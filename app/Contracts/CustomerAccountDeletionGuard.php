<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullCustomerAccountDeletionGuard;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullCustomerAccountDeletionGuard::class)]
interface CustomerAccountDeletionGuard
{
    public function blockingReason(int $customerId): ?string;
}
