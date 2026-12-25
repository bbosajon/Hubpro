<?php

namespace App\Http\Controllers\RestAPI\v6\Deliveryman\Auth;

use App\Enums\AuthErrorCode;
use App\Enums\UserType;
use App\Events\DeliverymanPasswordResetEvent;
use App\Events\OtpSmsEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Deliveryman\Auth\ForgotPasswordRequest;
use App\Http\Requests\Deliveryman\Auth\OtpVerificationRequest;
use App\Http\Requests\Deliveryman\Auth\PasswordResetRequest;
use App\Services\New\Auth\DeliverymanAuthService;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\BusinessSettingService;
use App\Traits\OtpDeliveryTrait;
use Illuminate\Http\JsonResponse;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ForgotPasswordController extends BaseApiController
{
    use OtpDeliveryTrait;

    private const CHANNEL_PHONE = 'phone';

    private const CHANNEL_EMAIL = 'email';

    private const DEFAULT_MAX_OTP_HIT = 5;

    private const DEFAULT_RESEND_SECONDS = 60;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(
        private readonly DeliverymanAuthService $deliverymanAuthService,
        private readonly PasswordResetService $passwordResetService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    #[ApiDoc(
        summary: 'Send a delivery-man password-reset OTP',
        description: 'identity is the email or the phone without its dialling code. country_code (with or without +) picks the delivery man stored under that code, or one saved without a code; send the same identity and country_code on verify-otp and reset. Without country_code a phone shared by more than one delivery man answers country_code_required_422. The OTP belongs to the delivery man found, not to the number typed.',
        tag: 'Auth (Delivery-man)',
        status: [404, 422, 429, 503],
        auth: false,
        guard: 'deliveryman',
    )]
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        if ($this->deliverymanAuthService->requiresCountryCode(identity: $request['identity'], countryCode: $request['country_code'])) {
            return $this->countryCodeRequired();
        }

        $deliveryMan = $this->deliverymanAuthService->findForPasswordReset(identity: $request['identity'], countryCode: $request['country_code']);

        if ($deliveryMan === null) {
            return $this->authError(
                config: config('response.account_not_found'),
                errorCode: AuthErrorCode::ACCOUNT_NOT_FOUND,
            );
        }

        $resetKey = $this->deliverymanAuthService->passwordResetKey(account: $deliveryMan);

        $resendWait = $this->passwordResetService->secondsUntilResendAllowed(
            identity: $resetKey,
            userType: UserType::DELIVERY_MAN,
            resendSeconds: $this->resendSeconds(),
        );

        if ($resendWait > 0) {
            return $this->authThrottled(
                config: config('response.otp_resend_wait'),
                errorCode: AuthErrorCode::OTP_RESEND_WAIT,
                retryAfter: $resendWait,
            );
        }

        $blocked = $this->passwordResetService->secondsUntilUnblocked(
            identity: $resetKey,
            userType: UserType::DELIVERY_MAN,
            blockSeconds: $this->blockSeconds(),
        );

        if ($blocked > 0) {
            return $this->authThrottled(
                config: config('response.otp_attempts_blocked'),
                errorCode: AuthErrorCode::OTP_BLOCKED,
                retryAfter: $blocked,
            );
        }

        $channel = $this->resetChannel();
        $otp = $this->passwordResetService->generateOtp();

        if (! $this->sendOtp(channel: $channel, deliveryMan: $deliveryMan, otp: $otp)) {
            return $this->authError(
                config: config('response.otp_send_failed'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        $this->passwordResetService->issueOtp(identity: $resetKey, userType: UserType::DELIVERY_MAN, token: $otp);

        return $this->responseFormatter(
            config: config('response.otp_sent'),
            content: ['channel' => $channel,
                'resend_after' => $this->resendSeconds(),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Verify a delivery-man password-reset OTP',
        description: 'Send the identity and country_code used on forgot. On success content.reset_token is a single-use token, valid for one hour, that PUT reset requires; the OTP itself is never accepted by reset.',
        tag: 'Auth (Delivery-man)',
        status: [422, 429],
        auth: false,
        guard: 'deliveryman',
    )]
    public function verifyOtp(OtpVerificationRequest $request): JsonResponse
    {
        if ($this->deliverymanAuthService->requiresCountryCode(identity: $request['identity'], countryCode: $request['country_code'])) {
            return $this->countryCodeRequired();
        }

        $deliveryMan = $this->deliverymanAuthService->findForPasswordReset(identity: $request['identity'], countryCode: $request['country_code']);

        if ($deliveryMan === null) {
            return $this->otpInvalid();
        }

        $resetKey = $this->deliverymanAuthService->passwordResetKey(account: $deliveryMan);
        $failure = $this->otpFailure(identity: $resetKey, otp: $request['otp']);

        if ($failure !== null) {
            return $failure;
        }

        return $this->responseFormatter(
            config: config('response.otp_verified'),
            content: ['reset_token' => $this->passwordResetService->issueResetLinkToken(identity: $resetKey, userType: UserType::DELIVERY_MAN)],
        );
    }

    #[ApiDoc(
        summary: 'Set a new delivery-man password',
        description: 'Send the identity and country_code used on forgot and the reset_token that verify-otp returned. The token is single use and resets only the delivery man it was issued for.',
        tag: 'Auth (Delivery-man)',
        status: [422, 429],
        auth: false,
        guard: 'deliveryman',
    )]
    public function resetPassword(PasswordResetRequest $request): JsonResponse
    {
        if ($this->deliverymanAuthService->requiresCountryCode(identity: $request['identity'], countryCode: $request['country_code'])) {
            return $this->countryCodeRequired();
        }

        $deliveryMan = $this->deliverymanAuthService->findForPasswordReset(identity: $request['identity'], countryCode: $request['country_code']);
        $resetKey = $deliveryMan === null ? null : $this->deliverymanAuthService->passwordResetKey(account: $deliveryMan);
        $reset = $resetKey === null ? null : $this->passwordResetService->findByIdentity(identity: $resetKey, userType: UserType::DELIVERY_MAN);

        if (! $this->passwordResetService->isResetTokenValid(reset: $reset, token: (string) $request['reset_token'])) {
            return $this->authError(
                config: config('response.password_reset_token_invalid'),
                errorCode: AuthErrorCode::RESET_TOKEN_INVALID,
            );
        }

        $this->deliverymanAuthService->updatePassword(id: $deliveryMan->id, password: $request['password']);
        $this->deliverymanAuthService->revokeAccessToken(account: $deliveryMan);
        $this->passwordResetService->deleteByIdentity(identity: $resetKey, userType: UserType::DELIVERY_MAN);

        return $this->responseFormatter(config: config('response.password_changed'));
    }

    private function otpInvalid(): JsonResponse
    {
        return $this->authError(
            config: config('response.otp_invalid'),
            errorCode: AuthErrorCode::OTP_INVALID,
        );
    }

    private function countryCodeRequired(): JsonResponse
    {
        return $this->authError(
            config: config('response.country_code_required'),
            errorCode: AuthErrorCode::COUNTRY_CODE_REQUIRED,
        );
    }

    private function otpFailure(string $identity, string $otp): ?JsonResponse
    {
        $blocked = $this->passwordResetService->secondsUntilUnblocked(
            identity: $identity,
            userType: UserType::DELIVERY_MAN,
            blockSeconds: $this->blockSeconds(),
        );

        if ($blocked > 0) {
            return $this->authThrottled(
                config: config('response.otp_attempts_blocked'),
                errorCode: AuthErrorCode::OTP_BLOCKED,
                retryAfter: $blocked,
            );
        }

        $reason = $this->passwordResetService->verifyOtp(
            identity: $identity,
            userType: UserType::DELIVERY_MAN,
            token: $otp,
            maxAttempts: $this->maxOtpHit(),
            expirySeconds: $this->businessSettingService->getOtpExpirySeconds(),
            blockSeconds: $this->blockSeconds(),
        );

        if ($reason === null) {
            return null;
        }

        $isExpired = $reason === PasswordResetService::REASON_OTP_EXPIRED;

        return $this->authError(
            errorCode: $isExpired ? AuthErrorCode::OTP_EXPIRED : AuthErrorCode::OTP_INVALID,
            config: config($isExpired ? 'response.otp_expired' : 'response.otp_invalid'),
        );
    }

    private function sendOtp(string $channel, mixed $deliveryMan, string $otp): bool
    {
        if ($channel === self::CHANNEL_EMAIL) {
            if ($deliveryMan->email === null || ! $this->businessSettingService->isMailActive()) {
                return false;
            }

            return $this->isOtpDelivered(event: new DeliverymanPasswordResetEvent(email: $deliveryMan->email, data: [
                'userType' => 'delivery-man',
                'templateName' => 'reset-password-verification',
                'deliveryManName' => $deliveryMan->f_name,
                'subject' => translate('OTP Verification for password reset'),
                'title' => translate('OTP Verification'),
                'verificationCode' => $otp,
            ]));
        }

        return $this->isOtpDelivered(event: new OtpSmsEvent(
            phone: $this->deliverymanAuthService->smsPhoneNumber(account: $deliveryMan),
            otp: $otp,
        ));
    }

    private function resetChannel(): string
    {
        return $this->businessSettingService->getValueByType(
            type: 'deliveryman_forgot_password_method',
            default: self::CHANNEL_PHONE,
        ) === self::CHANNEL_EMAIL ? self::CHANNEL_EMAIL : self::CHANNEL_PHONE;
    }

    private function maxOtpHit(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'maximum_otp_hit', default: self::DEFAULT_MAX_OTP_HIT);
    }

    private function resendSeconds(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'otp_resend_time', default: self::DEFAULT_RESEND_SECONDS);
    }

    private function blockSeconds(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'temporary_block_time', default: self::DEFAULT_BLOCK_SECONDS);
    }
}
