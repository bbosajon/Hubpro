<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Brand;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\FileManagerTrait;
use App\Traits\GeneratesUniqueSlug;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Support\LazyCollection;

class BrandService extends BaseService
{
    use FileManagerTrait {
        update as updateFile;
        delete as deleteFile;
    }
    use GeneratesUniqueSlug;

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const SORT_NAME_ASC = 'a-z';

    public const SORT_NAME_DESC = 'z-a';

    public const SORT_NEWEST_ID = 'newest-id';

    public const SORT_OLDEST_ID = 'oldest-id';

    public const SORT_PRIORITY = 'priority';

    public const SORT_ACTIVE_PRODUCTS_FIRST = 'active-products-first';

    public const SORT_NAME_ASC_LATEST = 'a-z-latest';

    public const SORT_NAME_DESC_LATEST = 'z-a-latest';

    public const FILTER_NAME_LIKE = 'name_like';

    public const FILTER_PRODUCT_IDS = 'product_ids';

    public const COUNT_RELATION_PRODUCTS = 'brandProducts';

    public const COUNT_FILTER_CLEARANCE_ONLY = 'clearance_only';

    public const COUNT_FILTER_FLASH_DEAL_ONLY = 'flash_deal_only';

    public const COUNT_FILTER_FLASH_DEAL_ID = 'flash_deal_id';

    public const COUNT_FILTER_SHOP_ID = 'shop_id';

    public const COUNT_FILTER_PRODUCT_IDS = 'product_ids';

    public const FILTER_HAS_FLASH_DEAL_PRODUCTS = 'has_flash_deal_products';

    public const FILTER_FLASH_DEAL_ID = 'flash_deal_id';

    private const PRIORITY_SETTING = 'brand_list_priority';

    private const ORDER_COUNT_ALIAS = 'order_count';

    private const ACTIVE_PRODUCTS_EXISTS_ALIAS = 'has_active_products';

    private const IMAGE_DIRECTORY = 'brand/';

    private const INDEXABLE_CHUNK_SIZE = 1000;

    private const ACTIVE_LIST_CACHE_KEY = 'brands.active';

    private const MENU_LIST_CACHE_KEY = 'brands.menu';

    private const FACET_LIST_CACHE_KEY = 'brands.facets';

    private const FACET_HEAD_CACHE_KEY = 'brands.facet-head';

    private const PRODUCT_COUNTS_CACHE_KEY = 'brands.product-counts';

    private const PRODUCT_COUNT_ATTRIBUTE = 'brand_products_count';

    private const FACET_FILTER_KEYS = [
        self::FILTER_FLASH_DEAL_ID,
        self::FILTER_HAS_FLASH_DEAL_PRODUCTS,
    ];

    private const FACET_COUNT_FILTER_KEYS = [
        self::COUNT_FILTER_CLEARANCE_ONLY,
        self::COUNT_FILTER_FLASH_DEAL_ONLY,
        self::COUNT_FILTER_FLASH_DEAL_ID,
        self::COUNT_FILTER_PRODUCT_IDS,
    ];

