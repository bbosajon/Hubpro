<?php

namespace App\Listeners;

use App\Events\AddFundToWalletEvent;
use App\Traits\EmailTemplateTrait;
use App\Traits\QueuedNotificationListenerTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

class AddFundToWalletListener implements ShouldQueue
{
    use EmailTemplateTrait;
    use QueuedNotificationListenerTrait;

    public string $queue = 'default';

    public function handle(AddFundToWalletEvent $event): void
    {
        $this->sendMail($event);
    }

    private function sendMail(AddFundToWalletEvent $event): void
    {
        $email = $event->email;
        $data = $event->data;
        $this->sendingMailOrFail(sendMailTo: $email, userType: $data['userType'], templateName: $data['templateName'], data: $data, language: $this->findMailRecipientLanguage(userType: $data['userType'], email: $email));
    }
}
