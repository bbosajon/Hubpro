<?php

namespace App\Listeners;

use App\Events\CashCollectEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class CashCollectListener implements ShouldQueue
{
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(CashCollectEvent $event): void
    {
        $this->sendNotification($event);
    }

    public function sendNotification($event): void
    {
        $key = $event->key;
        $type = $event->type;
        $lang = $event->lang;
        $amount = $event->amount;
        $fcmToken = $event->fcmToken;
        $this->cashCollectNotification(key: $key, type: $type, lang: $lang, amount: $amount, fcmToken: $fcmToken);
    }
}
