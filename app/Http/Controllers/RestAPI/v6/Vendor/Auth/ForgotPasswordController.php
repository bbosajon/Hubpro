<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor\Auth;

use App\Enums\AuthErrorCode;
use App\Enums\UserType;
use App\Events\OtpSmsEvent;
use App\Events\PasswordResetEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Vendor\Auth\OtpVerificationRequest;
use App\Http\Requests\Vendor\Auth\PasswordResetRequest;
use App\Http\Requests\Vendor\Auth\PasswordResetSubmitRequest;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\BusinessSettingService;
use App\Traits\OtpDeliveryTrait;
use Illuminate\Http\JsonResponse;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ForgotPasswordController extends BaseApiController
{
    use OtpDeliveryTrait;

    private const CHANNEL_EMAIL = 'email';

    private const CHANNEL_PHONE = 'phone';

    private const DEFAULT_MAX_OTP_HIT = 5;

    private const DEFAULT_RESEND_SECONDS = 60;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(
        private readonly VendorAuthService $vendorAuthService,
        private readonly PasswordResetService $passwordResetService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    #[ApiDoc(
        summary: 'Send a vendor password-reset OTP',
        description: 'The panel setting vendor_forgot_password_method decides the channel. With phone, an OTP is sent by SMS to the phone number on the vendor account. With email, a password reset link is mailed to the vendor and the password is set on that page; content.channel tells which one was used.',
        tag: 'Auth (Seller)',
        status: [404, 422, 429, 503],
        auth: false,
        guard: 'seller',
    )]
    public function forgotPassword(PasswordResetRequest $request): JsonResponse
    {
        $identity = $request['identity'];
        $seller = $this->vendorAuthService->findByIdentity(identity: $identity);

        if ($seller === null) {
            return $this->authError(
                config: config('response.account_not_found'),
                errorCode: AuthErrorCode::ACCOUNT_NOT_FOUND,
            );
        }

        $channel = $this->resetChannel();

        if ($channel === self::CHANNEL_EMAIL) {
            return $this->sendResetLink(seller: $seller, identity: $identity);
        }

        if ($seller->phone === null) {
            return $this->authError(
                config: config('response.account_phone_missing'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        $resendWait = $this->passwordResetService->secondsUntilResendAllowed(
            identity: $identity,
            userType: UserType::SELLER,
            resendSeconds: $this->resendSeconds(),
        );

        if ($resendWait > 0) {
            return $this->authThrottled(
                config: config('response.otp_resend_wait'),
                errorCode: AuthErrorCode::OTP_RESEND_WAIT,
                retryAfter: $resendWait,
            );
        }

        $otp = $this->passwordResetService->generateOtp();

        if (! $this->isOtpDelivered(event: new OtpSmsEvent(phone: $seller->phone, otp: $otp))) {
            return $this->authError(
                config: config('response.otp_send_failed'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        $this->passwordResetService->issueOtp(identity: $identity, userType: UserType::SELLER, token: $otp);

        return $this->responseFormatter(
            config: config('response.otp_sent'),
            content: ['channel' => self::CHANNEL_PHONE,
                'resend_after' => $this->resendSeconds(),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Verify a vendor password-reset OTP',
        tag: 'Auth (Seller)',
        status: [422, 429],
        auth: false,
        guard: 'seller',
    )]
    public function verifyOtp(OtpVerificationRequest $request): JsonResponse
    {
        $failure = $this->otpFailure(identity: $request['identity'], otp: $request['otp']);

        return $failure ?? $this->responseFormatter(config: config('response.otp_verified'));
    }

    #[ApiDoc(
        summary: 'Set a new vendor password',
        tag: 'Auth (Seller)',
        status: [404, 422, 429],
        auth: false,
        guard: 'seller',
    )]
    public function resetPassword(PasswordResetSubmitRequest $request): JsonResponse
    {
        $identity = $request['identity'];
        $failure = $this->otpFailure(identity: $identity, otp: $request['otp']);

        if ($failure !== null) {
            return $failure;
        }

        $seller = $this->vendorAuthService->findByIdentity(identity: $identity);

        if ($seller === null) {
            return $this->authError(
                config: config('response.account_not_found'),
                errorCode: AuthErrorCode::ACCOUNT_NOT_FOUND,
            );
        }

        $this->vendorAuthService->updatePassword(id: $seller->id, password: $request['password']);
        $this->vendorAuthService->revokeAccessToken(account: $seller);
        $this->passwordResetService->deleteByIdentity(identity: $identity, userType: UserType::SELLER);

        return $this->responseFormatter(config: config('response.password_changed'));
    }

    private function otpFailure(string $identity, string $otp): ?JsonResponse
    {
        $blocked = $this->passwordResetService->secondsUntilUnblocked(
            identity: $identity,
            userType: UserType::SELLER,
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
            userType: UserType::SELLER,
            token: $otp,
            maxAttempts: $this->maxOtpHit(),
            expirySeconds: $this->businessSettingService->getOtpExpirySeconds(),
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

    private function sendResetLink(mixed $seller, string $identity): JsonResponse
    {
        if (blank($seller->email)) {
            return $this->authError(
                config: config('response.account_email_missing'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        $resendWait = $this->passwordResetService->secondsUntilResendAllowed(
            identity: $identity,
            userType: UserType::SELLER,
            resendSeconds: $this->resendSeconds(),
        );

        if ($resendWait > 0) {
            return $this->authThrottled(
                config: config('response.otp_resend_wait'),
                errorCode: AuthErrorCode::OTP_RESEND_WAIT,
                retryAfter: $resendWait,
            );
        }

        if (! $this->businessSettingService->isMailActive()) {
            return $this->authError(
                config: config('response.otp_send_failed'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        $token = $this->passwordResetService->issueResetLinkToken(identity: $identity, userType: UserType::SELLER);
        $resetUrl = rtrim((string) config('app.url'), '/').route('vendor.auth.forgot-password.reset-password', ['token' => $token], false);

        $isDelivered = $this->isOtpDelivered(event: new PasswordResetEvent(email: $seller->email, data: [
            'userType' => 'vendor',
            'templateName' => 'forgot-password',
            'vendorName' => $seller->f_name,
            'subject' => translate('Password reset'),
            'title' => translate('Password reset'),
            'passwordResetURL' => $resetUrl,
        ]));

        if (! $isDelivered) {
            $this->passwordResetService->deleteByIdentity(identity: $identity, userType: UserType::SELLER);

            return $this->authError(
                config: config('response.otp_send_failed'),
                errorCode: AuthErrorCode::NOTIFICATION_CHANNEL_UNAVAILABLE,
            );
        }

        return $this->responseFormatter(
            config: config('response.password_reset_link_sent'),
            content: ['channel' => self::CHANNEL_EMAIL,
                'resend_after' => $this->resendSeconds(),
            ],
        );
    }

    private function resetChannel(): string
    {
        return $this->businessSettingService->getValueByType(
            type: 'vendor_forgot_password_method',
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
