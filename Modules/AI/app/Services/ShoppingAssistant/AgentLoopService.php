<?php

namespace Modules\AI\app\Services\ShoppingAssistant;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Modules\AI\AIProviders\AIProviderManager;

class AgentLoopService
{
    private const REPLY_CACHE_GROUPS = [CacheGroup::AI, CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::PROMOTIONS, CacheGroup::SHOPS, CacheGroup::WHOLESALE];

    private const CUSTOMER_SPECIFIC_TOOLS = ['add_to_cart', 'update_cart_quantity', 'go_to_checkout', 'recall_shown_products'];

    private const FIRST_TURN_REPLY_CACHE_KEY = 'shopping-assistant.first-turn-reply';

    private const FOLLOW_UP_REPLY_CACHE_KEY = 'shopping-assistant.follow-up-reply';

    public function __construct(
        private readonly ProductCollector $collector,
        private readonly CartActionCollector $cartAction,
        private readonly ImageAnalysisService $imageAnalysis,
        private readonly AIProviderManager $providerManager,
    ) {}

    public function run(
        array $history,
        string $newMessage,
        string $systemPrompt,
        array $tools,
        string $businessModule,
        ?string $imageUrl = null,
    ): array {
        $cacheKey = $this->resolveCacheKey(history: $history);
        $cacheParams = $this->resolveCacheParams(history: $history, newMessage: $newMessage, systemPrompt: $systemPrompt, imageUrl: $imageUrl, businessModule: $businessModule);

        if ($cached = AppCache::get(group: self::REPLY_CACHE_GROUPS, key: $cacheKey, params: $cacheParams)) {
            return $cached;
        }

        $this->collector->reset();
        $this->cartAction->reset();
        $this->configureProvider();

        $messages = $this->toMessageObjects(history: $history);

        $agent = new AnonymousAgent($systemPrompt, $messages, $tools);

        $prompt = $imageUrl
            ? $this->buildImageAwarePrompt(newMessage: $newMessage, imageUrl: $imageUrl)
            : $newMessage;

        $response = $agent->prompt($prompt);

        $result = [
            'reply' => $response->text,
            'products' => $this->collector->all(),
            'tools_used' => $this->collector->toolsUsed(),
            'actions' => $this->cartAction->all(),
        ];

        if ($this->isCustomerAgnosticTurn($result)) {
            AppCache::put(group: self::REPLY_CACHE_GROUPS, key: $cacheKey, value: $result, params: $cacheParams);
        }

        return $result;
    }

    private function isCustomerAgnosticTurn(array $result): bool
    {
        return empty($result['actions'])
            && array_intersect(self::CUSTOMER_SPECIFIC_TOOLS, $result['tools_used']) === [];
    }

    private function resolveCacheKey(array $history): string
    {
        return $history === [] ? self::FIRST_TURN_REPLY_CACHE_KEY : self::FOLLOW_UP_REPLY_CACHE_KEY;
    }

    private function resolveCacheParams(array $history, string $newMessage, string $systemPrompt, ?string $imageUrl, string $businessModule): array
    {
        $conversation = $history === [] ? '' : json_encode(array_slice($history, -6));

        return [
            'module' => $businessModule,
            'turn' => md5(implode('|', [
                app()->getLocale(),
                (string) session('currency_code', ''),
                md5($systemPrompt),
                $conversation,
                strtolower(trim($newMessage)),
                $imageUrl ?? '',
            ])),
        ];
    }

    private function buildImageAwarePrompt(string $newMessage, string $imageUrl): string
    {
        $analysis = $this->imageAnalysis->extractProductKeywords($imageUrl);

        $hasDetails = ! empty($analysis['keywords']) || ! empty($analysis['category']) || ! empty($analysis['attributes']);

        $parts = [$newMessage];

        if (! $hasDetails) {
            $parts[] = 'The uploaded image could not be analysed for product details. '
                .'Ask the customer to briefly describe the product they are looking for.';

            return implode("\n", $parts);
        }

        if (! empty($analysis['keywords'])) {
            $parts[] = 'Visible in image: '.implode(', ', $analysis['keywords']).'.';
        }

        if (! empty($analysis['category'])) {
            $parts[] = 'Category: '.$analysis['category'].'.';
        }

        if (! empty($analysis['attributes'])) {
            $attrs = collect($analysis['attributes'])
                ->map(fn ($v, $k) => "{$k}: {$v}")
                ->implode(', ');
            $parts[] = 'Attributes: '.$attrs.'.';
        }

        $parts[] = 'Call search_products now using these image details (use the product type/category as the query) '
            .'to find matching or similar products from the catalog.';

        return implode("\n", $parts);
    }

    private function configureProvider(): void
    {
        $setting = $this->providerManager->getActiveAIProvider();

        $providerName = match (strtolower($setting->ai_name)) {
            'claude', 'anthropic' => 'anthropic',
            default => 'openai',
        };

        config(["ai.providers.{$providerName}.key" => $setting->api_key]);
        config(['ai.default' => $providerName]);

        if ($setting->organization_id) {
            config(["ai.providers.{$providerName}.organization" => $setting->organization_id]);
        }
    }

    private function toMessageObjects(array $history): array
    {
        return collect($history)
            ->filter(fn ($m) => in_array($m['role'], ['user', 'assistant'], strict: true))
            ->map(fn ($m) => match ($m['role']) {
                'user' => new UserMessage($m['content']),
                'assistant' => new AssistantMessage($m['content']),
            })
            ->values()
            ->all();
    }
}
