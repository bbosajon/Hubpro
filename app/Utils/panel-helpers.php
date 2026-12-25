<?php

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Brand;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\OfflinePaymentMethodService;
use App\Services\New\SettingService;
use Illuminate\Support\Arr;

if (! function_exists('checkSetupGuideRequirements')) {
    function checkSetupGuideRequirements($panel = 'admin'): array
    {
        $steps = getSetupGuideSteps(panel: $panel);

        uasort($steps, function ($a, $b) {
            return (empty($b['checked']) ? 0 : 1) <=> (empty($a['checked']) ? 0 : 1);
        });

        $checkedCount = count(array_filter($steps, function ($step) {
            return ! empty($step['checked']);
        }));

        return [
            'totalSteps' => count($steps) - $checkedCount,
            'completePercent' => $checkedCount > 0 ? floor(($checkedCount / count($steps)) * 100) : 0,
            'steps' => $steps,
        ];
    }
}

if (! function_exists('checkSetupGuideCacheKey')) {
    function checkSetupGuideCacheKey($key = '', $panel = null)
    {
        $checkSetupGuideCacheKeys = [];
        if ($panel == 'admin') {
            $storedSetupGuideKeys = getWebConfig(name: 'setup_guide_requirements_for_admin') ?? [];

            if (! empty($storedSetupGuideKeys[$key])) {
                return true;
            }

            $catalogGroups = [CacheGroup::CATEGORIES, CacheGroup::BRANDS, CacheGroup::PRODUCTS];
            $catalogCacheKey = 'setup-guide.admin-catalog-requirements';
            $checkedCatalogKeys = AppCache::get(group: $catalogGroups, key: $catalogCacheKey) ?? [];

            if (array_key_exists($key, $checkedCatalogKeys)) {
                return $checkedCatalogKeys[$key];
            }

            $checkedCatalogKeys[$key] = match ($key) {
                'digital_payment_setup' => app(SettingService::class)->hasActiveDigitalPaymentGateway(),
                'offline_payment_setup' => app(OfflinePaymentMethodService::class)->hasActiveMethod(),
                'category_setup' => Category::businessModule(BusinessModule::RETAIL)->exists(),
                'wholesale_category_setup' => Category::businessModule(BusinessModule::WHOLESALE)->exists(),
                'brand_setup' => Brand::businessModule(BusinessModule::RETAIL)->exists(),
                'wholesale_brand_setup' => Brand::businessModule(BusinessModule::WHOLESALE)->exists(),
                'add_new_product' => Product::businessModule(BusinessModule::RETAIL)->exists(),
                'wholesale_product_setup' => Product::businessModule(BusinessModule::WHOLESALE)->exists(),
                'auction_category_setup' => Category::businessModule(BusinessModule::AUCTION)->exists(),
                'auction_brand_setup' => Brand::businessModule(BusinessModule::AUCTION)->exists(),
                default => false,
            };

            AppCache::put(group: $catalogGroups, key: $catalogCacheKey, value: $checkedCatalogKeys);

            return $checkedCatalogKeys[$key];
        } elseif ($panel == 'vendor') {
            $auth = auth('seller')->check() ? auth('seller')->user() : null;
            if ($auth) {
                $newProductCount = AppCache::remember(
                    group: CacheGroup::PRODUCTS,
                    key: 'products.vendor-count',
                    params: ['seller_id' => $auth['id']],
                    build: fn (): int => Product::where(['added_by' => 'seller', 'user_id' => $auth['id']])->count(),
                );

                $setupGuide = session('setup_guide_requirements_for_vendor_'.$auth['id'], (array) ($auth?->shop?->setup_guide ?? []));
                $checkSetupGuideCacheKeys = ! empty($setupGuide) ? $setupGuide : [
                    'shop_setup' => 0,
                    'add_new_product' => $newProductCount > 0 ? 1 : 0,
                    'order_setup' => 0,
                    'withdraw_setup' => 0,
                    'payment_information' => 0,
                ];
            }
        }

        return $checkSetupGuideCacheKeys[$key] ?? false;
    }
}