    public function __construct(Brand $brand)
    {
        parent::__construct($brand);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    protected function query(): Builder
    {
        return parent::query()->businessModule($this->businessModule());
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
        array $appends = [],
        array $productCountFilters = [],
        ?array $productCounts = null,
    ): Collection|LengthAwarePaginator {
        if ($productCountFilters !== [] && in_array(self::COUNT_RELATION_PRODUCTS, $withCount, true)) {
            $withCount = [
                ...array_values(array_diff($withCount, [self::COUNT_RELATION_PRODUCTS])),
                self::COUNT_RELATION_PRODUCTS => fn (Builder $builder) => $this->applyProductCountFilters($builder, $productCountFilters),
            ];
        }

        $query = $this->relationQuery($relations)
            ->withCount($withCount)
            ->when($productCounts !== null, fn (Builder $builder) => $builder->afterQuery(fn (Collection $brands) => $this->stampProductCounts(brands: $brands, counts: $productCounts)))
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $likeValue = $this->escapeLikeWildcards($searchValue);
                $inner->where('name', 'like', "%{$likeValue}%")
                    ->when(is_numeric($searchValue), fn (Builder $query) => $query->orWhere('id', $searchValue))
                    ->orWhereIn('id', $this->translatedIds(searchValue: $searchValue));
            }));

        if (! empty($filters[self::FILTER_PRODUCT_IDS])) {
            $query->whereHas(
                self::COUNT_RELATION_PRODUCTS,
                fn (Builder $builder) => $builder->whereIn('id', $filters[self::FILTER_PRODUCT_IDS]),
            );
        }

        if (! empty($filters[self::FILTER_FLASH_DEAL_ID])) {
            $query->whereHas('brandProducts.flashDealProducts.flashDeal', fn (Builder $deal) => $deal
                ->where('id', $filters[self::FILTER_FLASH_DEAL_ID]));
        } elseif (! empty($filters[self::FILTER_HAS_FLASH_DEAL_PRODUCTS])) {
            $query->whereHas('brandProducts.flashDealProducts.flashDeal');
        }

        if (! empty($filters[self::FILTER_NAME_LIKE])) {
            $this->applyNameOrTranslatedNameMatch(query: $query, searchValue: (string) $filters[self::FILTER_NAME_LIKE]);
        }

        unset(
            $filters[self::FILTER_PRODUCT_IDS],
            $filters[self::FILTER_HAS_FLASH_DEAL_PRODUCTS],
            $filters[self::FILTER_FLASH_DEAL_ID],
            $filters[self::FILTER_NAME_LIKE],
        );

        match ($sortBy) {
            self::SORT_LATEST => $query->latest(),
            self::SORT_OLDEST => $query->oldest(),
            self::SORT_NAME_ASC => $query->orderBy('name'),
            self::SORT_NAME_DESC => $query->orderByDesc('name'),
            self::SORT_NAME_ASC_LATEST => $query->orderBy('name')->latest(),
            self::SORT_NAME_DESC_LATEST => $query->orderByDesc('name')->latest(),
            self::SORT_NEWEST_ID => $query->orderByDesc('id'),
            self::SORT_OLDEST_ID => $query->orderBy('id'),
            self::SORT_PRIORITY => $this->applyPriority($query),
            self::SORT_ACTIVE_PRODUCTS_FIRST => $this->applyPriority($query->withExists([
                self::COUNT_RELATION_PRODUCTS.' as '.self::ACTIVE_PRODUCTS_EXISTS_ALIAS => fn (Builder $builder) => $builder
                    ->active()
                    ->businessModule($this->businessModule()),
            ])->orderByDesc(self::ACTIVE_PRODUCTS_EXISTS_ALIAS)),
            default => $query->latest(),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($appends === [] ? $this->listQueryString($searchValue, $sortBy, $filters) : $appends);
    }

    public function getShopBrandList(
        array $brandIds,
        string $addedBy,
        ?int $sellerId = null,
        ?array $clearanceProductIds = null,
    ): SupportCollection {
        $scoped = fn ($builder) => $builder
            ->active()
            ->when($addedBy === ProductService::ADDED_BY_ADMIN, fn ($inner) => $inner->where('added_by', $addedBy))
            ->when(
                $sellerId && $addedBy === ProductService::ADDED_BY_SELLER,
                fn ($inner) => $inner->where('added_by', $addedBy)->where('user_id', $sellerId),
            );

        $brands = $this->query()
            ->active()
            ->whereIn('id', $brandIds)
            ->when($this->isShopListRankedByOrders(), fn (Builder $query) => $query->addSelect([
                self::ORDER_COUNT_ALIAS => $this->model->brandProductOrderDetails()->getRelated()->newQuery()
                    ->selectRaw('count(*)')
                    ->whereIn('order_details.product_id', $scoped($this->model->brandProducts()->getRelated()->newQuery()->withoutGlobalScope('translate'))
                        ->select('products.id')
                        ->whereColumn('products.brand_id', 'brands.id')),
            ]))
            ->withCount(['brandProducts' => fn ($builder) => $scoped($builder)
                ->when($clearanceProductIds !== null, fn ($inner) => $inner->whereIn('id', $clearanceProductIds))])
            ->orderBy('id')
            ->get();

        return $this->getFacetRows(brands: $this->applyShopListPriority($brands));
    }

    protected function applyProductCountFilters(Builder $builder, array $countFilters): Builder
    {
        if (array_key_exists(self::COUNT_FILTER_SHOP_ID, $countFilters)) {
            $builder->where('shop_id', $countFilters[self::COUNT_FILTER_SHOP_ID]);
        }

        if (! empty($countFilters[self::COUNT_FILTER_CLEARANCE_ONLY])) {
            $builder->whereHas('clearanceSale', fn (Builder $clearance) => $clearance->active());
        }

        if (array_key_exists(self::COUNT_FILTER_PRODUCT_IDS, $countFilters)) {
            $builder->whereIn('id', $countFilters[self::COUNT_FILTER_PRODUCT_IDS] ?: [0]);
        }

        if (! empty($countFilters[self::COUNT_FILTER_FLASH_DEAL_ID])) {
            $builder->whereHas('flashDealProducts.flashDeal', fn (Builder $deal) => $deal
                ->where('id', $countFilters[self::COUNT_FILTER_FLASH_DEAL_ID]));
        } elseif (! empty($countFilters[self::COUNT_FILTER_FLASH_DEAL_ONLY])) {
            $builder->whereHas('flashDealProducts.flashDeal');
        }

        return $builder;
    }

    private function applyShopListPriority(Collection $brands): Collection
    {
        $priority = getWebConfig(name: self::PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            return $brands;
        }

        return match ($priority['sort_by'] ?? null) {
            'most_order' => $brands->sortByDesc(fn (Model $brand): int => (int) $brand->{self::ORDER_COUNT_ALIAS}),
            'latest_created' => $brands->sortByDesc('id'),
            'first_created' => $brands->sortBy('id'),
            'a_to_z' => $brands->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE),
            'z_to_a' => $brands->sortByDesc('name', SORT_NATURAL | SORT_FLAG_CASE),
            default => $brands,
        };
    }

    private function isShopListRankedByOrders(): bool
    {
        $priority = getWebConfig(name: self::PRIORITY_SETTING);

        return (bool) $priority && ($priority['custom_sorting_status'] ?? 0) == 1 && ($priority['sort_by'] ?? null) === 'most_order';
    }

    public function hasCustomListPriority(): bool
    {
        $priority = getWebConfig(name: self::PRIORITY_SETTING);

        return (bool) $priority && ($priority['custom_sorting_status'] ?? 0) == 1;
    }

    private function applyPriority(Builder $query): void
    {
        $priority = getWebConfig(name: self::PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            $query->latest()->orderBy('id');

            return;
        }

        match ($priority['sort_by'] ?? null) {
            'most_order' => $query->withCount([
                'brandProductOrderDetails as '.self::ORDER_COUNT_ALIAS => fn (Builder $builder) => $builder
                    ->where('products.status', 1)
                    ->where('products.business_module', $this->businessModule()),
            ])->orderByDesc(self::ORDER_COUNT_ALIAS)->orderBy('id'),
            'first_created' => $query->orderBy('id'),
            'a_to_z' => $query->orderBy('name')->orderBy('id'),
            'z_to_a' => $query->orderByDesc('name')->orderBy('id'),
            default => $query->orderByDesc('id'),
        };
    }

    public function getIndexableSlugs(): LazyCollection
    {
        return $this->query()
            ->withoutGlobalScope('translate')
            ->select(['id', 'slug', 'updated_at'])
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->lazyById(self::INDEXABLE_CHUNK_SIZE);
    }

    public function find(mixed $id, array $relations = ['translations', 'storage', 'seo']): ?Model
    {
        return $this->relationQuery($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->relationQuery($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data, ?UploadedFile $image = null, ?UploadedFile $metaImage = null): ?Model
    {
        return DB::transaction(function () use ($data, $image, $metaImage): Model {
            $name = $this->defaultLocaleValue($data, 'name');

            $brand = $this->query()->create([
                ...array_filter([
                    'status' => isset($data['status']) ? (int) $data['status'] : null,
                    'image_alt_text' => $data['image_alt_text'] ?? null,
                ], static fn ($value) => $value !== null),
                'name' => $name,
                'slug' => $this->uniqueSlug(base: slugFromText(text: $name, fallback: 'brand'), query: $this->model->newQuery()),
                'image' => $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $image),
                'image_storage_type' => $image !== null ? $this->storageDisk() : null,
                'business_module' => $this->businessModule(),
            ]);

            $this->syncTranslations($brand->id, $data);
            $this->syncSeoMetaInfo($brand, $data, $metaImage, $image);

            return $brand;
        });
    }

    public function update(mixed $id, array $data, ?UploadedFile $image = null, ?UploadedFile $metaImage = null): ?Model
    {
        $brand = $this->query()->find($id);

        if ($brand === null) {
            return null;
        }

        return DB::transaction(function () use ($brand, $data, $image, $metaImage): Model {
            $columns = array_filter([
                'status' => isset($data['status']) ? (int) $data['status'] : null,
                'image_alt_text' => $data['image_alt_text'] ?? null,
            ], static fn ($value) => $value !== null);

            if ($name = $this->defaultLocaleValue($data, 'name')) {
                $columns['name'] = $name;
            }

            if ($name && ($name !== $brand->getRawOriginal('name') || empty($brand->slug))) {
                $columns['slug'] = $this->uniqueSlug(base: slugFromText(text: $name, fallback: 'brand'), query: $this->model->newQuery(), ignoreId: $brand->id);
            }

            if ($image !== null) {
                $columns['image'] = $this->updateFile(self::IMAGE_DIRECTORY, $brand->image, 'webp', $image);
                $columns['image_storage_type'] = $this->storageDisk();
            }

            $brand->update($columns);

            $this->syncTranslations($brand->id, $data);
            $this->syncSeoMetaInfo($brand, $data, $metaImage);

            return $brand->refresh();
        });
    }

    public function getIds(array $filters = []): array
    {
        return $this->applyFilters($this->query(), $filters)->pluck('id')->toArray();
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        if (! $this->query()->whereKey($id)->exists()) {
            return false;
        }

        if ($this->query()->whereKey($id)->update(['status' => $status]) > 0) {
            AppCache::forgetGroup(CacheGroup::BRANDS, CacheGroup::PRODUCTS);
        }

        return true;
    }

    public function updateWhere(array $params, array $data): int
    {
        $updatedCount = $this->query()->where($params)->update($data);

        if ($updatedCount > 0) {
            AppCache::forgetGroup(...$this->groupsChangedBy(data: $data));
        }

        return $updatedCount;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $isWritten = (bool) $this->query()->updateOrInsert($params, $data);

        AppCache::forgetGroup(...$this->groupsChangedBy(data: $data));

        return $isWritten;
    }

    private function groupsChangedBy(array $data): array
    {
        return array_key_exists('status', $data) ? [CacheGroup::BRANDS, CacheGroup::PRODUCTS] : [CacheGroup::BRANDS];
    }

    public function delete(mixed $id): bool
    {
        $brand = $this->query()->find($id);

        if ($brand === null) {
            return false;
        }

        return (bool) DB::transaction(function () use ($brand): bool {
            if ($brand->image) {
                $this->deleteFile(filePath: self::IMAGE_DIRECTORY.$brand->image);
            }

            $this->deleteTranslations([$brand->id]);
            $this->deleteSeoMetaInfo($brand->id);

            return (bool) $brand->delete();
        });
    }

    /** @return array{active: int, inactive: int} */
    public function getStatusCounts(?string $searchValue = null, array $filters = []): array
    {
        $query = $this->query()
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $likeValue = $this->escapeLikeWildcards($searchValue);
                $inner->where('name', 'like', "%{$likeValue}%")
                    ->when(is_numeric($searchValue), fn (Builder $query) => $query->orWhere('id', $searchValue))
                    ->orWhereIn('id', $this->translatedIds(searchValue: $searchValue));
            }));

        $this->applyFilters($query, $filters);

        $counts = $query->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'active' => (int) ($counts[1] ?? 0),
            'inactive' => (int) ($counts[0] ?? 0),
        ];
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function isNameTaken(string $name, string $locale, mixed $excludeId = null, ?string $businessModule = null): bool
    {
        return $this->isLocaleValueTaken(
            query: $this->model->newQuery()->businessModule($businessModule ?? $this->businessModule()),
            field: 'name',
            locale: $locale,
            value: $name,
            excludeId: $excludeId,
        );
    }

    public function getBusinessModule(mixed $brandId): string
    {
        return $this->model->newQuery()->where('id', $brandId)->value('business_module') ?? BusinessModule::RETAIL;
    }

    public function getActiveIdByName(string $name): ?int
    {
        $id = $this->query()->active()->where('name', 'like', "%{$name}%")->value('id');
        if ($id) {
            return (int) $id;
        }

        $translatedId = $this->translatedIds(searchValue: $name)[0] ?? null;

        return $translatedId ? (int) $translatedId : null;
    }

    public function getActiveWithProductCounts(int $limit, ?string $nameLike = null): Collection
    {
        return $this->query()
            ->active()
            ->withCount(['brandProducts' => fn (Builder $q) => $q->businessModule($this->businessModule())])
            ->having('brand_products_count', '>', 0)
            ->when($nameLike, fn (Builder $q) => $q->where('name', 'like', "%{$nameLike}%"))
            ->orderByDesc('brand_products_count')
            ->limit($limit)
            ->get();
    }

    public function getCachedActiveList(?Closure $productCounts = null, ?int $limit = null): Collection
    {
        return AppCache::rememberStale(
            group: [CacheGroup::BRANDS, CacheGroup::PRODUCTS],
            key: self::ACTIVE_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage(), 'limit' => $limit],
            build: function () use ($productCounts, $limit): Collection {
                $brands = $this->getList(
                    dataLimit: $limit ?? 'all',
                    page: 1,
                    withCount: $productCounts === null ? [self::COUNT_RELATION_PRODUCTS] : [],
                    filters: ['status' => 1],
                    sortBy: self::SORT_PRIORITY,
                    productCounts: $productCounts?->__invoke(),
                );

                return $brands instanceof LengthAwarePaginator ? $brands->getCollection() : $brands;
            },
        );
    }

    private function stampProductCounts(Collection $brands, array $counts): Collection
    {
        foreach ($brands as $brand) {
            $brand->setAttribute(self::PRODUCT_COUNT_ATTRIBUTE, $counts[(int) $brand->getKey()] ?? 0);
            $brand->syncOriginalAttribute(self::PRODUCT_COUNT_ATTRIBUTE);
        }

        return $brands;
    }

    public function stampCachedProductCounts(Collection|LengthAwarePaginator $brands): Collection|LengthAwarePaginator
    {
        $brandIds = [];

        foreach ($brands as $brand) {
            $brandIds[] = (int) $brand->id;
        }

        $counts = $this->getCachedProductCounts(brandIds: $brandIds);

        foreach ($brands as $brand) {
            $brand->setAttribute(self::PRODUCT_COUNT_ATTRIBUTE, $counts[$brand->id] ?? 0);
        }

        return $brands;
    }

    /** @return array<int, int> */
    private function getCachedProductCounts(array $brandIds): array
    {
        $brandIds = array_values(array_unique($brandIds));
        sort($brandIds);

        if ($brandIds === []) {
            return [];
        }

        return AppCache::rememberStale(
            group: [CacheGroup::BRANDS, CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::SETTINGS],
            key: self::PRODUCT_COUNTS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'brand_ids' => $brandIds],
            build: fn (): array => $this->query()
                ->select('id')
                ->whereIn('id', $brandIds)
                ->withCount(self::COUNT_RELATION_PRODUCTS)
                ->pluck(self::PRODUCT_COUNT_ATTRIBUTE, 'id')
                ->map(fn (mixed $count): int => (int) $count)
                ->all(),
        );
    }

    public function getCachedMenuList(int $limit, ?Closure $productCounts = null): Collection
    {
        $limit = max(1, $limit);

        return AppCache::rememberStale(
            group: [CacheGroup::BRANDS, CacheGroup::PRODUCTS],
            key: self::MENU_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => getDefaultLanguage(), 'limit' => $limit],
            build: fn (): Collection => $this->getList(
                dataLimit: $limit,
                page: 1,
                withCount: $productCounts === null ? [self::COUNT_RELATION_PRODUCTS => fn (Builder $builder) => $builder->active()] : [],
                filters: ['status' => 1],
                sortBy: self::SORT_ACTIVE_PRODUCTS_FIRST,
                productCounts: $productCounts?->__invoke(),
            )->getCollection(),
        );
    }

    public function getCachedFacetList(
        ?string $offerType = null,
        ?int $dealId = null,
        array $filters = [],
        array $productCountFilters = [],
        ?Closure $productCounts = null,
    ): SupportCollection {
        $filters = array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS));
        $productCountFilters = array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS));

        return AppCache::rememberStale(
            group: [CacheGroup::BRANDS, CacheGroup::PRODUCTS, CacheGroup::PROMOTIONS],
            key: self::FACET_LIST_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'locale' => getDefaultLanguage(),
                'offer' => in_array($offerType, ProductRetailService::STOREFRONT_OFFER_TYPES, true) ? $offerType : null,
                'deal_id' => $dealId,
                'filters' => $filters,
                'count_filters' => $productCountFilters,
            ],
            build: fn (): SupportCollection => $this->getFacetRows(brands: $this->getList(
                dataLimit: 'all',
                withCount: $productCounts === null ? [self::COUNT_RELATION_PRODUCTS] : [],
                filters: ['status' => 1, ...$filters],
                sortBy: self::SORT_PRIORITY,
                productCountFilters: $productCountFilters,
                productCounts: $productCounts?->__invoke(),
            )),
        );
    }

    /** @return array{rows: SupportCollection, total: int} */
    public function getCachedFacetListHead(
        int $limit,
        ?string $offerType = null,
        ?int $dealId = null,
        array $filters = [],
        array $productCountFilters = [],
        ?Closure $productCounts = null,
    ): array {
        $getList = fn (): SupportCollection => $this->getCachedFacetList(
            offerType: $offerType,
            dealId: $dealId,
            filters: $filters,
            productCountFilters: $productCountFilters,
            productCounts: $productCounts,
        );

        return AppCache::rememberStale(
            group: [CacheGroup::BRANDS, CacheGroup::PRODUCTS, CacheGroup::PROMOTIONS],
            key: self::FACET_HEAD_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'locale' => getDefaultLanguage(),
                'offer' => in_array($offerType, ProductRetailService::STOREFRONT_OFFER_TYPES, true) ? $offerType : null,
                'deal_id' => $dealId,
                'filters' => array_intersect_key($filters, array_flip(self::FACET_FILTER_KEYS)),
                'count_filters' => array_intersect_key($productCountFilters, array_flip(self::FACET_COUNT_FILTER_KEYS)),
                'limit' => $limit,
            ],
            build: function () use ($getList, $limit): array {
                $list = $getList();

                return ['rows' => $list->take($limit)->values(), 'total' => $list->count()];
            },
        );
    }

    private function getFacetRows(Collection $brands): SupportCollection
    {
        return $brands->toBase()->map(fn (Brand $brand): Fluent => new Fluent([
            'id' => $brand->id,
            'name' => $brand->name,
            'slug' => $brand->slug,
            'brand_products_count' => $brand->brand_products_count,
        ]));
    }
}
