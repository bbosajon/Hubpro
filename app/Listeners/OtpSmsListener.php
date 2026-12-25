<?php

namespace App\Listeners;

use App\Events\OtpSmsEvent;
use App\Exceptions\OtpDeliveryFailedException;
use App\Utils\SMSModule;
use Throwable;

class OtpSmsListener
{
    public const GATEWAY_RESPONSE_FAILED = 'error';

    public const GATEWAY_RESPONSE_NOT_CONFIGURED = 'not_found';

    public function handle(OtpSmsEvent $event): void
    {
        try {
            $gatewayResponse = SMSModule::sendCentralizedSMS($event->phone, $event->otp);
        } catch (Throwable $exception) {
            throw new OtpDeliveryFailedException(message: 'OTP SMS gateway threw an error', previous: $exception);
        }

        if ($gatewayResponse === self::GATEWAY_RESPONSE_FAILED) {
            throw new OtpDeliveryFailedException(message: 'OTP SMS gateway reported a failure');
        }

        if ($gatewayResponse === self::GATEWAY_RESPONSE_NOT_CONFIGURED) {
            throw new OtpDeliveryFailedException(message: 'OTP SMS was not sent because no SMS gateway is active');
        }
    }
}
