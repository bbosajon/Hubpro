<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class OrderDeliveredEvent
{
    use Dispatchable;

    public bool $notifiesPromoter = false;

    public function __construct(
        public readonly Model $order,
        public readonly string $historyUserType,
        public readonly int $actorId,
        public readonly string $receivedBy,
    ) {}
}
