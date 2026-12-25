<?php

namespace App\Listeners;

use App\Events\CustomerRegisteredViaReferralEvent;
use App\Traits\PushNotificationTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendReferralRegistrationNotificationListener implements ShouldQueue
{
    use PushNotificationTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(CustomerRegisteredViaReferralEvent $event): void
    {
        $referralCustomer = $event->referralCustomer;
        $referrer = $event->referredBy;
        $fcmToken = $referrer?->cm_firebase_token ?? '';

        useContentLanguage($referrer?->app_language, function () use ($fcmToken): void {
            $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: [
                'title' => translate('Someone registered using your referral code!'),
                'description' => translate('You earn a reward when someone orders with your referral code.'),
                'order_id' => '',
                'deliveryman_charge' => '',
                'expected_delivery_date' => '',
                'image' => '',
                'type' => 'referral_code_used',
            ]);
        });

        $referralCustomer->registered_notify = 1;
        $referralCustomer->save();
    }
}
