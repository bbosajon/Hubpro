<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class StockClearanceOfferChangedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly ?array $productIds = null,
    ) {}
}
