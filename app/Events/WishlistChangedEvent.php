<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class WishlistChangedEvent
{
    use Dispatchable;

    public function __construct(public readonly array $productIds) {}
}
