<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class VendorCommissionDueOfflinePaymentRequestedEvent
{
    use Dispatchable;

    public ?string $outcome = null;

    public float $amount = 0.0;

    public function __construct(
        public readonly int $sellerId,
        public readonly int $offlineMethodId,
        public readonly array $input,
    ) {}
}
