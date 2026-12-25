<?php

namespace App\Listeners;

use App\Events\CustomerRegistrationEvent;
use App\Traits\EmailTemplateTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class CustomerRegistrationListener implements ShouldQueue
{
    use EmailTemplateTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(CustomerRegistrationEvent $event): void
    {
        $this->sendMail($event);
    }

    private function sendMail(CustomerRegistrationEvent $event): void
    {
        $email = $event->email;
        $data = $event->data;
        $this->sendingMailOrFail(sendMailTo: $email, userType: $data['userType'], templateName: $data['templateName'], data: $data, language: $this->findMailRecipientLanguage(userType: $data['userType'], email: $email));

    }
}
