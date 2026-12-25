<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class OrderStatusChangedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly Model $order,
        public readonly string $orderStatus,
        public readonly string $historyUserType,
        public readonly int $actorId,
        public readonly ?string $cause,
    ) {}
}