if (! function_exists('updateSetupGuideCacheKey')) {
    function updateSetupGuideCacheKey($key = '', $panel = null): void
    {
        if ($panel == 'admin') {
            $checkSetupGuideCacheKeys = getWebConfig(name: 'setup_guide_requirements_for_admin') ?? [];
            $checkSetupGuideCacheKeys = empty($checkSetupGuideCacheKeys) ? [] : $checkSetupGuideCacheKeys;

            if (! isset($checkSetupGuideCacheKeys[$key]) || $checkSetupGuideCacheKeys[$key] !== true) {
                $newCacheKeys = [];
                $newCacheKeys[$key] = true;
                $checkSetupGuideCacheKeys = array_merge($checkSetupGuideCacheKeys, $newCacheKeys);
                if (BusinessSetting::where(['type' => 'setup_guide_requirements_for_admin'])->first()) {
                    BusinessSetting::where(['type' => 'setup_guide_requirements_for_admin'])->update([
                        'value' => json_encode($checkSetupGuideCacheKeys),
                    ]);
                    AppCache::forgetGroup(CacheGroup::SETTINGS);
                } else {
                    BusinessSetting::create([
                        'type' => 'setup_guide_requirements_for_admin',
                        'value' => json_encode($checkSetupGuideCacheKeys),
                        'updated_at' => now(),
                    ]);
                }
            }
        } elseif ($panel == 'vendor') {
            $auth = auth('seller')->check() ? auth('seller')->user() : null;
            if ($auth) {
                $checkSetupGuideKeys = session('setup_guide_requirements_for_vendor_'.$auth['id'], (array) ($auth?->shop?->setup_guide ?? []));
                if (! isset($checkSetupGuideKeys[$key]) || $checkSetupGuideKeys[$key] !== true) {
                    $newCacheKeys = [];
                    $newCacheKeys[$key] = true;
                    $newCacheKeys['add_new_product'] = checkSetupGuideCacheKey(key: 'add_new_product', panel: 'vendor');
                    $checkSetupGuideKeys = array_merge($checkSetupGuideKeys, $newCacheKeys);
                    Shop::where(['seller_id' => $auth['id']])->update([
                        'setup_guide' => json_encode($checkSetupGuideKeys),
                    ]);
                    session()->put('setup_guide_requirements_for_vendor_'.$auth['id'], $checkSetupGuideKeys);
                }
            }
        }
    }
}

