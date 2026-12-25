<?php

namespace App\Traits;

use App\Exceptions\OtpDeliveryFailedException;

trait OtpDeliveryTrait
{
    protected function isOtpDelivered(object $event): bool
    {
        try {
            event($event);
        } catch (OtpDeliveryFailedException $exception) {
            report($exception);

            return false;
        }

        return true;
    }

    protected function otpDeliveryFailedMessage(): string
    {
        return translate("Couldn't send the code, try again");
    }
}
