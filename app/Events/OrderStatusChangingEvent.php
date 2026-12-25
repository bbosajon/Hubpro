<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class OrderStatusChangingEvent
{
    use Dispatchable;

    public function __construct(
        public readonly Model $order,
        public readonly string $orderStatus,
        public readonly string $actorType,
        public readonly bool $allowStockShortage = false,
    ) {}
}
