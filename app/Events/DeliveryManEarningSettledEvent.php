<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class DeliveryManEarningSettledEvent
{
    use Dispatchable;

    public function __construct(public readonly array $settlement) {}
}
