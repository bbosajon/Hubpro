<?php

namespace App\Listeners;

use App\Events\MaintenanceModeNotificationEvent;
use App\Traits\EmailTemplateTrait;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class MaintenanceModeNotificationListener implements ShouldQueue
{
    use EmailTemplateTrait;
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(MaintenanceModeNotificationEvent $event): void
    {
        $this->sendNotification($event);
    }

    private function sendNotification(MaintenanceModeNotificationEvent $event): void
    {
        $data = $event->data;
        $this->sendPushMessageOrFail(message: [
            'message' => [
                'topic' => $data['topic'],
                'data' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                    'image' => $data['image'] ?? '',
                    'type' => (string) $data['type'],
                    'is_read' => '0',
                ],
            ],
        ]);
    }
}
