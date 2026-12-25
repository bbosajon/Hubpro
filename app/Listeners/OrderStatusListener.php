<?php

namespace App\Listeners;

use App\Events\OrderStatusEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class OrderStatusListener implements ShouldQueue
{
    use InteractsWithQueue;
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'high';

    public function handle(OrderStatusEvent $event): void
    {
        $this->deliverToEachRecipient(
            job: $this->job,
            deliveries: $this->orderNotificationDeliveries(key: $event->key, type: $event->type, order: $event->order),
        );
    }
}
