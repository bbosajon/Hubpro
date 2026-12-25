<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Services\New\CustomerService;
use Illuminate\Http\RedirectResponse;

class LocaleController extends Controller
{
    public const SESSION_KEY = 'landing_local';

    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    public function switch(string $locale): RedirectResponse
    {
        $languageCode = normalizeLanguageCode($locale);

        if (in_array($languageCode, getActiveLanguageCodes(), true)) {
            session([self::SESSION_KEY => $languageCode]);

            if (auth('customer')->check()) {
                $this->customerService->updateAppLanguage(id: auth('customer')->id(), language: $languageCode);
            }
        }

        return redirect()->back();
    }
}
