<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Enums\SessionKey;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Auth\LoginRequest;
use App\Services\New\Auth\AdminAuthService;
use App\Services\New\BusinessSettingService;
use App\Traits\CaptchaSessionTrait;
use Carbon\CarbonInterval;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LoginController extends Controller
{
    use CaptchaSessionTrait;

    private const CAPTCHA_PHRASE_LENGTH = 4;

    private const DEFAULT_MAX_LOGIN_HIT = 5;

    private const DEFAULT_BLOCK_SECONDS = 600;

    public function __construct(
        private readonly AdminAuthService $adminAuthService,
        private readonly BusinessSettingService $businessSettingService,
    ) {
        $this->middleware('guest:admin', ['except' => ['logout']]);
    }

    public function index(?Request $request, ?string $type = null): View
    {
        $loginTypes = [
            UserRole::ADMIN => getWebConfig(name: 'admin_login_url'),
            UserRole::EMPLOYEE => getWebConfig(name: 'employee_login_url'),
        ];

        $userType = array_search($type, $loginTypes);
        abort_if(! $userType, 404);

        $recaptchaBuilder = $this->issueCaptchaImage(sessionKey: SessionKey::ADMIN_RECAPTCHA_KEY, phraseLength: self::CAPTCHA_PHRASE_LENGTH);

        $recaptcha = getWebConfig(name: 'recaptcha');

        return view('admin-views.auth.login', compact('recaptchaBuilder', 'recaptcha'))->with(['role' => $userType]);
    }

    public function generateReCaptcha(): Response
    {
        $recaptchaBuilder = $this->issueCaptchaImage(sessionKey: SessionKey::ADMIN_RECAPTCHA_KEY, phraseLength: self::CAPTCHA_PHRASE_LENGTH);

        return response($recaptchaBuilder->get(), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    public function login(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $sessionKey = $request['role'] === UserRole::ADMIN ? SessionKey::ADMIN_RECAPTCHA_KEY : SessionKey::EMPLOYEE_RECAPTCHA_KEY;
        $result = $this->verifyCaptchaChallenge(request: $request, sessionKey: $sessionKey, action: 'login');

        if ($result && ! $result['status']) {
            return $this->loginRejected(request: $request, message: $result['message'], isDefaultCaptchaRequired: $result['fallback']);
        }

        $identity = $request['email'];
        $maxAttempts = $this->maxLoginHit();
        $blockSeconds = $this->loginBlockSeconds();

        $retryAfter = $this->adminAuthService->secondsUntilLoginAllowed(
            identity: $identity,
            account: null,
            maxAttempts: $maxAttempts,
            blockSeconds: $blockSeconds,
        );

        if ($retryAfter > 0) {
            return $this->loginRejected(
                request: $request,
                message: translate('Too many attempts. Please try again after :time', ['time' => CarbonInterval::seconds($retryAfter)->cascade()->forHumans()]),
            );
        }

        $admin = $this->adminAuthService->findByIdentity(identity: $identity);

        if (! $this->adminAuthService->verifyPassword(account: $admin, password: $request['password'])) {
            $this->adminAuthService->registerLoginFailure(
                identity: $identity,
                account: null,
                maxAttempts: $maxAttempts,
                blockSeconds: $blockSeconds,
            );

            return $this->credentialsRejected(request: $request);
        }

        if ($this->adminAuthService->accountStatusReason(account: $admin) !== null) {
            return $this->credentialsRejected(request: $request);
        }

        $expectedRole = $this->adminAuthService->loginRoleFor(account: $admin);

        if ($request['role'] !== $expectedRole) {
            return $this->loginRejected(
                request: $request,
                message: $expectedRole === UserRole::ADMIN
                    ? translate('Please login from the admin login page')
                    : translate('Please login from the employee login page'),
            );
        }

        auth('admin')->login($admin, (bool) $request['remember']);
        $this->adminAuthService->clearLoginFailures(identity: $identity, account: null);

        $dashboard = businessModuleDashboardUrl();

        return $request->expectsJson() || $request->ajax()
            ? response()->json(['redirect_url' => $dashboard])
            : redirect($dashboard);
    }

    public function logout(): RedirectResponse
    {
        $loginUrlKey = $this->adminAuthService->loginRoleFor(account: auth('admin')->user()) === UserRole::ADMIN
            ? 'admin_login_url'
            : 'employee_login_url';

        auth('admin')->logout();
        session()->invalidate();
        session()->flash('success', translate('Logged out successfully'));

        return redirect('login/'.getWebConfig(name: $loginUrlKey));
    }

    private function credentialsRejected(LoginRequest $request): RedirectResponse|JsonResponse
    {
        return $this->loginRejected(
            request: $request,
            message: translate('Credentials do not match or your account has been suspended'),
        );
    }

    private function loginRejected(LoginRequest $request, string $message, bool $isDefaultCaptchaRequired = false): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($isDefaultCaptchaRequired ? ['message' => $message, 'default_captcha_required' => true] : ['message' => $message], 422);
        }

        ToastMagic::error($message);

        return redirect()->back()->withInput($request->only('email', 'remember'));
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
