<?php

namespace Tests\Feature\AI\Concerns;

use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Modules\AI\app\Services\New\AISettingService;

trait PinsDefaultContentLanguage
{
    protected function pinContentLanguages(string $defaultCode, array $otherCodes = []): void
    {
        $languages = [];

        foreach ([$defaultCode, ...$otherCodes] as $index => $code) {
            $languages[] = [
                'id' => (string) ($index + 1),
                'name' => $code,
                'direction' => 'ltr',
                'code' => $code,
                'status' => 1,
                'default' => $code === $defaultCode,
            ];
        }

        $businessSettingService = app(BusinessSettingService::class);
        $businessSettingService->updateOrInsert(params: ['type' => 'language'], data: ['value' => json_encode($languages)]);
        $businessSettingService->updateOrInsert(params: ['type' => 'pnc_language'], data: ['value' => json_encode([$defaultCode, ...$otherCodes])]);

        forgetWebConfig();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    protected function activateClaudeProvider(): void
    {
        $aiSettingService = app(AISettingService::class);
        $aiSettingService->updateWhere(params: [['status', '=', 1]], data: ['status' => 0]);
        $aiSettingService->create(data: [
            'ai_name' => 'Claude',
            'api_key' => 'test-key',
            'generate_limit' => 100,
            'image_upload_limit' => 100,
            'status' => 1,
        ]);
    }
}
