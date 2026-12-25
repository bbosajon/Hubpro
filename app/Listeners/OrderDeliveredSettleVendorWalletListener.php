<?php

namespace App\Listeners;

use App\Events\OrderDeliveredEvent;
use App\Events\OrderSettlementRequestedEvent;

class OrderDeliveredSettleVendorWalletListener
{
    public function handle(OrderDeliveredEvent $event): void
    {
        if ($event->order['seller_id'] == null) {
            return;
        }

        event(new OrderSettlementRequestedEvent(order: $event->order, receivedBy: $event->receivedBy));
    }
}
