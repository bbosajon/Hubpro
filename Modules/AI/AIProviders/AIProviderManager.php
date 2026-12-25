<?php

namespace Modules\AI\AIProviders;

use Illuminate\Support\Facades\RateLimiter;
use Modules\AI\app\Exceptions\AIProviderException;
use Modules\AI\app\Exceptions\ValidationException;
use Modules\AI\app\Models\AISetting;
use Modules\AI\app\Services\AIResponseValidatorService;
use Modules\AI\app\Services\AIUsageManagerService;
use Modules\AI\app\Traits\AIModuleManager;
use Modules\AI\app\Utils\CurrentAuthUser;

class AIProviderManager
{
    use AIModuleManager;

    private const DEMO_USAGE_LIMIT = 10;

    private const DEMO_USAGE_DECAY_SECONDS = 86400;

    protected array $providers;

    public function __construct(array $providers = [])
    {
        $this->providers = $providers;
    }

    public function getAvailableProviderObject()
    {
        $activeAiProvider = $this->getActiveAIProvider();
        foreach ($this->providers as $provider) {
            if ($activeAiProvider->ai_name === $provider->getName()) {
                $provider->setApiKey($activeAiProvider->api_key);
                $provider->setOrganization($activeAiProvider->organization_id);

                return $provider;
            }
        }

        throw new AIProviderException('No matching AI provider found.');
    }

    public function getActiveAIProvider(): AISetting
    {
        $provider = $this->getActiveAIProviderConfig();
        if (! $provider) {
            throw new AIProviderException('No active AI provider available at this moment.');
        }

        return $provider;
    }

    public function generate(string $prompt, ?string $imageUrl = null, array $options = []): string
    {
        $providerObject = $this->getAvailableProviderObject();
        $activeProvider = $this->getActiveAIProvider();
        $aiUsage = new AIUsageManagerService;
        $aiValidator = new AIResponseValidatorService;
        $isAdmin = CurrentAuthUser::isAdmin();
        $appMode = config('app.mode');
        $section = $options['section'] ?? '';

        if ($appMode === 'demo') {
            $ip = request()->header('x-forwarded-for');
            $cacheKey = 'demo_ip_usage_'.$ip;

            if (RateLimiter::tooManyAttempts($cacheKey, self::DEMO_USAGE_LIMIT)) {
                throw new ValidationException('Demo limit reached: You can only generate 10 times.');
            }

            RateLimiter::hit($cacheKey, self::DEMO_USAGE_DECAY_SECONDS);
        }

        $aiSettingLog = $aiUsage->getOrCreateLog($activeProvider);

        if (! $isAdmin) {
            $aiUsage->checkUsageLimits($aiSettingLog, $activeProvider, $imageUrl, $section);
        }
        $isProviderResponseCountable = true;

        try {
            $response = $providerObject->generate($prompt, $imageUrl);
        } catch (AIProviderException $exception) {
            if (! $exception->isFailedResponse()) {
                throw $exception;
            }
            $response = '';
            $isProviderResponseCountable = false;
        }

        if (! $isAdmin && $isProviderResponseCountable) {
            $aiUsage->incrementUsage($aiSettingLog, $imageUrl, $section);
        }

        $validatorMap = [
            'product_name' => 'validateProductTitle',
            'product_description' => 'validateProductDescription',
            'generate_product_title_suggestion' => 'validateProductKeyword',
            'general_setup' => 'validateProductGeneralSetup',
            'pricing_and_others' => 'validateProductPricingAndOthers',
            'variation_setup' => 'validateProductVariationSetup',
            'seo_section' => 'validateProductSeoContent',
            'generate_title_from_image' => 'validateImageResponse',
            'blog_title' => 'validateBlogTitle',
            'blog_description' => 'validateBlogDescription',
            'blog_seo_section' => 'validateBlogSeoContent',
            'blog_title_suggestion' => 'validateBlogKeyword',
            'generate_blog_title_from_image' => 'validateBlogImageResponse',
            'auction_title' => 'validateAuctionTitle',
            'auction_description' => 'validateAuctionDescription',
            'auction_general_setup' => 'validateAuctionGeneralSetup',
            'auction_shipping_policy' => 'validateAuctionShippingPolicy',
            'auction_info' => 'validateAuctionInfo',
            'auction_seo_section' => 'validateAuctionSeoContent',
            'auction_setup' => 'validateAuctionSetup',
            'wholesale_general_setup' => 'validateWholesaleGeneralSetup',
            'wholesale_variation_setup' => 'validateWholesaleVariationSetup',
            'wholesale_pricing_setup' => 'validateWholesalePricingSetup',
            'wholesale_faq' => 'validateWholesaleFaq',
        ];

        if ($section && isset($validatorMap[$section])) {
            $aiValidator->{$validatorMap[$section]}($response, $options['context'] ?? null);
        }

        return $response;
    }
}
