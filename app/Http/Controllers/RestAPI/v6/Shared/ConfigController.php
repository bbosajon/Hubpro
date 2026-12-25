<?php

namespace App\Http\Controllers\RestAPI\v6\Shared;

use App\Contracts\WholesaleConfigurationProvider;
use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Shared\BusinessPageResource;
use App\Http\Resources\V6\Shared\ConfigurationResource;
use App\Http\Resources\V6\Shared\HelpTopicResource;
use App\Http\Resources\V6\Shared\LanguageResource;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessPageService;
use App\Services\New\ColorService;
use App\Services\New\CurrencyService;
use App\Services\New\HelpTopicService;
use App\Services\New\Language\LanguageService;
use App\Services\New\MaintenanceModeService;
use App\Services\New\SettingService;
use App\Services\New\ShippingTypeService;
use App\Services\New\TagService;
use App\Services\New\ThemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AI\app\Services\New\AISettingService;
use Modules\ApiPlayground\app\Attributes\ApiDoc;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;

class ConfigController extends BaseApiController
{
    private const POPULAR_TAG_LIMIT = 15;

    private const TAX_MODULE = 'TaxModule';

    private const WHOLESALE_MODULE = 'Wholesale';

    private const MODULES = [
        'ai' => 'AI',
        'auction' => 'Auction',
        'blog' => 'Blog',
        'builder' => 'Builder',
        'courier' => 'Courier',
        'tax_module' => self::TAX_MODULE,
        'wholesale' => self::WHOLESALE_MODULE,
    ];

    private const MAINTENANCE_SYSTEMS = [
        MaintenanceModeService::SYSTEM_USER_APP,
        MaintenanceModeService::SYSTEM_USER_WEBSITE,
        MaintenanceModeService::SYSTEM_VENDOR_APP,
        MaintenanceModeService::SYSTEM_DELIVERYMAN_APP,
        MaintenanceModeService::SYSTEM_VENDOR_PANEL,
    ];

    private const PAYLOAD_CACHE_KEY = 'config.payload';

    public function __construct(
        private readonly BusinessPageService $businessPageService,
        private readonly HelpTopicService $helpTopicService,
        private readonly CurrencyService $currencyService,
        private readonly ColorService $colorService,
        private readonly TagService $tagService,
        private readonly LanguageService $languageService,
        private readonly SettingService $settingService,
        private readonly ShippingTypeService $shippingTypeService,
        private readonly MaintenanceModeService $maintenanceModeService,
        private readonly ThemeService $themeService,
        private readonly SystemTaxSetupService $systemTaxSetupService,
        private readonly AISettingService $aiSettingService,
        private readonly WholesaleConfigurationProvider $wholesaleConfigurationProvider,
    ) {}

