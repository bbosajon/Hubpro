<?php

namespace Tests\Feature\Concerns;

use App\Enums\LanguageList;
use App\Services\New\BusinessSettingService;

trait PinsActiveLanguages
{
    protected function activateLanguages(array $codes): void
    {
        $languages = collect(getWebConfig(name: 'language') ?? [])->keyBy('code');

        foreach ($codes as $code) {
            $languages[$code] = [
                ...($languages[$code] ?? [
                    'id' => (string) ($languages->count() + 1),
                    'name' => strtolower(LanguageList::find(code: $code)['name'] ?? $code),
                    'code' => $code,
                    'default' => false,
                ]),
                'status' => 1,
            ];
        }

        $businessSettingService = app(BusinessSettingService::class);
        $businessSettingService->updateOrInsert(params: ['type' => 'language'], data: ['value' => json_encode($languages->values()->all())]);
        $businessSettingService->updateOrInsert(params: ['type' => 'pnc_language'], data: ['value' => json_encode($languages->keys()->all())]);

        forgetWebConfig();
    }
}
