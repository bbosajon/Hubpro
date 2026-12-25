<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class LoyaltyPointConversionRequestedEvent
{
    use Dispatchable;

    public ?Model $walletTransaction = null;

    public function __construct(
        public readonly int|string $customerId,
        public readonly int $point,
        public readonly float $exchangeRate,
    ) {}
}
