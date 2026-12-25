<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullVendorAccountDeletionGuard;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullVendorAccountDeletionGuard::class)]
interface VendorAccountDeletionGuard
{
    public function blockingReason(int $sellerId): ?string;
}
