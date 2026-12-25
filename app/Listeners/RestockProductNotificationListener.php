<?php

namespace App\Listeners;

use App\Events\RestockProductNotificationEvent;
use App\Traits\EmailTemplateTrait;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class RestockProductNotificationListener implements ShouldQueue
{
    use EmailTemplateTrait;
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(RestockProductNotificationEvent $event): void
    {
        $this->sendNotification($event);
    }

    private function sendNotification(RestockProductNotificationEvent $event): void
    {
        $data = $event->data;
        $this->sendPushMessageOrFail(message: [
            'message' => [
                'topic' => $data['topic'],
                'data' => [
                    'title' => (string) $data['title'],
                    'product_id' => (string) ($data['product_id'] ?? ''),
                    'slug' => (string) ($data['slug'] ?? ''),
                    'body' => (string) $data['description'],
                    'image' => $data['image'] ?? '',
                    'type' => (string) ($data['type'] ?? ''),
                    'status' => (string) ($data['status'] ?? ''),
                    'route' => (string) ($data['route'] ?? ''),
                    'is_read' => '0',
                    ...$this->businessModulePayload(businessModule: (string) ($data['business_module'] ?? '')),
                ],
                'notification' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                ],
            ],
        ]);
    }
}
