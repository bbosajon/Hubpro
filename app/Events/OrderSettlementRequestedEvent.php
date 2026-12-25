<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class OrderSettlementRequestedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly Model $order,
        public readonly string $receivedBy,
    ) {}
}
