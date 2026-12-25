<?php

namespace App\Http\Controllers\Admin\ThirdParty;

use App\Enums\GlobalConstant;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\ThirdParty\SmsModule\ConnectionTestRequest;
use App\Http\Requests\Admin\Setting\ThirdParty\SmsModuleUpdateRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\FirebaseOtpService;
use App\Services\New\RecaptchaService;
use App\Services\New\SettingService;
use App\Services\New\SmsGatewayConnectionService;
use App\Traits\CaptchaSessionTrait;
use App\Traits\ConnectionTestResponseTrait;
use App\Utils\SMSModule;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

class SMSModuleController extends BaseController
{
    use CaptchaSessionTrait;
    use ConnectionTestResponseTrait;

    private const SMS_CONFIG_TYPE = 'sms_config';

    /** @var array<int, string> */
    private const SMS_GATEWAYS = [
        'releans', 'twilio', 'nexmo', '2factor', 'msg91', 'hubtel', 'paradox', 'signal_wire',
        '019_sms', 'viatech', 'global_sms', 'akandit_sms', 'sms_to', 'alphanet_sms',
    ];

    private const SMS_SETUP_ROUTE = 'sms_setup';

    private const RECAPTCHA_SESSION_KEY = 'adminSMSRecaptchaSessionKey';

    private const RECAPTCHA_ACTION = 'login';

    private const OTP_RANGE_START = 1111;

    private const OTP_RANGE_END = 9999;

    public function __construct(
        private readonly SettingService $settingService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly FirebaseOtpService $firebaseOtpService,
        private readonly SmsGatewayConnectionService $smsGatewayConnectionService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        return view('admin-views.third-party.sms-index', [
            'recaptcha' => getWebConfig(name: 'recaptcha'),
            'firebaseOtpVerification' => $this->businessSettingService->getValueByType(type: 'firebase_otp_verification'),
            'companyPhone' => $this->businessSettingService->getValueByType(type: 'company_phone'),
            'paymentGatewayPublishedStatus' => (int) (config('get_payment_publish_status') ?? 0),
            'smsGateways' => $this->sortGatewaysByCredentialCount(gateways: $this->settingService->getList(
                dataLimit: 'all',
                filters: ['settings_type' => self::SMS_CONFIG_TYPE, 'key_name' => GlobalConstant::DEFAULT_SMS_GATEWAYS],
            )),
            'paymentUrl' => $this->addonRouteUrl(name: self::SMS_SETUP_ROUTE),
        ]);
    }

    public function testConnection(ConnectionTestRequest $request): JsonResponse
    {
        if (config('app.mode') == 'demo') {
            return $this->connectionTestDemoResponse();
        }

        $gateway = (string) $request['gateway'];

        return $this->connectionTestResponse(
            result: $this->smsGatewayConnectionService->testGateway(gateway: $gateway, credentials: $request->credentials()),
            checkLabels: [
                SmsGatewayConnectionService::CHECK_CREDENTIALS => translate('Credentials accepted'),
                SmsGatewayConnectionService::CHECK_MESSAGING_SERVICE => translate('Messaging service found'),
                SmsGatewayConnectionService::CHECK_BALANCE => translate('Account has balance'),
                SmsGatewayConnectionService::CHECK_FIELDS => translate('Every required field is filled in'),
                SmsGatewayConnectionService::CHECK_PROVIDER => translate('Live check needs a real message'),
            ],
            successMessage: $this->smsGatewayConnectionService->isFormatOnlyGateway(gateway: $gateway)
                ? translate('The fields look complete. This gateway can only be checked by sending a message. Use Send test SMS after saving.')
                : translate('The SMS gateway accepted these credentials. No message was sent.'),
        );
    }

    public function update(SmsModuleUpdateRequest $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $this->storeGatewayCredential(gateway: $request['gateway'], mode: $request['mode'], status: (int) $request['status'], credential: $request->validated());

        if ($request['status'] == 1) {
            $this->deactivateOtherGateways(activeGateway: $request['gateway']);
        }

        ToastMagic::success(GATEWAYS_DEFAULT_UPDATE_200['message']);

        return back();
    }