if (! function_exists('getSetupGuideSteps')) {
    function getSetupGuideSteps($panel = 'admin'): array
    {
        $steps = [];
        if ($panel === 'admin') {
            $isWholesaleAvailable = businessModuleManager()->isAvailableInPanel(key: BusinessModule::WHOLESALE);
            $isAuctionAvailable = businessModuleManager()->isAvailableInPanel(key: BusinessModule::AUCTION);
            $hasOtherBusinessModule = $isWholesaleAvailable || $isAuctionAvailable;

            $steps['general_setup'] = [
                'title' => translate('General Setup'),
                'route' => route('admin.settings.business-settings.web-config.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'general_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['shipping_method'] = [
                'title' => translate('Shipping Method'),
                'route' => route('admin.settings.business-settings.shipping-method.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'shipping_method', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['language_setup'] = [
                'title' => translate('Language setup'),
                'route' => route('admin.settings.system-setup.language.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'language_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['currency_setup'] = [
                'title' => translate('Currency'),
                'route' => route('admin.settings.system-setup.currency.view'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'currency_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['customer_login'] = [
                'title' => translate('Customer Login'),
                'route' => route('admin.settings.system-setup.login-settings.customer-login-setup'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'customer_login', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['google_map_apis'] = [
                'title' => translate('Google Map APIs'),
                'route' => route('admin.settings.third-party.map-api'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'google_map_apis', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['notification_configuration'] = [
                'title' => translate('Notification Configuration'),
                'route' => route('admin.settings.system-setup.push-notification.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'notification_configuration', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['digital_payment_setup'] = [
                'title' => translate('Digital Payment Setup'),
                'route' => route('admin.settings.third-party.payment-method.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'digital_payment_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['offline_payment_setup'] = [
                'title' => translate('Offline Payment Setup'),
                'route' => route('admin.settings.third-party.offline-payment-method.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'offline_payment_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['category_setup'] = [
                'title' => $hasOtherBusinessModule ? translate('Retail Category Setup') : translate('Category Setup'),
                'route' => route('admin.retail.category.view'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'category_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            if ($isWholesaleAvailable) {
                $steps['wholesale_category_setup'] = [
                    'title' => translate('Wholesale Category Setup'),
                    'route' => route('admin.wholesale.category.view'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'wholesale_category_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }

            if ($isAuctionAvailable) {
                $steps['auction_category_setup'] = [
                    'title' => translate('Auction Category Setup'),
                    'route' => route('admin.auction.category.view'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'auction_category_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }

            $steps['brand_setup'] = [
                'title' => $hasOtherBusinessModule ? translate('Retail Brand Setup') : translate('Brand Setup'),
                'route' => route('admin.retail.brand.add-new'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'brand_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            if ($isWholesaleAvailable) {
                $steps['wholesale_brand_setup'] = [
                    'title' => translate('Wholesale Brand Setup'),
                    'route' => route('admin.wholesale.brand.add-new'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'wholesale_brand_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }

            if ($isAuctionAvailable) {
                $steps['auction_brand_setup'] = [
                    'title' => translate('Auction Brand Setup'),
                    'route' => route('admin.auction.brand.add-new'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'auction_brand_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }

            $steps['inhouse_shop_setup'] = [
                'title' => translate('In-house Shop'),
                'route' => route('admin.settings.business-settings.inhouse-shop'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'inhouse_shop_setup', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            $steps['add_new_product'] = [
                'title' => $hasOtherBusinessModule ? translate('Retail Product Setup') : translate('Add New Product'),
                'route' => route('admin.retail.products.add'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'add_new_product', panel: 'admin'),
                'disabled' => $isChecked,
            ];

            if ($isWholesaleAvailable) {
                $steps['wholesale_product_setup'] = [
                    'title' => translate('Wholesale Product Setup'),
                    'route' => route('admin.wholesale.products.add'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'wholesale_product_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }

            if ($isAuctionAvailable) {
                $steps['auction_product_setup'] = [
                    'title' => translate('Auction Product Setup'),
                    'route' => route('admin.auction.products.add'),
                    'checked' => $isChecked = checkSetupGuideCacheKey(key: 'auction_product_setup', panel: 'admin'),
                    'disabled' => $isChecked,
                ];
            }
        } elseif ($panel == 'vendor') {
            $steps['shop_setup'] = [
                'title' => translate('Shop Setup'),
                'route' => route('vendor.shop.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'shop_setup', panel: 'vendor'),
                'disabled' => $isChecked,
            ];

            $steps['add_new_product'] = [
                'title' => translate('Add New Product'),
                'route' => route('vendor.retail.products.add'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'add_new_product', panel: 'vendor'),
                'disabled' => $isChecked,
            ];

            $steps['order_setup'] = [
                'title' => translate('Other Setup'),
                'route' => route('vendor.shop.other-setup'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'order_setup', panel: 'vendor'),
                'disabled' => $isChecked,
            ];

            $steps['payment_information'] = [
                'title' => translate('Payment Information'),
                'route' => route('vendor.shop.payment-information.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'payment_information', panel: 'vendor'),
                'disabled' => $isChecked,
            ];

            $steps['withdraw_setup'] = [
                'title' => translate('Withdraw setup'),
                'route' => route('vendor.business-settings.withdraw.index'),
                'checked' => $isChecked = checkSetupGuideCacheKey(key: 'withdraw_setup', panel: 'vendor'),
                'disabled' => $isChecked,
            ];
        }

        return $steps;
    }
}

if (! function_exists('highlightKeyword')) {
    function highlightKeyword(?string $text, ?string $keyword): string
    {
        $text = (string) $text;
        $keyword = (string) $keyword;

        if ($keyword === '') {
            return $text;
        }

        return preg_replace('/('.preg_quote($keyword, '/').')/i', '<mark>$1</mark>', $text);
    }
}

if (! function_exists('decimalStepValue')) {
    function decimalStepValue(int $decimalPoints): string
    {
        return $decimalPoints > 0 ? '0.'.str_repeat('0', $decimalPoints - 1).'1' : '1';
    }
}

if (! function_exists('decimalInputValue')) {
    function decimalInputValue(mixed $value, int $decimalPoints): string
    {
        return $value === null || $value === '' ? '' : (string) round((float) $value, $decimalPoints);
    }
}

if (! function_exists('tableSortLinks')) {
    /** @return array<string, array{label: string, url: string, direction: ?string}> */
    function tableSortLinks(array $columns, ?string $activeSort, string $url, array $query): array
    {
        $links = [];

        foreach ($columns as $column => $sort) {
            $links[$column] = [
                'label' => $sort['label'],
                'url' => $url.'?'.Arr::query([
                    ...Arr::except($query, ['page', 'sort']),
                    'sort' => $activeSort === $sort['ascending'] ? $sort['descending'] : $sort['ascending'],
                ]),
                'direction' => match ($activeSort) {
                    $sort['ascending'] => 'asc',
                    $sort['descending'] => 'desc',
                    default => null,
                },
            ];
        }

        return $links;
    }
}

if (! function_exists('getPasswordComplexityMessage')) {
    function getPasswordComplexityMessage(): string
    {
        return implode(' ', [
            translate('At least 8 characters').'.',
            translate('At least one uppercase letter').'.',
            translate('At least one lowercase letter').'.',
            translate('At least one number').'.',
            translate('At least one symbol').'.',
            translate('No spaces').'.',
        ]);
    }
}
