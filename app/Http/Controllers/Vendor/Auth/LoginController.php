<?php

namespace App\Http\Controllers\Vendor\Auth;

use App\Enums\SessionKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\Auth\LoginRequest;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\BusinessSettingService;
use App\Services\New\VendorWalletService;
use App\Traits\CaptchaSessionTrait;
use Carbon\CarbonInterval;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class LoginController extends Controller
{
    use CaptchaSessionTrait;

    private const CAPTCHA_PHRASE_LENGTH = 4;

    private const DEFAULT_MAX_LOGIN_HIT = 5;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(
        private readonly VendorAuthService $vendorAuthService,
        private readonly VendorWalletService $sellerWalletService,
        private readonly BusinessSettingService $businessSettingService,
    ) {
        $this->middleware('guest:seller', ['except' => ['logout']]);
    }

    public function getLoginView(): View
    {
        $recaptchaBuilder = $this->issueCaptchaImage(sessionKey: SessionKey::VENDOR_RECAPTCHA_KEY, phraseLength: self::CAPTCHA_PHRASE_LENGTH);
        $recaptcha = getWebConfig(name: 'recaptcha');
        $isVendorRegistrationOpen = getWebConfig(name: 'business_mode') !== 'single' && (bool) getWebConfig(name: 'seller_registration');

        return view('vendor-views.auth.login', compact('recaptchaBuilder', 'recaptcha', 'isVendorRegistrationOpen'));
    }

    public function login(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $result = $this->verifyCaptchaChallenge(request: $request, sessionKey: SessionKey::VENDOR_RECAPTCHA_KEY, action: 'login');

        if ($result && ! $result['status']) {
            return $this->loginRejected(request: $request, message: $result['message'], isDefaultCaptchaRequired: $result['fallback']);
        }

        $identity = $request['email'];
        $maxAttempts = $this->maxLoginHit();
        $blockSeconds = $this->loginBlockSeconds();

        $vendor = $this->vendorAuthService->findByIdentity(identity: trim($identity));

        $retryAfter = $this->vendorAuthService->secondsUntilLoginAllowed(
            identity: $identity,
            account: $vendor,
            maxAttempts: $maxAttempts,
            blockSeconds: $blockSeconds,
        );

        if ($retryAfter > 0) {
            return $this->loginRejected(
                request: $request,
                message: translate('Too many attempts. Please try again after :time', ['time' => CarbonInterval::seconds($retryAfter)->cascade()->forHumans()]),
            );
        }

        if (! $this->vendorAuthService->verifyPassword(account: $vendor, password: $request['password'])) {
            $this->vendorAuthService->registerLoginFailure(
                identity: $identity,
                account: $vendor,
                maxAttempts: $maxAttempts,
                blockSeconds: $blockSeconds,
            );

            return $this->loginRejected(request: $request, message: translate('Your login details are not correct').'!');
        }

        $statusReason = $this->vendorAuthService->accountStatusReason(account: $vendor);

        if ($statusReason !== null) {
            return $this->loginRejected(request: $request, message: $this->accountStatusMessage(reason: $statusReason));
        }

        auth('seller')->login($vendor, (bool) $request['remember']);
        $this->vendorAuthService->clearLoginFailures(identity: $identity, account: $vendor);
        $this->sellerWalletService->createForSeller(sellerId: $vendor->id);

        ToastMagic::info(translate('Welcome to your dashboard').'.');

        return $this->loginAccepted(request: $request);
    }

    private function accountStatusMessage(string $reason): string
    {
        return match ($reason) {
            VendorAuthService::REASON_PENDING_APPROVAL => translate('Your account is in review. Please wait for admin approval'),
            VendorAuthService::REASON_SUSPENDED => translate('Your account is suspended'),
            VendorAuthService::REASON_REJECTED => translate('Your account has been rejected'),
            default => translate('This account is no longer approved'),
        };
    }

    private function loginAccepted(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $dashboard = businessModuleDashboardUrl();

        return $request->expectsJson() || $request->ajax()
            ? response()->json(['redirect_url' => $dashboard])
            : redirect($dashboard);
    }

    private function loginRejected(LoginRequest $request, string $message, bool $isDefaultCaptchaRequired = false): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($isDefaultCaptchaRequired ? ['message' => $message, 'default_captcha_required' => true] : ['message' => $message], 422);
        }

        ToastMagic::error($message);

        return back();
    }

    public function logout(): RedirectResponse
    {
        $vendor = auth('seller')->user();

        if ($vendor !== null) {
            $this->vendorAuthService->clearWebPushToken(id: $vendor->id);
        }

        auth('seller')->logout();
        session()->invalidate();

        ToastMagic::success(translate('Logged out successfully').'.');

        return redirect()->route('vendor.auth.login');
    }

    private function maxLoginHit(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'maximum_login_hit', default: self::DEFAULT_MAX_LOGIN_HIT);
    }

    private function loginBlockSeconds(): int
    {
        return (int) $this->businessSettingService->getValueByType(type: 'temporary_login_block_time', default: self::DEFAULT_BLOCK_SECONDS);
    }
}
