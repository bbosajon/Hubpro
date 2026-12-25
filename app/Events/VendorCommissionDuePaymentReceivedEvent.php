<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class VendorCommissionDuePaymentReceivedEvent
{
    use Dispatchable;

    public ?string $outcome = null;

    public function __construct(
        public readonly int $sellerId,
        public readonly float $orderAmount,
        public readonly float $auctionAmount,
        public readonly string $paymentMethod,
        public readonly ?string $reference = null,
        public readonly ?string $transactionRef = null,
        public readonly ?int $offlinePaymentId = null,
        public readonly ?int $reviewedBy = null,
    ) {}

    public function isOfflineApproval(): bool
    {
        return $this->offlinePaymentId !== null;
    }
}
