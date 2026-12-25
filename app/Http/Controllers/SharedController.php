<?php

namespace App\Http\Controllers;

use App\Http\Requests\Shared\Captcha\CodeRequest;
use App\Http\Requests\Shared\Captcha\SessionStoreRequest;
use App\Services\New\CustomerService;
use App\Services\New\VendorService;
use App\Traits\ActivationClass;
use App\Traits\CaptchaSessionTrait;
use App\Utils\Helpers;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Session;

class SharedController extends Controller
{
    use ActivationClass;
    use CaptchaSessionTrait;

    private const CAPTCHA_PHRASE_LENGTH = 4;

    public function __construct(
        private readonly VendorService $vendorService,
        private readonly CustomerService $customerService,
    ) {}

    public function getComponentView(): View
    {
        return view('layouts.admin.component');
    }

    public function getComponentSnippetsView(): View
    {
        return view('layouts.admin.component-snippets');
    }

    public function getLanguageState(): JsonResponse
    {
        return response()->json([
            'default_language' => getSystemDefaultLanguage(),
            'active_languages' => getActiveLanguageCodes(),
            'content_languages' => getContentLanguages(),
        ]);
    }

    public function changeLanguage(Request $request): JsonResponse
    {
        if (! isActiveLanguage(code: $request['language_code'])) {
            $inactiveLanguageMessage = translate('This language is no longer active, so it was not applied');
            ToastMagic::error($inactiveLanguageMessage);

            return response()->json(['message' => $inactiveLanguageMessage], 422);
        }

        $languageCode = resolveActiveLanguage(code: $request['language_code']);
        session()->forget('language_settings');
        Helpers::language_load();
        session()->put('local', $languageCode);
        Session::put('direction', getLanguageDirection($languageCode));
        $this->saveSignedInAppLanguage(languageCode: $languageCode);

        return response()->json(['message' => translate(':item changed successfully', ['item' => translate('Language')]).'.']);
    }

    private function saveSignedInAppLanguage(string $languageCode): void
    {
        if (auth('seller')->check()) {
            $this->vendorService->updateAppLanguage(id: auth('seller')->id(), language: $languageCode);
        }

        if (auth('customer')->check()) {
            $this->customerService->updateAppLanguage(id: auth('customer')->id(), language: $languageCode);
        }
    }

    public function getSessionRecaptchaCode(CodeRequest $request): JsonResponse
    {
        $sessionKey = (string) $request['sessionKey'];
        $code = app()->environment('local', 'testing') && session()->has($sessionKey) ? session($sessionKey) : '';

        return response()->json(['code' => is_string($code) ? $code : '']);
    }

    public function storeRecaptchaResponse(Request $request): JsonResponse
    {
        $response = $request->get('g_recaptcha_response', null);
        if ($response) {
            session()->put('g-recaptcha-response', $response);
        }

        return response()->json(['recaptcha' => $response]);
    }

    public function storeRecaptchaSession(SessionStoreRequest $request): Response
    {
        $recaptchaBuilder = $this->issueCaptchaImage(sessionKey: $request->validated('sessionKey'), phraseLength: self::CAPTCHA_PHRASE_LENGTH);

        return response($recaptchaBuilder->get(), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => 'Sat, 26 Jul 1997 05:00:00 GMT',
        ]);
    }

    public function getActivationCheckView(Request $request): View|RedirectResponse
    {
        $config = $this->getAddonsConfig();
        $adminPanel = $config['admin_panel'] ?? [];
        $status = ($this->is_local() || config('app.development_environment')) ? 1 : ($adminPanel['active'] ?? 0);

        return $status == 1 ? redirect(url('/')) : view('installation.activation-check');
    }

    public function activationCheck(Request $request): RedirectResponse
    {
        $response = $this->getRequestConfig(
            username: $request['username'],
            purchaseKey: $request['purchase_key'],
            softwareType: $request->get('software_type', base64_decode('cHJvZHVjdA==')),
            identifier: $request['email'],
        );

        if (! empty($response['errors'])) {
            foreach ($response['errors'] as $error) {
                $message = is_array($error) ? ($error[0] ?? 'Unknown error') : $error;
                ToastMagic::error($message);
            }

            return redirect()->back();
        }

        $this->updateActivationConfig(app: 'admin_panel', response: $response);

        return redirect(url('/'));
    }
}
