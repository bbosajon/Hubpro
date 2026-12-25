<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class OrderEditDueWalletPaymentRequestedEvent
{
    use Dispatchable;

    public ?string $failureReason = null;

    public function __construct(
        public readonly int|string $orderId,
        public readonly int|string $customerId,
    ) {}
}
