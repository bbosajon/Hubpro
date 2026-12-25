<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class DeliveryManCashCollectedEvent
{
    use Dispatchable;

    public function __construct(public readonly array $collection) {}
}
