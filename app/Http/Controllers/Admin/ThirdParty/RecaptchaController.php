<?php

namespace App\Http\Controllers\Admin\ThirdParty;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\ThirdParty\Recaptcha\ConnectionTestRequest;
use App\Http\Requests\Admin\Setting\ThirdParty\RecaptchaUpdateRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\RecaptchaService;
use App\Traits\ConnectionTestResponseTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RecaptchaController extends BaseController
{
    use ConnectionTestResponseTrait;

    private const RECAPTCHA_SETTING_KEY = 'recaptcha';

    public function __construct(
        private readonly BusinessSettingService $businessSettingService,
        private readonly RecaptchaService $recaptchaService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $config = $this->businessSettingService->findBy(params: ['type' => self::RECAPTCHA_SETTING_KEY]);
        $savedSettings = json_decode((string) $config?->value, true) ?? [];
        $isCredentialsRejected = ($savedSettings['status'] ?? 0) == 1 && $this->recaptchaService->isCredentialsRejected(
            siteKey: (string) ($savedSettings['site_key'] ?? ''),
            secretKey: (string) ($savedSettings['secret_key'] ?? ''),
        );

        return view('admin-views.third-party.recaptcha-index', compact('config', 'isCredentialsRejected'));
    }

    public function update(RecaptchaUpdateRequest $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        if ($request['status'] == 1 && (empty($request['site_key']) || empty($request['secret_key']))) {
            ToastMagic::error(translate('Please provide the credentials for active'));

            return back();
        }

        $this->businessSettingService->updateOrInsert(
            params: ['type' => self::RECAPTCHA_SETTING_KEY],
            data: ['value' => $this->getRecaptchaValue(data: $request->all())],
        );

        if ($request['status'] == 1 && $this->isSavedKeysRejected(request: $request)) {
            ToastMagic::warning(translate('Saved, but Google rejected these keys. Visitors see the default captcha until the keys are fixed.'));

            return back();
        }

        ToastMagic::success(translate('Updated successfully'));

        return back();
    }

    public function testConnection(ConnectionTestRequest $request): JsonResponse
    {
        if (config('app.mode') == 'demo') {
            return $this->connectionTestDemoResponse();
        }

        $checkLabels = [
            RecaptchaService::CHECK_SITE_KEY => translate('Site key works on this website'),
            RecaptchaService::CHECK_SECRET_KEY => translate('Secret key accepted by Google'),
            RecaptchaService::CHECK_KEY_PAIR => translate('Site key and secret key belong together'),
            RecaptchaService::CHECK_DOMAIN => translate('This domain is allowed for the key'),
        ];

        if (blank($request['browser_probe_status'])) {
            return $this->connectionTestResponse(
                result: $this->recaptchaService->testSecretKey(secretKey: (string) $request['secret_key']),
                checkLabels: $checkLabels,
                successMessage: translate('The secret key works. The site key is checked when the reCAPTCHA loads on your website.'),
            );
        }

        $result = $this->testKeyPair(request: $request);

        if ($this->isTestingSavedKeys(request: $request)) {
            $this->recaptchaService->recordConnectionResult(siteKey: (string) $request['site_key'], secretKey: (string) $request['secret_key'], result: $result);
        }

        return $this->connectionTestResponse(
            result: $result,
            checkLabels: $checkLabels,
            successMessage: translate('Both keys work together on this website. No visitor was challenged.'),
        );
    }

    private function isSavedKeysRejected(RecaptchaUpdateRequest $request): bool
    {
        $isSiteKeyProbed = filled($request['browser_probe_status']);
        $result = $isSiteKeyProbed
            ? $this->testKeyPair(request: $request)
            : $this->recaptchaService->testSecretKey(secretKey: (string) $request['secret_key']);

        if (! $isSiteKeyProbed && $result['connected']) {
            return false;
        }

        return $this->recaptchaService->recordConnectionResult(siteKey: (string) $request['site_key'], secretKey: (string) $request['secret_key'], result: $result);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function testKeyPair(Request $request): array
    {
        return $this->recaptchaService->testKeyPair(
            secretKey: (string) $request['secret_key'],
            siteKeyProbeStatus: (string) $request['browser_probe_status'],
            token: $request['browser_probe_token'],
            expectedHostname: $request->getHost(),
        );
    }

    private function isTestingSavedKeys(Request $request): bool
    {
        $savedSettings = $this->businessSettingService->getValueByType(type: self::RECAPTCHA_SETTING_KEY, default: []);

        return is_array($savedSettings)
            && (string) ($savedSettings['site_key'] ?? '') === (string) $request['site_key']
            && (string) ($savedSettings['secret_key'] ?? '') === (string) $request['secret_key'];
    }

    /** @param  array<string, mixed>  $data */
    private function getRecaptchaValue(array $data): string
    {
        return json_encode([
            'status' => $data['status'] ?? 0,
            'site_key' => $data['site_key'] ?? null,
            'secret_key' => $data['secret_key'] ?? null,
        ]);
    }
}
