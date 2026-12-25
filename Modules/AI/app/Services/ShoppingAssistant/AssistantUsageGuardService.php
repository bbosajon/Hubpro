<?php

namespace Modules\AI\app\Services\ShoppingAssistant;

use Illuminate\Support\Facades\RateLimiter;
use Modules\AI\app\Exceptions\UsageLimitException;
use Modules\AI\app\Services\AIUsageManagerService;
use Modules\AI\app\Services\New\AISettingService;
use Modules\AI\app\Utils\CurrentAuthUser;

class AssistantUsageGuardService
{
    private const DEMO_LIMIT = 10;

    private const DEMO_USAGE_DECAY_SECONDS = 86400;

    public function __construct(
        private readonly AIUsageManagerService $usage,
        private readonly AISettingService $aiSettingService,
    ) {}

    public function check(?string $imageUrl = null): ?array
    {
        if (strtolower((string) config('app.mode')) === 'demo') {
            return $this->checkDemoLimit();
        }

        if (CurrentAuthUser::isAdmin() || ! CurrentAuthUser::isCustomer()) {
            return null;
        }

        return $this->checkCustomerLimit(imageUrl: $imageUrl);
    }

    private function checkDemoLimit(): ?array
    {
        $ip = request()->header('x-forwarded-for') ?: request()->ip();
        $cacheKey = 'demo_ip_usage_'.$ip;

        if (RateLimiter::tooManyAttempts($cacheKey, self::DEMO_LIMIT)) {
            return [
                'reply' => translate('Demo limit reached. The assistant has limited uses.'),
                'intent' => 'blocked',
            ];
        }

        RateLimiter::hit($cacheKey, self::DEMO_USAGE_DECAY_SECONDS);

        return null;
    }

    private function checkCustomerLimit(?string $imageUrl): ?array
    {
        $provider = $this->aiSettingService->findBy(params: ['status' => 1]);
        if (! $provider) {
            return null;
        }

        $log = $this->usage->getOrCreateLog(activeProvider: $provider);

        try {
            $this->usage->checkUsageLimits(log: $log, provider: $provider, imageUrl: $imageUrl);
        } catch (UsageLimitException) {
            return [
                'reply' => translate('You have reached your usage limit for the shopping assistant'),
                'intent' => 'blocked',
            ];
        }

        $this->usage->incrementUsage(log: $log, imageUrl: $imageUrl);

        return null;
    }
}
