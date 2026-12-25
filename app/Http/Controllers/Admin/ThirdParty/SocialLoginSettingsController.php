<?php

namespace App\Http\Controllers\Admin\ThirdParty;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\ThirdParty\AppleLoginUpdateRequest;
use App\Http\Requests\Admin\Setting\ThirdParty\SocialLogin\ConnectionTestRequest;
use App\Http\Requests\Admin\Setting\ThirdParty\SocialLoginUpdateRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\SocialProfileService;
use App\Traits\ConnectionTestResponseTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SocialLoginSettingsController extends BaseController
{
    use ConnectionTestResponseTrait;

    private const SOCIAL_LOGIN_SETTING_KEY = 'social_login';

    private const APPLE_LOGIN_SETTING_KEY = 'apple_login';

    private const WHATSAPP_SETTING_KEY = 'whatsapp';

    private const SERVICE_FILE_FORMAT = 'p8';

    /** @var array<string, string> */
    private const LOGIN_MEDIUM_LOGOS = [
        'google' => 'public/assets/back-end/img/google-logo.png',
        'facebook' => 'public/assets/back-end/img/facebook.png',
        'apple' => 'public/assets/back-end/img/apple.png',
    ];

    public function __construct(
        private readonly BusinessSettingService $businessSettingService,
        private readonly SocialProfileService $socialProfileService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $settings = $this->businessSettingService
            ->getList(dataLimit: 'all', filters: ['type' => [
                self::SOCIAL_LOGIN_SETTING_KEY,
                self::APPLE_LOGIN_SETTING_KEY,
                self::WHATSAPP_SETTING_KEY,
            ]])
            ->pluck('value', 'type');

        return view('admin-views.third-party.social-login.view', [
            'socialLoginServices' => $this->decodedSetting($settings, self::SOCIAL_LOGIN_SETTING_KEY),
            'appleLoginServices' => $this->decodedSetting($settings, self::APPLE_LOGIN_SETTING_KEY),
            'whatsapp' => $this->decodedSetting($settings, self::WHATSAPP_SETTING_KEY),
            'socialLoginLogos' => self::LOGIN_MEDIUM_LOGOS,
        ]);
    }

    public function update(SocialLoginUpdateRequest $request, string $service): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $this->businessSettingService->updateWhere(
            params: ['type' => self::SOCIAL_LOGIN_SETTING_KEY],
            data: ['value' => $this->getSocialLoginValue(
                credentials: $this->storedCredentials(type: self::SOCIAL_LOGIN_SETTING_KEY),
                data: $request->all(),
                service: $service,
            )],
        );

        ToastMagic::success(translate('Credential updated').' '.$service);

        return back();
    }

    public function updateAppleLogin(AppleLoginUpdateRequest $request, string $service): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $serviceFile = $request->file('service_file');
        $credentials = $this->storedCredentials(type: self::APPLE_LOGIN_SETTING_KEY);

        $this->businessSettingService->updateWhere(
            params: ['type' => self::APPLE_LOGIN_SETTING_KEY],
            data: ['value' => $this->getAppleLoginValue(
                credentials: $credentials,
                data: $request->all(),
                service: $service,
                serviceFile: $serviceFile === null ? null : $this->businessSettingService->replacePrivateFile(
                    oldFileName: $this->storedServiceFile(credentials: $credentials, service: $service),
                    directory: BusinessSettingService::APPLE_LOGIN_KEY_DIRECTORY,
                    format: self::SERVICE_FILE_FORMAT,
                    file: $serviceFile,
                ),
            )],
        );

        ToastMagic::success(translate('Credential updated').' '.$service);

        return back();
    }

    public function testConnection(ConnectionTestRequest $request, string $service): JsonResponse
    {
        if (config('app.mode') == 'demo') {
            return $this->connectionTestDemoResponse();
        }

        $checkLabels = [
            SocialProfileService::CHECK_KEY_FILE => translate('Key file can sign requests'),
            SocialProfileService::CHECK_CREDENTIALS => translate('Client ID and secret accepted'),
        ];

        $result = match ($service) {
            SocialProfileService::MEDIUM_GOOGLE => $this->socialProfileService->testGoogleCredentials(
                clientId: (string) $request['client_id'],
                clientSecret: (string) $request['client_secret'],
                redirectUri: route('customer.auth.service-callback', ['service' => $service]),
            ),
            SocialProfileService::MEDIUM_FACEBOOK => $this->socialProfileService->testFacebookCredentials(
                appId: (string) $request['client_id'],
                appSecret: (string) $request['client_secret'],
            ),
            SocialProfileService::MEDIUM_APPLE => $this->socialProfileService->testAppleCredentials(
                serviceId: (string) $request['client_id'],
                teamId: (string) $request['team_id'],
                keyId: (string) $request['key_id'],
                privateKey: $request->file('service_file')?->get(),
                redirectUri: (string) $request['redirect_url'],
            ),
        };

        if ($service === SocialProfileService::MEDIUM_APPLE) {
            $checkLabels[SocialProfileService::CHECK_CREDENTIALS] = translate('Apple accepted the service ID, team ID and key');
        }

        return $this->connectionTestResponse(
            result: $result,
            checkLabels: $checkLabels,
            successMessage: translate('The login provider accepted these credentials. Sign in once from the website to confirm the callback URL.'),
        );
    }

    /** @return array<int|string, mixed> */
    private function decodedSetting(Collection $settings, string $type): array
    {
        return json_decode((string) $settings->get($type), true) ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    private function storedCredentials(string $type): array
    {
        $storedValue = $this->businessSettingService->findBy(params: ['type' => $type])?->value;

        return json_decode((string) $storedValue, true) ?? [];
    }

    private function storedServiceFile(array $credentials, string $service): ?string
    {
        foreach ($credentials as $credential) {
            if (($credential['login_medium'] ?? null) === $service) {
                return $credential['service_file'] ?? null;
            }
        }

        return null;
    }

    private function getSocialLoginValue(array $credentials, array $data, string $service): string
    {
        foreach ($credentials as $index => $credential) {
            if (($credential['login_medium'] ?? null) !== $service) {
                continue;
            }

            $credentials[$index] = [
                'login_medium' => $service,
                'client_id' => $data['client_id'] ?? null,
                'client_secret' => $data['client_secret'] ?? null,
                'status' => 1,
            ];
        }

        return json_encode($credentials);
    }

    private function getAppleLoginValue(array $credentials, array $data, string $service, ?string $serviceFile): string
    {
        foreach ($credentials as $index => $credential) {
            if (($credential['login_medium'] ?? null) !== $service) {
                continue;
            }

            $credentials[$index] = [
                'login_medium' => $service,
                'client_id' => $data['client_id'] ?? null,
                'client_secret' => $data['client_secret'] ?? null,
                'status' => 1,
                'team_id' => $data['team_id'] ?? null,
                'key_id' => $data['key_id'] ?? null,
                'service_file' => $serviceFile ?? ($credential['service_file'] ?? null),
                'redirect_url' => $data['redirect_url'] ?? null,
            ];
        }

        return json_encode($credentials);
    }
}
