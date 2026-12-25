<?php

namespace App\Listeners;

use App\Events\OrderStatusChangedEvent;
use App\Services\New\OrderService;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class OrderStatusCancelCourierShipmentListener implements ShouldQueueAfterCommit
{
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function shouldQueue(OrderStatusChangedEvent $event): bool
    {
        return $event->orderStatus === OrderService::STATUS_CANCELED;
    }

    public function handle(OrderStatusChangedEvent $event): void
    {
        courierService()?->cancelForHostOrder(hostOrderReference: (string) $event->order->getKey());
    }
}
