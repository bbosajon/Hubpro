<?php

namespace App\Listeners;

use App\Events\CustomerBlockedEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class CustomerBlockedPushListener implements ShouldQueue
{
    use InteractsWithQueue;
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'high';

    public function handle(CustomerBlockedEvent $event): void
    {
        $deliveries = [];

        foreach (array_unique(array_filter($event->deviceTokens)) as $deviceToken) {
            $deliveries[$deviceToken] = fn () => useContentLanguage($event->language, function () use ($deviceToken): void {
                $this->sendAccountBlockedPushOrFail(
                    fcmToken: $deviceToken,
                    title: translate('Account Blocked'),
                    body: translate('Your account has been blocked. Please contact support.'),
                );
            });
        }

        $this->deliverToEachRecipient(job: $this->job, deliveries: $deliveries);
    }
}
