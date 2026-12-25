<?php

namespace App\Observers;

use App\Events\OrderClosedWithoutDeliveryEvent;
use App\Models\Order;
use App\Services\New\OrderService;

class OrderClosingObserver
{
    public function updated(Order $order): void
    {
        if ($order->wasChanged('order_status') && in_array($order->order_status, OrderService::CLOSED_WITHOUT_DELIVERY_STATUSES, true)) {
            event(new OrderClosedWithoutDeliveryEvent(order: $order));
        }
    }
}
