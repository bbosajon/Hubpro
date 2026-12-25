<?php

namespace App\Listeners;

use App\Enums\UserType;
use App\Events\CustomerVerificationOtpRequestedEvent;
use App\Events\EmailVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Services\New\Auth\VerificationService;
use App\Services\New\BusinessSettingService;
use App\Services\New\LoginSetupService;
use App\Services\New\SettingService;
use App\Traits\OtpDeliveryTrait;

class CustomerVerificationOtpListener
{
    use OtpDeliveryTrait;

    private const EMAIL_TEMPLATE = 'registration-verification';

    public function __construct(
        private readonly VerificationService $verificationService,
        private readonly SettingService $settingService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public function handle(CustomerVerificationOtpRequestedEvent $event): void
    {
        $resendSeconds = $this->businessSettingService->getOtpResendSeconds();

        $resendWait = $this->verificationService->secondsUntilResendAllowed(
            identity: $event->identity,
            resendSeconds: $resendSeconds,
        );

        if ($resendWait > 0) {
            $event->isSent = true;
            $event->resendAfter = $resendWait;

            return;
        }

        if (! $this->isChannelAvailable(channel: $event->channel)) {
            return;
        }

        $otp = $this->verificationService->generateOtp();

        if (! $this->sendOtp(event: $event, otp: $otp)) {
            return;
        }

        $this->verificationService->issueOtp(identity: $event->identity, token: $otp);

        $event->isSent = true;
        $event->resendAfter = $resendSeconds;
    }

    private function sendOtp(CustomerVerificationOtpRequestedEvent $event, string $otp): bool
    {
        if ($event->channel === LoginSetupService::CHANNEL_PHONE) {
            return $this->isOtpDelivered(event: new OtpSmsEvent(phone: $event->identity, otp: $otp));
        }

        return $this->isOtpDelivered(event: new EmailVerificationEvent(email: $event->identity, data: [
            'userType' => UserType::CUSTOMER,
            'templateName' => self::EMAIL_TEMPLATE,
            'userName' => $event->customerName,
            'subject' => translate('Email verification'),
            'title' => translate('Email verification'),
            'verificationCode' => $otp,
        ]));
    }

    private function isChannelAvailable(string $channel): bool
    {
        if ($channel === LoginSetupService::CHANNEL_PHONE) {
            return $this->settingService->hasCachedActiveSmsGateway();
        }

        if (($this->businessSettingService->getValueByType(type: BusinessSettingService::MAIL_CONFIG)['status'] ?? 0) == 1) {
            return true;
        }

        return ($this->businessSettingService->getValueByType(type: BusinessSettingService::MAIL_CONFIG_SENDGRID)['status'] ?? 0) == 1;
    }
}
