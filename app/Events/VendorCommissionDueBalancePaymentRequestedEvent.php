<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class VendorCommissionDueBalancePaymentRequestedEvent
{
    use Dispatchable;

    public ?string $outcome = null;

    public float $amountPaid = 0.0;

    public function __construct(public readonly int $sellerId) {}
}
