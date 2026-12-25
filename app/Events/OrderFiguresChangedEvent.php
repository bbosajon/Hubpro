<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class OrderFiguresChangedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly array $orderDays = [],
        public readonly array $transactionDays = [],
        public readonly array $transactionOrderIds = [],
        public readonly array $orderIds = [],
        public readonly array $vendorIds = [],
    ) {}
}
