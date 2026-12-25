<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class ProductPortfolioChangedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly int $productId,
        public readonly ?array $previousValues = [],
        public readonly int $stockChange = 0,
    ) {}
}
