<?php

namespace App\Listeners;

use App\Events\PasswordResetEvent;
use App\Exceptions\OtpDeliveryFailedException;
use App\Traits\EmailTemplateTrait;
use Throwable;

class PasswordResetListener
{
    use EmailTemplateTrait;

    public function handle(PasswordResetEvent $event): void
    {
        $data = $event->data;

        try {
            $this->sendingMailOrFail(
                sendMailTo: $event->email,
                userType: $data['userType'],
                templateName: $data['templateName'],
                data: $data,
                language: $this->findMailRecipientLanguage(userType: $data['userType'], email: $event->email),
            );
        } catch (Throwable $exception) {
            throw new OtpDeliveryFailedException(message: 'Verification mail could not be sent', previous: $exception);
        }
    }
}
