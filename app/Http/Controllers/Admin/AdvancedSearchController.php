<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BaseAdvancedSearchController;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\BusinessSettingService;
use App\Services\New\RecentSearchService;
use App\Services\New\ShopService;
use App\Utils\Helpers;

class AdvancedSearchController extends BaseAdvancedSearchController
{
    private const SEARCHER_TYPE = 'admin';

    private const SHOP_PRODUCT_SHOP_LIMIT = 3;

    private const FIRST_SHOP_PAGE = 1;

    private const SHOP_RECORD_TYPE = 'shops';

    private const SHOP_OWNER_IN_HOUSE = 'in_house';

    private const SHOP_OWNER_VENDOR = 'vendor';

    private ?array $matchedShops = null;

    public function __construct(
        RecentSearchService $recentSearchService,
        AdvancedSearchService $advancedSearchService,
        AdvancedSearchRecordService $advancedSearchRecordService,
        BusinessModuleManager $businessModuleManager,
        BusinessSettingService $businessSettingService,
        private readonly ShopService $shopService,
    ) {
        parent::__construct(
            recentSearchService: $recentSearchService,
            advancedSearchService: $advancedSearchService,
            advancedSearchRecordService: $advancedSearchRecordService,
            businessModuleManager: $businessModuleManager,
            businessSettingService: $businessSettingService,
        );
    }

    protected function panel(): string
    {
        return AdvancedSearchService::PANEL_ADMIN;
    }

    protected function searcherId(): ?int
    {
        return auth('admin')->id();
    }

    protected function searcherType(): string
    {
        return self::SEARCHER_TYPE;
    }

    protected function recentSearchRouteName(): string
    {
        return 'admin.advanced-search-recent';
    }

    protected function recordSellerId(): ?int
    {
        return null;
    }

    protected function resolveSource(array $source): ?array
    {
        return Helpers::module_permission_check(...(array) $source['permission']) ? $source : null;
    }

    protected function canSeeEntry(array $entry): bool
    {
        return $this->hasPermissionGroups(permissionGroups: $entry['permissions']);
    }

    protected function hasPermissionGroups(array $permissionGroups): bool
    {
        foreach ($permissionGroups as $permissions) {
            if (! Helpers::module_permission_check(...(array) $permissions)) {
                return false;
            }
        }

        return true;
    }

    protected function isAllowedUri(string $uri): bool
    {
        return $this->advancedSearchService->isPanelUri(uri: $uri)
            && $this->hasPermissionGroups(permissionGroups: $this->advancedSearchService->getRequiredPermissions(uri: $uri) ?? []);
    }

    protected function additionalRecordTypes(): array
    {
        return [self::SHOP_RECORD_TYPE];
    }

    protected function getAdditionalProductMatches(array $source, array $candidates, int $limit): array
    {
        if (! isset($source['shop_owner_filters']) || $limit <= 0) {
            return [];
        }

        $this->matchedShops ??= $this->getMatchedShops(candidates: $candidates[self::SHOP_RECORD_TYPE] ?? []);
        $items = [];

        foreach ($this->matchedShops as $shop) {
            $remainingLimit = $limit - count($items);
            $ownerFilters = $this->getShopOwnerFilters(source: $source, shop: $shop);

            if ($remainingLimit <= 0) {
                break;
            }

            if ($ownerFilters !== null) {
                $items = [...$items, ...$this->mapSourceRows(type: self::PRODUCT_SOURCE_TYPE, source: $source, rows: $this->getSourceRows(source: $source, keyword: null, limit: $remainingLimit, filters: $ownerFilters))];
            }
        }

        return $items;
    }

    private function getMatchedShops(array $candidates): array
    {
        $shopIds = array_slice(array_map(fn (array $record): int => (int) $record['record_id'], $candidates), 0, self::SHOP_PRODUCT_SHOP_LIMIT);

        return $shopIds === [] ? [] : $this->shopService->getList(dataLimit: self::SHOP_PRODUCT_SHOP_LIMIT, page: self::FIRST_SHOP_PAGE, filters: ['id' => $shopIds])->all();
    }

    private function getShopOwnerFilters(array $source, object $shop): ?array
    {
        if ($shop->author_type === ShopService::AUTHOR_TYPE_ADMIN) {
            return $source['shop_owner_filters'][self::SHOP_OWNER_IN_HOUSE] ?? null;
        }

        if (! isset($source['shop_owner_filters'][self::SHOP_OWNER_VENDOR], $source['shop_vendor_filter']) || empty($shop->seller_id)) {
            return null;
        }

        return [...$source['shop_owner_filters'][self::SHOP_OWNER_VENDOR], $source['shop_vendor_filter'] => (int) $shop->seller_id];
    }
}
