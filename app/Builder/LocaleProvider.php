<?php

namespace App\Builder;

use App\Enums\LanguageList;
use Modules\Builder\app\Contracts\LocaleProvider as LocaleProviderContract;

class LocaleProvider implements LocaleProviderContract
{
    public function availableLanguages(): array
    {
        try {
            $languages = getWebConfig(name: 'language');

            if (! \is_array($languages) || empty($languages)) {
                return [self::baselineEnglish()];
            }

            return collect($languages)
                ->filter(fn ($language) => ! \array_key_exists('status', $language) || $language['status'])
                ->map(fn ($language) => [
                    'code' => $language['code'] ?? 'en',
                    'name' => $language['name'] ?? strtoupper((string) ($language['code'] ?? 'en')),
                    'native_name' => LanguageList::find(code: normalizeLanguageCode($language['code'] ?? 'en'))['native_name'] ?? null,
                    'direction' => $language['direction'] ?? 'ltr',
                    'default' => (bool) ($language['default'] ?? false),
                    'flag' => self::flagUrl(code: $language['code'] ?? 'en'),
                ])
                ->values()
                ->toArray();
        } catch (\Throwable) {
            return [self::baselineEnglish()];
        }
    }

    private static function baselineEnglish(): array
    {
        return [
            'code' => 'en',
            'name' => 'English',
            'native_name' => LanguageList::find(code: 'en')['native_name'] ?? 'English',
            'direction' => 'ltr',
            'default' => true,
            'flag' => self::flagUrl(code: 'en'),
        ];
    }

    private static function flagUrl(string $code): ?string
    {
        return getLanguageFlag(code: $code);
    }
}