    public function sendSMS(Request $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $recaptchaFailure = $this->recaptchaFailureMessage(request: $request);
        if ($recaptchaFailure !== null) {
            ToastMagic::error($recaptchaFailure);

            return back();
        }

        $delivery = $this->deliverSMS(phoneNumber: $request['phone'], recaptchaToken: $request['g-recaptcha-response']);

        $delivery['sent']
            ? ToastMagic::success(translate('SMS sent successfully'))
            : ToastMagic::error($delivery['error']);

        return redirect()->back();
    }

    /** @return array{sent: bool, error: ?string} */
    private function deliverSMS(mixed $phoneNumber, mixed $recaptchaToken): array
    {
        $firebaseOtpVerification = $this->businessSettingService->getValueByType(type: 'firebase_otp_verification') ?? [];

        if (! empty($firebaseOtpVerification['status'])) {
            $response = $this->firebaseOtpService->sendPhoneOtp(
                apiKey: (string) ($this->businessSettingService->getValueByType(type: 'fcm_credentials')['apiKey'] ?? ''),
                phoneNumber: (string) $phoneNumber,
                recaptchaToken: $recaptchaToken ?? Session::get('g-recaptcha-response'),
            );

            return [
                'sent' => $response['sent'],
                'error' => $response['sent'] ? null : ucfirst(strtolower((string) $response['error'])),
            ];
        }

        $response = SMSModule::sendCentralizedSMS($phoneNumber, rand(self::OTP_RANGE_START, self::OTP_RANGE_END));

        return [
            'sent' => $response == 'success',
            'error' => $response == 'success' ? null : translate('SMS send failed'),
        ];
    }

    private function recaptchaFailureMessage(Request $request): ?string
    {
        $result = $this->verifyCaptchaChallenge(
            request: $request,
            sessionKey: self::RECAPTCHA_SESSION_KEY,
            action: self::RECAPTCHA_ACTION,
            acceptsFirebaseToken: true,
        );

        if ($result['status']) {
            return null;
        }

        if ($result['fallback']) {
            return $result['message'];
        }

        return $result['challenge'] === RecaptchaService::CHALLENGE_RECAPTCHA
            ? $this->recaptchaReasonMessage(reason: $result['reason'])
            : translate('ReCAPTCHA failed');
    }

    private function recaptchaReasonMessage(?string $reason): string
    {
        return match ($reason) {
            RecaptchaService::REASON_VERIFICATION_FAILED => translate('ReCAPTCHA failed'),
            RecaptchaService::REASON_SCORE_TOO_LOW => translate('ReCAPTCHA score too low. Please try again'),
            RecaptchaService::REASON_ACTION_MISMATCH => translate('ReCAPTCHA Action Invalid'),
            default => translate('ReCAPTCHA verification failed'),
        };
    }

    /** @param  array<string, mixed>  $credential */
    private function storeGatewayCredential(string $gateway, mixed $mode, int $status, array $credential): void
    {
        $stored = $this->settingService->findBy(params: ['key_name' => $gateway, 'settings_type' => self::SMS_CONFIG_TYPE]);
        $data = [
            'key_name' => $gateway,
            'live_values' => $credential,
            'test_values' => $credential,
            'settings_type' => self::SMS_CONFIG_TYPE,
            'mode' => $mode,
            'is_active' => $status,
        ];

        $stored === null
            ? $this->settingService->create(data: $data)
            : $this->settingService->update(id: $stored->id, data: $data);
    }

    private function deactivateOtherGateways(string $activeGateway): void
    {
        foreach (self::SMS_GATEWAYS as $gateway) {
            if ($gateway === $activeGateway) {
                continue;
            }

            $stored = $this->settingService->findBy(params: ['key_name' => $gateway, 'settings_type' => self::SMS_CONFIG_TYPE]);

            if ($stored === null) {
                continue;
            }

            $credential = array_merge($stored['live_values'] ?? [], ['status' => 0]);

            $this->settingService->update(id: $stored->id, data: [
                'live_values' => $credential,
                'test_values' => $credential,
                'is_active' => 0,
            ]);
        }
    }

    private function sortGatewaysByCredentialCount(Collection $gateways): array
    {
        return $gateways
            ->sortBy(fn ($gateway) => count($gateway['live_values'] ?? []))
            ->values()
            ->all();
    }

    private function addonRouteUrl(string $name): string
    {
        foreach (config('addon_admin_routes') ?? [] as $routes) {
            foreach ($routes as $route) {
                if ($route['name'] === $name) {
                    return $route['url'];
                }
            }
        }

        return '';
    }
}
