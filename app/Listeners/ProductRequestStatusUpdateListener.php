<?php

namespace App\Listeners;

use App\Events\ProductRequestStatusUpdateEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProductRequestStatusUpdateListener implements ShouldQueue
{
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(ProductRequestStatusUpdateEvent $event): void
    {
        $this->productRequestStatusUpdateNotification(
            key: $event->key,
            type: $event->type,
            lang: $event->lang,
            fcmToken: $event->fcmToken,
            businessModule: $event->businessModule(),
            productId: $event->productId,
        );
    }
}
