<?php

namespace App\Http\Controllers\Vendor\Auth;

use App\Enums\SessionKey;
use App\Enums\UserType;
use App\Events\OtpSmsEvent;
use App\Events\PasswordResetEvent;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Vendor\Auth\PasswordResetRequest;
use App\Http\Requests\Vendor\Profile\PasswordUpdateRequest;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\BusinessSettingService;
use App\Services\New\FirebaseOtpService;
use App\Services\New\SettingService;
use App\Traits\CaptchaSessionTrait;
use App\Traits\EmailTemplateTrait;
use App\Traits\OtpDeliveryTrait;
use App\Traits\SmsGateway;
use Carbon\CarbonInterval;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class ForgotPasswordController extends BaseController
{
    use CaptchaSessionTrait, EmailTemplateTrait, SmsGateway;
    use OtpDeliveryTrait;

    private const DEFAULT_MAX_OTP_HIT = 5;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(
        private readonly VendorAuthService $vendorAuthService,
        private readonly PasswordResetService $passwordResetService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly FirebaseOtpService $firebaseOtpService,
        private readonly SettingService $settingService,
    ) {
        $this->middleware('guest:seller', ['except' => ['logout']]);
    }

    public function index(?Request $request, ?string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        return $this->getForgotPasswordView();
    }

    public function getForgotPasswordView(): View
    {
        return view('vendor-views.auth.forgot-password.index');
    }

    public function getPasswordResetRequest(PasswordResetRequest $request): JsonResponse|RedirectResponse
    {
        session()->put(SessionKey::FORGOT_PASSWORD_IDENTIFY, $request['identity']);
        $verificationBy = getWebConfig('vendor_forgot_password_method') ?? 'phone';

        $result = $this->verifyCaptchaChallenge(request: $request, sessionKey: 'default_recaptcha_id_vendor_forgot_password', action: 'vendor_forgot_password', acceptsFirebaseToken: true);
        if ($result && ! $result['status']) {
            if ($request->ajax()) {
                return response()->json([
                    'error' => $result['message'],
                    'default_captcha_required' => $result['fallback'],
                ]);
            }
            ToastMagic::error($result['message']);

            return back();
        }

        if ($verificationBy == 'phone') {
            $blockedSeconds = $this->passwordResetService->secondsUntilUnblocked(
                identity: (string) $request['identity'],
                userType: UserType::SELLER,
                blockSeconds: $this->blockSeconds(),
            );

            if ($blockedSeconds > 0) {
                return $this->otpVerificationFailed(
                    request: $request,
                    message: translate('Please try again after :time', ['time' => CarbonInterval::seconds($blockedSeconds)->cascade()->forHumans()]),
                );
            }
        }

        if ($verificationBy == 'email') {
            $vendor = $this->vendorAuthService->findByIdentity(identity: $request['identity']);
            if (isset($vendor)) {
                $emailServicesSmtp = getWebConfig(name: 'mail_config');
                if ($emailServicesSmtp['status'] == 0) {
                    $emailServicesSmtp = getWebConfig(name: 'mail_config_sendgrid');
                }
                if ($emailServicesSmtp['status'] == 1) {
                    $token = $this->passwordResetService->issueResetLinkToken(identity: $request['identity'], userType: UserType::SELLER);
                    $resetUrl = rtrim((string) config('app.url'), '/').route('vendor.auth.forgot-password.reset-password', ['token' => $token], false);
                    $isDelivered = $this->isOtpDelivered(event: new PasswordResetEvent(email: $vendor['email'], data: [
                        'userType' => 'vendor',
                        'templateName' => 'forgot-password',
                        'vendorName' => $vendor['f_name'],
                        'subject' => translate('Password reset'),
                        'title' => translate('Password reset'),
                        'passwordResetURL' => $resetUrl,
                    ]));
                    if (! $isDelivered) {
                        if ($request->ajax()) {
                            return response()->json(['error' => $this->otpDeliveryFailedMessage()]);
                        }
                        ToastMagic::error($this->otpDeliveryFailedMessage());

                        return back();
                    }
                    if ($request->ajax()) {
                        return response()->json([
                            'verificationBy' => 'mail',
                            'success' => translate('OTP has been sent to your email address'),
                        ]);
                    }
                    ToastMagic::success(translate('OTP has been sent to your email address'));

                    return back();
                }
                $smsErrorMsg = translate('Something went wrong').' '.translate('Please try again after sometime');
                if ($request->ajax()) {
                    return response()->json(['error' => $smsErrorMsg]);
                }
                ToastMagic::error($smsErrorMsg);

                return back();
            }
        } elseif ($verificationBy == 'phone') {
            $vendor = $this->vendorAuthService->findByIdentity(identity: $request['identity']);
            if (isset($vendor)) {
                $response = 'not_found';
                $shouldSendSms = false;
                $smsErrorMsg = translate('Something went wrong').' '.translate('Please try again after sometime');
                $token = $this->passwordResetService->generateOtp();
                $firebaseSessionInfo = null;

                $firebaseOTPVerification = getWebConfig(name: 'firebase_otp_verification') ?? [];
                if ($firebaseOTPVerification && $firebaseOTPVerification['status']) {
                    $firebaseResponse = $this->firebaseOtpService->sendPhoneOtp(
                        apiKey: (string) (getWebConfig(name: 'fcm_credentials')['apiKey'] ?? ''),
                        phoneNumber: $request['identity'],
                        recaptchaToken: $request['g-recaptcha-response'] ?? session('g-recaptcha-response'),
                    );
                    if ($firebaseResponse['sent']) {
                        $firebaseSessionInfo = (string) $firebaseResponse['session_info'];
                        $response = 'success';
                    } elseif ($firebaseResponse['error'] !== null && $firebaseResponse['error'] !== FirebaseOtpService::CONNECTION_FAILED) {
                        $smsErrorMsg = $this->firebaseErrorMessage(error: $firebaseResponse['error']);
                    }
                } else {
                    $shouldSendSms = $this->settingService->hasCachedActiveSmsGateway();
                    $response = $shouldSendSms ? 'success' : 'not_found';
                    if ($this->passwordResetService->usesDevOtp()) {
                        $response = 'success';
                    }
                }

                if ($shouldSendSms && ! $this->isOtpDelivered(event: new OtpSmsEvent(phone: (string) $request['identity'], otp: (string) $token))) {
                    if ($request->ajax()) {
                        return response()->json(['error' => $this->otpDeliveryFailedMessage()]);
                    }
                    ToastMagic::error($this->otpDeliveryFailedMessage());

                    return back();
                }

                if ($firebaseSessionInfo === null) {
                    $this->passwordResetService->issueOtp(identity: $request['identity'], userType: UserType::SELLER, token: (string) $token);
                } else {
                    $this->passwordResetService->issueFirebaseSession(identity: $request['identity'], userType: UserType::SELLER, sessionInfo: $firebaseSessionInfo);
                }

                if ($this->passwordResetService->usesDevOtp()) {
                    if ($request->ajax()) {
                        return response()->json([
                            'verificationBy' => 'phone',
                            'redirectRoute' => route('vendor.auth.forgot-password.otp-verification'),
                            'success' => translate('Check your phone').', '.translate('Password reset otp sent'),
                        ]);
                    }
                    ToastMagic::success(translate('Check your phone').', '.translate('Password reset otp sent'));

                    return redirect()->route('vendor.auth.forgot-password.otp-verification');
                }

                if ($response === 'not_found') {
                    if ($request->ajax()) {
                        return response()->json([
                            'error' => $smsErrorMsg,
                        ]);
                    }
                    ToastMagic::error($smsErrorMsg);

                    return back();
                }

                if ($request->ajax()) {
                    return response()->json([
                        'verificationBy' => 'phone',
                        'redirectRoute' => route('vendor.auth.forgot-password.otp-verification'),
                        'success' => translate('Check your phone').', '.translate('Password reset otp sent'),
                    ]);
                }
                ToastMagic::success(translate('Check your phone').', '.translate('Password reset otp sent'));

                return redirect()->route('vendor.auth.forgot-password.otp-verification');
            }
        }
        if ($request->ajax()) {
            return response()->json([
                'error' => translate('No such user found').'!!',
            ]);
        }
        ToastMagic::error(translate('No such user found'));

        return back();
    }

    public function getOTPVerificationView(): View
    {
        return view('vendor-views.auth.forgot-password.verify-otp-view');
    }

    public function submitOTPVerificationCode(Request $request): RedirectResponse|JsonResponse
    {
        $identity = (string) session(SessionKey::FORGOT_PASSWORD_IDENTIFY);
        $otpCode = (string) (is_array($request['token']) ? implode('', $request['token']) : $request['token']);

        $blockedSeconds = $this->passwordResetService->secondsUntilUnblocked(
            identity: $identity,
            userType: UserType::SELLER,
            blockSeconds: $this->blockSeconds(),
        );

        if ($blockedSeconds > 0) {
            return $this->otpVerificationFailed(
                request: $request,
                message: translate('Please try again after :time', ['time' => CarbonInterval::seconds($blockedSeconds)->cascade()->forHumans()]),
            );
        }

        $verificationData = $this->passwordResetService->findByIdentity(identity: $identity, userType: UserType::SELLER);
        $firebaseOTPVerification = getWebConfig(name: 'firebase_otp_verification') ?? [];

        if ($firebaseOTPVerification && $firebaseOTPVerification['status']) {
            if ($verificationData === null || $verificationData->expires_at !== null) {
                return $this->otpVerificationFailed(request: $request, message: translate('Invalid otp'));
            }

            $firebaseVerify = $this->firebaseOtpService->verifyPhoneOtp(
                apiKey: (string) (getWebConfig(name: 'fcm_credentials')['apiKey'] ?? ''),
                sessionInfo: (string) $verificationData['token'],
                phoneNumber: (string) $verificationData['identity'],
                code: $otpCode,
            );

            if ($firebaseVerify['error'] === FirebaseOtpService::CONNECTION_FAILED) {
                return $this->otpVerificationFailed(
                    request: $request,
                    message: translate('Something went wrong').' '.translate('Please try again after sometime'),
                );
            }

            if (! $firebaseVerify['verified']) {
                $this->passwordResetService->registerOtpFailure(
                    identity: $identity,
                    userType: UserType::SELLER,
                    maxAttempts: $this->maxOtpHit(),
                );

                return $this->otpVerificationFailed(request: $request, message: translate('Invalid otp'));
            }
        } else {
            $reason = $this->passwordResetService->verifyOtp(
                identity: $identity,
                userType: UserType::SELLER,
                token: $otpCode,
                maxAttempts: $this->maxOtpHit(),
                expirySeconds: $this->businessSettingService->getOtpExpirySeconds(),
                blockSeconds: $this->blockSeconds(),
            );

            if ($reason !== null) {
                return $this->otpVerificationFailed(
                    request: $request,
                    message: $reason === PasswordResetService::REASON_OTP_EXPIRED
                        ? translate('This OTP has expired. Please ask for a new one')
                        : translate('Invalid otp'),
                );
            }
        }

        $redirectUrl = route('vendor.auth.forgot-password.reset-password', [
            'token' => $this->passwordResetService->issueResetLinkToken(identity: $identity, userType: UserType::SELLER),
        ]);

        return $request->ajax() ? response()->json(['redirectRoute' => $redirectUrl]) : redirect($redirectUrl);
    }

    private function otpVerificationFailed(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->ajax()) {
            return response()->json(['error' => $message]);
        }

        ToastMagic::error($message);

        return redirect()->back();
    }

    public function getPasswordResetView(Request $request): View|RedirectResponse
    {
        $passwordResetData = $this->passwordResetService->findByResetToken(token: (string) $request['token'], userType: UserType::SELLER);
        if (isset($passwordResetData) && ! $this->passwordResetService->isLinkTokenExpired(reset: $passwordResetData)) {
            $token = $request['token'];

            return view('vendor-views.auth.forgot-password.reset-password-view', compact('token'));
        }
        ToastMagic::error(translate('Invalid URL'));

        return redirect()->route('vendor.auth.login');
    }

    public function resetPassword(PasswordUpdateRequest $request): JsonResponse|RedirectResponse
    {
        $passwordResetData = $this->passwordResetService->findByResetToken(token: (string) $request['reset_token'], userType: UserType::SELLER);
        if ($passwordResetData && ! $this->passwordResetService->isLinkTokenExpired(reset: $passwordResetData)) {
            $vendor = $this->vendorAuthService->findByIdentity(identity: $passwordResetData['identity']);
            $this->vendorAuthService->updatePassword(id: $vendor['id'], password: $request['password']);
            $this->vendorAuthService->revokeAccessToken(account: $vendor);
            $this->passwordResetService->delete(id: $passwordResetData['id']);
            if ($request->ajax()) {
                return response()->json([
                    'passwordUpdate' => 1,
                    'success' => translate(':item reset successfully', ['item' => translate('Password')]),
                    'redirectRoute' => route('vendor.auth.login'),
                ]);
            }
            ToastMagic::success(translate(':item reset successfully', ['item' => translate('Password')]));

            return redirect()->route('vendor.auth.login');
        }

        if ($request->ajax()) {
            return response()->json(['error' => translate('Invalid URL')]);
        }
        ToastMagic::error(translate('Invalid URL'));

        return back();
    }

    private function maxOtpHit(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'maximum_otp_hit', default: self::DEFAULT_MAX_OTP_HIT);
    }

    private function blockSeconds(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'temporary_block_time', default: self::DEFAULT_BLOCK_SECONDS);
    }

    private function firebaseErrorMessage(string $error): string
    {
        return match (strtoupper(trim(explode(':', $error)[0]))) {
            'INVALID_PHONE_NUMBER', 'MISSING_PHONE_NUMBER', 'TOO_SHORT', 'TOO_LONG' => translate('Invalid phone number'),
            'QUOTA_EXCEEDED', 'TOO_MANY_ATTEMPTS_TRY_LATER' => translate('Too many attempts'),
            'CAPTCHA_CHECK_FAILED' => translate('Captcha verification failed'),
            default => translate('Something went wrong'),
        };
    }
}