    #[ApiDoc(
        summary: 'Storefront configuration',
        description: 'Grouped storefront configuration the apps boot with: company, theme, business, currency, languages (active ones, default first), vendor, commission, order, shipping, payment, wallet, loyalty point, referral, authentication, maintenance, app versions, in-house shop, tax, AI, media, urls, modules (every module keyed by name with its active status), auction (null when the Auction addon is not published) and wholesale (null when the Wholesale addon is not published). media.storage_base_url is the public base URL of the active storage: the S3 bucket URL when S3 storage is on, otherwise the local storage URL. base_urls.digital_product is kept for the response shape only: digital files are on private storage, so the folder is empty once digital-files:move-to-private has run; download through the signed path the order and product payloads return.',
        tag: 'Config',
    )]
    public function configuration(): JsonResponse
    {
        $configuration = AppCache::remember(
            group: [CacheGroup::SETTINGS, CacheGroup::ATTRIBUTES, CacheGroup::TAXONOMY, CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::CONTENT, CacheGroup::SHIPPING, CacheGroup::WHOLESALE],
            key: self::PAYLOAD_CACHE_KEY,
            params: ['locale' => app()->getLocale(), 'theme' => theme_root_path()],
            build: fn (): array => ConfigurationResource::make([
                'currencies' => $this->currencyService->getList(dataLimit: 'all'),
                'colors' => $this->colorService->getList(dataLimit: 'all'),
                'popularTags' => $this->tagService->getList(dataLimit: self::POPULAR_TAG_LIMIT, page: 1, sortBy: TagService::SORT_POPULAR)->getCollection(),
                'languages' => $this->languageService->getDefaultFirstList(filters: ['status' => 1]),
                'paymentGateways' => $this->settingService->getCachedActivePaymentGateways(),
                'inHouseShippingType' => $this->shippingTypeService->resolveTypeForSeller(sellerId: ShippingTypeService::ADMIN_SELLER_ID),
                'systemTax' => $this->systemTaxSetupService->getCachedSystemTaxConfig(includeTaxVatList: false, businessModule: BusinessModule::RETAIL)['SystemTaxVat'],
                'isAiProviderActive' => $this->aiSettingService->getCachedActiveProviderSummary() !== null,
                'maintenance' => null,
                'themePanelVersion' => $this->themeService->find(id: theme_root_path())['comfortable_panel_version'] ?? '',
                'inHouseShop' => getInHouseShopConfig(),
                'modules' => array_map(fn (string $moduleName): bool => addon_published_status(moduleName: $moduleName), self::MODULES),
                'wholesale' => $this->wholesaleConfigurationProvider->configuration(),
            ])->resolve(),
        );

        $configuration['maintenance'] = $this->maintenanceConfiguration();

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: $configuration,
        );
    }

    /** @return array{status: bool, systems: array<string, bool>, message: array<string, mixed>, duration: array<string, mixed>} */
    private function maintenanceConfiguration(): array
    {
        $messages = $this->maintenanceModeService->getMessages();
        $duration = $this->maintenanceModeService->getDuration();

        return [
            'status' => $this->isAnySystemUnderMaintenance(),
            'systems' => array_map('boolval', $this->maintenanceModeService->getSelectedSystems()),
            'message' => [
                'title' => $messages['maintenance_message'] ?? null,
                'body' => $messages['message_body'] ?? null,
                'show_business_number' => (bool) ($messages['business_number'] ?? 0),
                'show_business_email' => (bool) ($messages['business_email'] ?? 0),
            ],
            'duration' => [
                'type' => $duration['maintenance_duration'] ?? null,
                'start_date' => $duration['start_date'] ?? null,
                'end_date' => $duration['end_date'] ?? null,
            ],
        ];
    }

    #[ApiDoc(
        summary: 'Business page list',
        tag: 'Config',
        query: ['type' => 'nullable|string|in:default,pages'],
    )]
    public function businessPages(Request $request): JsonResponse
    {
        $type = $request->query('type');

        $businessPages = $this->businessPageService->getList(
            dataLimit: 'all',
            relations: ['banner'],
            filters: $this->pageFilters(type: $type),
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => BusinessPageResource::collection($businessPages),
                'params' => $this->paramsFormatter(['type' => $type]),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Frequently asked questions',
        tag: 'Config',
    )]
    public function faq(): JsonResponse
    {
        $helpTopics = $this->helpTopicService->getList(
            dataLimit: 'all',
            filters: ['type' => HelpTopicService::TYPE_DEFAULT, 'status' => 1],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => HelpTopicResource::collection($helpTopics)],
        );
    }

    #[ApiDoc(
        summary: 'Active languages',
        description: 'Every active storefront language with its code, name, native name, text direction and whether it is the default. The default language comes first, the rest keep their stored order.',
        tag: 'Config',
    )]
    public function languages(): JsonResponse
    {
        $languages = $this->languageService->getDefaultFirstList(filters: ['status' => 1]);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => LanguageResource::collection($languages)],
        );
    }

    /** @return array<string, int> */
    private function pageFilters(?string $type): array
    {
        $filters = ['status' => 1];

        return match ($type) {
            BusinessPageService::TYPE_DEFAULT => $filters + ['default_status' => 1],
            BusinessPageService::TYPE_PAGES => $filters + ['default_status' => 0],
            default => $filters,
        };
    }

    private function isAnySystemUnderMaintenance(): bool
    {
        foreach (self::MAINTENANCE_SYSTEMS as $system) {
            if ($this->maintenanceModeService->isUnderMaintenance(system: $system)) {
                return true;
            }
        }

        return false;
    }
}
