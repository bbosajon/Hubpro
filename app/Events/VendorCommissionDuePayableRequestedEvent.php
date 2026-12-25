<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class VendorCommissionDuePayableRequestedEvent
{
    use Dispatchable;

    public float $orderDue = 0.0;

    public float $auctionDue = 0.0;

    public bool $isPaymentInReview = false;

    public function __construct(public readonly int $sellerId) {}

    public function totalDue(): float
    {
        return $this->orderDue + $this->auctionDue;
    }
}
