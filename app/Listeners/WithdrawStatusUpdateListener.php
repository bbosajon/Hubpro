<?php

namespace App\Listeners;

use App\Events\WithdrawStatusUpdateEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class WithdrawStatusUpdateListener implements ShouldQueue
{
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(WithdrawStatusUpdateEvent $event): void
    {
        $this->sendNotification($event);
    }

    public function sendNotification($event): void
    {
        $key = $event->key;
        $type = $event->type;
        $lang = $event->lang;
        $status = $event->status;
        $fcmToken = $event->fcmToken;
        $this->withdrawStatusUpdateNotification(key: $key, type: $type, lang: $lang, status: $status, fcmToken: $fcmToken);
    }
}
