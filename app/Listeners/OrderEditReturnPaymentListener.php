<?php

namespace App\Listeners;

use App\Events\OrderEditReturnPaymentEvent;
use App\Services\New\OrderService;
use App\Traits\EmailTemplateTrait;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class OrderEditReturnPaymentListener implements ShouldQueue
{
    use EmailTemplateTrait;
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    private const ORDER_RELATIONS = ['customer', 'seller.shop'];

    public string $queue = 'default';

    public function __construct(private readonly OrderService $orderService) {}

    public function handle(OrderEditReturnPaymentEvent $event): void
    {
        if ($event->notification) {
            $this->sendNotification($event);
        }
    }

    private function sendNotification(OrderEditReturnPaymentEvent $event): void
    {
        $orderId = $event->orderId();
        $order = $orderId === null ? null : $this->orderService->findInAnyBusinessModule(id: $orderId, relations: self::ORDER_RELATIONS);

        if ($order === null) {
            return;
        }

        $this->sendOrderNotification(key: $event->notification->key, type: $event->notification->type, order: $order);
    }
}
