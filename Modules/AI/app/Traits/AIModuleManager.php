<?php

namespace Modules\AI\app\Traits;

use Modules\AI\app\Models\AISetting;
use Modules\AI\app\Services\New\AISettingService;

trait AIModuleManager
{
    public function getActiveAIProviderConfig(): ?AISetting
    {
        return app(AISettingService::class)->getActiveProvider();
    }
}
