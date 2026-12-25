<?php

namespace App\Services\New\Analytics;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Utils\RequestMemo;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class ProductAnalyticsService extends ProductRetailService
{
    use AnalyticsFigureCacheTrait;

    public function countAcrossModules(?string $businessModule = null, array $filters = [], ?int $sellerId = null): int
    {
        $query = $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $builder) => $builder->businessModule($businessModule))
            ->tap(fn (Builder $builder) => $this->whereSeller(query: $builder, sellerId: $sellerId));

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function getThumbnailUrls(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $productIds)
            ->get(['id', 'thumbnail', 'thumbnail_storage_type'])
            ->mapWithKeys(fn (Model $product): array => [$product->id => $product->thumbnail_full_url['path'] ?? null])
            ->all();
    }

    public function getThumbnailsByIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $productIds)
            ->get(['id', 'thumbnail', 'thumbnail_storage_type'])
            ->mapWithKeys(fn (Model $product): array => [$product->id => $product->thumbnail_full_url])
            ->all();
    }

    public function getCatalogAttributes(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->withoutGlobalScope(self::TRANSLATE_SCOPE)
            ->with(['translations' => fn (Relation $translations) => $translations->whereIn('locale', getDisplayTranslationLocales())])
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'category_id', 'brand_id', 'added_by', 'user_id', 'business_module'])
            ->keyBy('id')
            ->map(fn (Model $product): array => [
                'name' => $product->name,
                'category_id' => $product->category_id,
                'brand_id' => $product->brand_id,
                'business_module' => $product->business_module,
            ])
            ->all();
    }

    public function getCatalogGroupIds(array $productIds): array
    {
        if (count($productIds) >= self::CATALOG_GROUP_SCAN_FROM) {
            return $this->scanCatalogGroupIds(productIds: $productIds);
        }

        $groups = [];

        foreach (array_chunk($productIds, self::CATALOG_GROUP_CHUNK) as $chunk) {
            foreach ($this->model->newQuery()->toBase()->whereIn('id', $chunk)->get(['id', 'category_id', 'brand_id']) as $product) {
                $groups[(int) $product->id] = ['category_id' => $product->category_id, 'brand_id' => $product->brand_id];
            }
        }

        return $groups;
    }

    private function scanCatalogGroupIds(array $productIds): array
    {
        $wantedIds = array_fill_keys($productIds, true);
        $groups = [];
        $products = $this->model->newQuery()
            ->toBase()
            ->forceIndex(self::CATEGORY_STATUS_INDEX)
            ->whereBetween('id', [min($productIds), max($productIds)])
            ->select(['id', 'category_id', 'brand_id'])
            ->cursor();

        foreach ($products as $product) {
            if (isset($wantedIds[$product->id])) {
                $groups[(int) $product->id] = ['category_id' => $product->category_id, 'brand_id' => $product->brand_id];
            }
        }

        return $groups;
    }

    private const CATALOG_GROUP_CHUNK = 10000;

    private const CATALOG_GROUP_SCAN_FROM = 100000;

    private const CATEGORY_STATUS_INDEX = 'idx_products_category_id_status';

    private const TYPE_OWNER_STOCK_INDEX = 'idx_products_type_owner_stock';

    private const TRANSLATE_SCOPE = 'translate';

    public const DETAIL_SORT_COLUMNS = ['name' => 'name', 'stock' => 'current_stock', 'date' => 'created_at'];

    private const CREATED_UNTIL_COUNT_CACHE_KEY = 'analytics.product-created-until-count';

    private const CACHE_DATE_FORMAT = 'Y-m-d H:i:s';

    private const VARIANT_COUNT_CHUNK_SIZE = 1000;

    public function getMostWishlisted(int $limit, ?string $addedBy = null): array
    {
        return $this->model->newQuery()
            ->where('wishlist_count', '>', 0)
            ->when($addedBy !== null, fn (Builder $builder) => $builder->where('added_by', $addedBy))
            ->orderByDesc('wishlist_count')
            ->orderByDesc('id')
            ->limit($limit)
            ->toBase()
            ->pluck('wishlist_count', 'id')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    public function countCreatedUntil(CarbonInterface $until, ?string $businessModule = null, ?int $sellerId = null, ?string $addedBy = null): int
    {
        $until = $until->copy();

        return AppCache::rememberStale(
            group: CacheGroup::reportsFor(vendorId: $sellerId),
            key: self::CREATED_UNTIL_COUNT_CACHE_KEY,
            params: ['until' => $until->format(self::CACHE_DATE_FORMAT), 'business_module' => $businessModule, 'seller_id' => $sellerId, 'added_by' => $addedBy],
            build: function () use ($until, $businessModule, $sellerId, $addedBy): int {
                $scoped = fn (): Builder => $this->model->newQuery()
                    ->when($businessModule !== null, fn (Builder $builder) => $builder->businessModule($businessModule))
                    ->tap(fn (Builder $builder) => $this->whereSeller(query: $builder, sellerId: $sellerId, addedBy: $addedBy));

                $total = RequestMemo::remember(
                    key: 'analytics.product-scope-total:'.($businessModule ?? '*').':'.($sellerId ?? '*').':'.($addedBy ?? '*'),
                    resolver: fn (): int => $scoped()->count(),
                );

                return $total - $scoped()->where(fn (Builder $later) => $later->whereNull('created_at')->orWhere('created_at', '>', $until))->count();
            },
        );
    }

    public function getReportList(?string $businessModule, ?string $searchValue, ?string $sortBy, string $direction, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?int $knownTotal = null, ?string $addedBy = null): LengthAwarePaginator
    {
        return $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $builder) => $builder->businessModule($businessModule))
            ->tap(fn (Builder $builder) => $this->whereSeller(query: $builder, sellerId: $sellerId, addedBy: $addedBy))
            ->when($searchValue, fn (Builder $builder) => $builder->where('name', 'like', "%{$searchValue}%"))
            ->select(['id', 'name', 'added_by', 'user_id', 'category_id', 'brand_id', 'current_stock', 'product_type', 'unit_price', 'rating_avg', 'rating_count', 'status', 'request_status', 'business_module', 'created_at'])
            ->orderBy(self::DETAIL_SORT_COLUMNS[$sortBy] ?? self::DETAIL_SORT_COLUMNS['date'], $direction)
            ->paginate(perPage: (int) $dataLimit, page: $page, total: $searchValue ? null : $knownTotal);
    }

    public const STOCK_BAND_HEALTHY = 'healthy';

    public const STOCK_BAND_LOW = 'low';

    public const STOCK_BAND_OUT = 'out';

    public const LOW_STOCK_ATTRIBUTE = 'is_low_stock';

    public function getStockHealthSummary(int $stockLimit, ?string $businessModule = null, ?string $addedBy = null, ?int $sellerId = null, array $moduleLowStockConditions = []): array
    {
        [$lowStockSql, $lowStockBindings] = $this->getModuleLowStockCondition(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions);
        $row = $this->stockHealthQuery(businessModule: $businessModule, sellerId: $sellerId)
            ->tap(fn (Builder $query) => $this->useOwnerStockIndex(query: $query, businessModule: $businessModule, sellerId: $sellerId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->selectRaw("COUNT(*) AS products, COALESCE(SUM(current_stock), 0) AS units, SUM(current_stock <= 0) AS out_count, SUM(current_stock > 0 AND {$lowStockSql}) AS low_count", $lowStockBindings)
            ->toBase()
            ->first();
        $products = (int) $row->products;
        $out = (int) $row->out_count;
        $low = (int) $row->low_count;

        return ['products' => $products, 'units' => (int) $row->units, self::STOCK_BAND_OUT => $out, self::STOCK_BAND_LOW => $low, self::STOCK_BAND_HEALTHY => $products - $out - $low];
    }

    public function getStockRiskByVendor(int $stockLimit, ?string $businessModule = null, array $moduleLowStockConditions = []): array
    {
        [$lowStockSql, $lowStockBindings] = $this->getModuleLowStockCondition(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions);

        return $this->stockHealthQuery(businessModule: $businessModule)
            ->where('added_by', self::ADDED_BY_SELLER)
            ->selectRaw("user_id, COUNT(*) AS listed, SUM(current_stock > 0 AND {$lowStockSql}) AS low_count, SUM(current_stock <= 0) AS out_count", $lowStockBindings)
            ->groupBy('user_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->user_id => ['listed' => (int) $row->listed, self::STOCK_BAND_LOW => (int) $row->low_count, self::STOCK_BAND_OUT => (int) $row->out_count]])
            ->all();
    }

    public function getStockAttentionProducts(int $stockLimit, int $limit, ?string $businessModule = null, array $moduleLowStockConditions = [], ?int $sellerId = null): Collection
    {
        [$lowStockSql, $lowStockBindings] = $this->getModuleLowStockCondition(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions);

        return $this->stockHealthQuery(businessModule: $businessModule, sellerId: $sellerId)
            ->when($sellerId === null, fn (Builder $query) => $query->where('added_by', self::ADDED_BY_ADMIN))
            ->where(fn (Builder $query) => $query->where('current_stock', '<=', 0)->orWhereRaw($lowStockSql, $lowStockBindings))
            ->select(['id', 'name', 'category_id', 'current_stock'])
            ->selectRaw("{$lowStockSql} AS ".self::LOW_STOCK_ATTRIBUTE, $lowStockBindings)
            ->with(['category:id,name'])
            ->orderBy('current_stock')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function getStockList(?string $businessModule, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?string $addedBy = null, int $stockLimit = 0, array $moduleLowStockConditions = []): LengthAwarePaginator
    {
        [$lowStockSql, $lowStockBindings] = $this->getModuleLowStockCondition(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions);

        return $this->stockListQuery(businessModule: $businessModule, searchValue: $searchValue, sellerId: $sellerId)
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->select(['id', 'name', 'business_module', 'added_by', 'user_id', 'category_id', 'current_stock'])
            ->selectRaw("{$lowStockSql} AS ".self::LOW_STOCK_ATTRIBUTE, $lowStockBindings)
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    /** @return array<int, array{variants: int, out_of_stock: int}> */
    public function getRetailVariantStockCounts(array $products): array
    {
        $counts = [];
        $unloadedIds = [];

        foreach ($products as $product) {
            if ($product->business_module !== BusinessModule::RETAIL) {
                continue;
            }

            if ($product->relationLoaded('retailDetail')) {
                $counts += $this->retailVariantStockCount(productId: (int) $product->id, variation: $product->retailDetail?->variation);

                continue;
            }

            $unloadedIds[] = (int) $product->id;
        }

        $retailDetails = $this->model->retailDetail()->getRelated();

        foreach (array_chunk($unloadedIds, self::VARIANT_COUNT_CHUNK_SIZE) as $productIds) {
            $rows = $retailDetails->newQuery()
                ->whereIntegerInRaw('product_id', $productIds)
                ->toBase()
                ->get(['product_id', 'variation']);

            foreach ($rows as $row) {
                $counts += $this->retailVariantStockCount(productId: (int) $row->product_id, variation: $row->variation);
            }
        }

        return $counts;
    }

    /** @return array<int, array{variants: int, out_of_stock: int}> */
    private function retailVariantStockCount(int $productId, mixed $variation): array
    {
        $variations = is_array($variation) ? $variation : json_decode((string) $variation, true);
        $variations = is_array($variations) ? array_filter($variations, 'is_array') : [];

        return $variations === [] ? [] : [$productId => [
            'variants' => count($variations),
            'out_of_stock' => count(array_filter($variations, fn (array $entry): bool => (int) ($entry['qty'] ?? 0) <= 0)),
        ]];
    }

    public function getStockHealthList(?string $businessModule, ?string $searchValue, int $stockLimit, ?string $band, int $dataLimit, int $page, int $sellerId, array $moduleLowStockConditions = []): LengthAwarePaginator
    {
        [$lowStockSql, $lowStockBindings] = $this->getModuleLowStockCondition(stockLimit: $stockLimit, moduleLowStockConditions: $moduleLowStockConditions);

        return $this->stockListQuery(businessModule: $businessModule, searchValue: $searchValue, sellerId: $sellerId)
            ->select(['id', 'name', 'code', 'business_module', 'thumbnail', 'thumbnail_storage_type', 'added_by', 'user_id', 'category_id', 'current_stock'])
            ->selectRaw("{$lowStockSql} AS ".self::LOW_STOCK_ATTRIBUTE, $lowStockBindings)
            ->when($band === self::STOCK_BAND_LOW, fn (Builder $query) => $query->where('current_stock', '>', 0)->whereRaw($lowStockSql, $lowStockBindings))
            ->with(['retailDetail:id,product_id,variation', 'stocks:id,product_id,variant,sku,price,qty'])
            ->paginate(perPage: $dataLimit, page: $page);
    }

    private function useOwnerStockIndex(Builder $query, ?string $businessModule, ?int $sellerId): void
    {
        if ($businessModule === null && $sellerId !== null) {
            $query->forceIndex(self::TYPE_OWNER_STOCK_INDEX)->whereIn('business_module', BusinessModule::values());
        }
    }

    private function stockListQuery(?string $businessModule, ?string $searchValue, ?int $sellerId): Builder
    {
        return $this->stockHealthQuery(businessModule: $businessModule, sellerId: $sellerId)
            ->when($searchValue, fn (Builder $query) => $query->where(fn (Builder $inner) => $this->whereStockSearch(query: $inner, searchValue: $searchValue, sellerId: $sellerId)))
            ->with(['category:id,name'])
            ->orderBy('current_stock')
            ->orderBy('id');
    }

    private function whereStockSearch(Builder $query, string $searchValue, ?int $sellerId): void
    {
        $pattern = "%{$searchValue}%";
        $query->where('name', 'like', $pattern);

        if ($sellerId !== null) {
            return;
        }

        $query->orWhereHas('category', fn (Builder $category) => $category->where('name', 'like', $pattern))
            ->orWhereHas('seller.shop', fn (Builder $shop) => $shop->where('name', 'like', $pattern))
            ->orWhere(fn (Builder $inHouse) => $inHouse->where('added_by', self::ADDED_BY_ADMIN)->whereExists(fn ($shop) => $shop->selectRaw('1')->from('shops')->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->where('name', 'like', $pattern)));
    }

    public function stockBand(Model $product): string
    {
        return match (true) {
            (int) $product->current_stock <= 0 => self::STOCK_BAND_OUT,
            (bool) $product->getAttribute(self::LOW_STOCK_ATTRIBUTE) => self::STOCK_BAND_LOW,
            default => self::STOCK_BAND_HEALTHY,
        };
    }

    public function getSellerProductIds(int $sellerId, ?string $businessModule = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($sellerId, $businessModule): array {
            return $this->model->newQuery()
                ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
                ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId))
                ->pluck('id')
                ->all();
        }, sellerId: $sellerId);
    }

    private function stockHealthQuery(?string $businessModule, ?int $sellerId = null): Builder
    {
        return $this->model->newQuery()
            ->where('product_type', self::PRODUCT_TYPE_PHYSICAL)
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId));
    }

    /** @return array{0: string, 1: array<int, mixed>} */
    private function getModuleLowStockCondition(int $stockLimit, array $moduleLowStockConditions): array
    {
        [$condition, $bindings] = $this->getLowStockCondition(stockLimit: $stockLimit);

        foreach ($moduleLowStockConditions as $module => [$moduleCondition, $moduleBindings]) {
            $condition = "(CASE WHEN products.business_module = ? THEN ({$moduleCondition}) ELSE ({$condition}) END)";
            $bindings = [$module, ...$moduleBindings, ...$bindings];
        }

        return [$condition, $bindings];
    }

    private function whereSeller(Builder $query, ?int $sellerId, ?string $addedBy = null): void
    {
        if ($sellerId !== null) {
            $query->where('added_by', self::ADDED_BY_SELLER)->where('user_id', $sellerId);
        }

        if ($addedBy !== null) {
            $query->where('added_by', $addedBy);
        }
    }

    public function countCreatedBetween(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, array $filters = [], ?int $sellerId = null): int
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $filters, $sellerId): int {
            $query = $this->model->newQuery()
                ->whereBetween('created_at', [$from, $to])
                ->when($businessModule !== null, fn (Builder $builder) => $builder->businessModule($businessModule))
                ->tap(fn (Builder $builder) => $this->whereSeller(query: $builder, sellerId: $sellerId));

            $this->applyFilters($query, $filters);

            return $query->count();
        }, sellerId: $sellerId);
    }

    public function getCategoryCounts(?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($businessModule, $sellerId): array {
            return $this->model->newQuery()
                ->when($businessModule !== null, fn (Builder $builder) => $builder->businessModule($businessModule))
                ->tap(fn (Builder $builder) => $this->whereSeller(query: $builder, sellerId: $sellerId))
                ->selectRaw('category_id, COUNT(*) AS products')
                ->selectRaw('SUM(status = 1 AND request_status = ?) AS active', [self::REQUEST_STATUS_APPROVED])
                ->groupBy('category_id')
                ->toBase()
                ->get()
                ->mapWithKeys(fn (object $row): array => [(int) $row->category_id => ['products' => (int) $row->products, 'active' => (int) $row->active]])
                ->all();
        }, sellerId: $sellerId);
    }

    public function countDiscountedByType(?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($businessModule, $sellerId): array {
            $row = $this->model->newQuery()
                ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
                ->tap(fn (Builder $query) => $this->whereSeller(query: $query, sellerId: $sellerId))
                ->where('discount', '>', 0)
                ->selectRaw('SUM(discount_type = ?) AS percent_count', [self::DISCOUNT_TYPE_PERCENT])
                ->selectRaw('SUM(discount_type <> ? OR discount_type IS NULL) AS flat_count', [self::DISCOUNT_TYPE_PERCENT])
                ->toBase()
                ->first();

            return [self::DISCOUNT_TYPE_PERCENT => (int) $row->percent_count, self::DISCOUNT_TYPE_FLAT => (int) $row->flat_count];
        }, sellerId: $sellerId);
    }
}
