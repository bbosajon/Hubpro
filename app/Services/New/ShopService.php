<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Shop;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\FileManagerTrait;
use App\Traits\GeneratesUniqueSlug;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator as PagePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\LazyCollection;

class ShopService extends BaseService
{
    use FileManagerTrait {
        update as updateFile;
        delete as deleteFile;
    }
    use GeneratesUniqueSlug;

    public const IN_HOUSE_ID = 0;

    public const AUTHOR_TYPE_ADMIN = 'admin';

    public const AUTHOR_TYPE_VENDOR = 'vendor';

    public const AUTHOR_TYPE_SELLER = 'seller';

    private const ORDER_SELLER_IS_ADMIN = 'admin';

    private const ORDER_SELLER_IS_SELLER = 'seller';

    public const DEFAULT_IMAGE = 'def.png';

    public const SETUP_GUIDE_APP_STEPS = ['shop_setup', 'add_new_product', 'order_setup', 'withdraw_setup', 'payment_information'];

    public const FILTER_VISIBLE = 'visible';

    public const FILTER_OWNERS = 'owners';

    public const FILTER_SELLER_APPROVED = 'seller_approved';

    public const FILTER_SELLER_VERIFIED = 'seller_verified';

    public const FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE = 'has_active_products_in_module';

    public const FILTER_PRODUCT_CATEGORY_TREE = 'product_category_tree';

    public const FILTER_INCLUDE_IN_HOUSE = 'include_in_house';

    public const FILTER_WITH_IMAGE = 'with_image';

    public const FILTER_PRIORITY_SETUP = 'priority_setup';

    protected const TOP_VENDOR_PRIORITY_SETTING = 'top_vendor_list_priority';

    private const MINIMUM_RATING_POINTS = ['4', '3.5', '3', '2'];

    private const POSITIVE_RATING = 4;

    protected const PRIORITY_HIDE = 'hide';

    protected const PRIORITY_DESC = 'desc';

    protected const PRIORITY_SORT_ORDER = 'order';

    private const PRIORITY_SORT_MOST_ORDER = 'most_order';

    protected const PRIORITY_SORT_REVIEWS_COUNT = 'reviews_count';

    protected const PRIORITY_SORT_RATING = 'rating';

    protected const PRIORITY_SORT_RATING_AND_REVIEW = 'rating_and_review';

    private const PRIORITY_SORT_FIRST_CREATED = 'first_created';

    private const PRIORITY_SORT_NAME_ASC = 'a_to_z';

    private const PRIORITY_SORT_NAME_DESC = 'z_to_a';

    private const LISTED_RATING_PRECISION = 2;

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const SORT_NAME_ASC = 'a-z';

    public const SORT_NAME_DESC = 'z-a';

    public const SORT_RANDOM = 'random';

    public const SORT_GIVEN = 'given';

    public const SORT_PRIORITY = 'priority';

    private const ABILITY_TYPE_IN_HOUSE = 'inhouse';

    private const ABILITY_TYPE_VENDOR = 'vendor';

    public const SORT_AUTHOR_TYPE_ASC = 'author-type';

    public const VENDOR_ORDER_NAME_ASC = 'asc';

    public const VENDOR_ORDER_NAME_DESC = 'desc';

    public const VENDOR_ORDER_PRODUCTS_DESC = 'highest-products';

    public const VENDOR_ORDER_PRODUCTS_ASC = 'lowest-products';

    public const VENDOR_ORDER_RATING_DESC = 'rating-high-to-low';

    public const VENDOR_ORDER_RATING_ASC = 'rating-low-to-high';

    private const SELLER_STATUS_APPROVED = 'approved';

    private const MINIMUM_ORDER_AMOUNT_SETTING = 'minimum_order_amount';

    private const IN_HOUSE_VACATION_SETTING = 'vacation_add';

    private const TEMPORARY_CLOSE_SETTING = 'temporary_close';

    private const DOCUMENT_DIRECTORY = 'shop/documents/';

    /** @var array<string, string> */
    private const IMAGE_DIRECTORIES = [
        'image' => 'shop/',
        'banner' => 'shop/banner/',
        'bottom_banner' => 'shop/banner/',
        'offer_banner' => 'shop/banner/',
    ];

    /** @var array<int, string> */
    public const VACATION_DURATION_TYPES = [
        self::VACATION_ONE_DAY,
        self::VACATION_UNTIL_CHANGED,
        self::VACATION_CUSTOM,
    ];

    public const VACATION_ONE_DAY = 'one_day';

    public const VACATION_UNTIL_CHANGED = 'until_change';

    public const VACATION_CUSTOM = 'custom';

    private const VACATION_DISPLAY_FORMAT = 'd M Y h:i A';

    /** @var array<string, string> */
    private const STOREFRONT_SHOP_ROUTES = [
        BusinessModule::RETAIL => 'vendor-shop',
        BusinessModule::WHOLESALE => 'wholesale.shop',
        BusinessModule::AUCTION => 'auction.shop',
    ];

    public const TEMPORARY_CLOSE_COLUMNS = [
        BusinessModule::RETAIL => 'temporary_close',
        BusinessModule::WHOLESALE => 'wholesale_temporary_close',
        BusinessModule::AUCTION => 'auction_temporary_close',
    ];

    private const INDEXABLE_CHUNK_SIZE = 1000;

    private const RATING_TIE_SCALE = 10;

    private const TOP_VENDORS_CACHE_KEY = 'shops.top-vendors';

    private const TOP_VENDOR_SAMPLE_POOL_SIZE = 30;

    private const TOP_VENDOR_SAMPLE_POOL = 'sample_pool';

    private const DIRECTORY_CACHE_KEY = 'shops.directory';

    private const TEMPORARY_CLOSE_CACHE_KEY = 'shops.temporary-close';

    private const CACHED_DIRECTORY_PAGE_LIMIT = 50;

    private const VENDOR_DIRECTORY_ORDERS = [
        self::VENDOR_ORDER_NAME_ASC,
        self::VENDOR_ORDER_NAME_DESC,
        self::VENDOR_ORDER_PRODUCTS_DESC,
        self::VENDOR_ORDER_PRODUCTS_ASC,
        self::VENDOR_ORDER_RATING_DESC,
        self::VENDOR_ORDER_RATING_ASC,
    ];

    private const TOP_VENDOR_FIGURES = ['products_count', 'review_count', 'total_rating', 'average_rating', 'positive_review_count'];

    private const SHOP_PRODUCT_FIGURES_CACHE_KEY = 'shops.product-figures';

    private const IN_HOUSE_FIGURES_CACHE_KEY = 'shops.in-house-figures';

    private const OWNER_FIGURE_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::SETTINGS];

    private const OWNER_FIGURE_PRODUCT_COUNT = 'product_count';

    private const OWNER_FIGURE_REVIEW_COUNT = 'review_count';

    private const OWNER_FIGURE_RATING_SUM = 'rating_sum';

    private const OWNER_FIGURE_POSITIVE_REVIEW_COUNT = 'positive_review_count';

    private const OWNER_FIGURE_AVERAGE_RATING = 'average_rating';

    private const OWNER_FIGURE_AGGREGATES = [
        self::OWNER_FIGURE_PRODUCT_COUNT => 'COALESCE(SUM(product_count), 0)',
        self::OWNER_FIGURE_REVIEW_COUNT => 'COALESCE(SUM(review_count), 0)',
        self::OWNER_FIGURE_RATING_SUM => 'SUM(rating_sum)',
        self::OWNER_FIGURE_POSITIVE_REVIEW_COUNT => 'COALESCE(SUM(positive_review_count), 0)',
        self::OWNER_FIGURE_AVERAGE_RATING => 'CAST(SUM(rating_sum) AS DECIMAL(30, 10)) / NULLIF(SUM(review_count), 0)',
    ];

    private const SHOP_ORDER_COUNT_CACHE_KEY = 'shops.order-count';

    private const SHOP_PAGE_FACETS_CACHE_KEY = 'shops.page-facets';

    private const SHOP_PAGE_FACET_PART_CACHE_KEY = 'shops.page-facet-part';

    private const SHOP_PAGE_FACET_CACHE_GROUPS = [...self::OWNER_FIGURE_CACHE_GROUPS, CacheGroup::PROMOTIONS];

    private const EMPTY_SHOP_FIGURES = [
        'products_count' => 0,
        'rating_count' => 0,
        'total_rating' => 0,
        'average_rating' => null,
        'positive_percentage' => 0,
        'orders_count' => 0,
    ];

    private ?bool $hasOwnerFigureSummary = null;

    public function __construct(Shop $shop)
    {
        parent::__construct($shop);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
        array $sortIds = [],
    ): Collection|LengthAwarePaginator {
        $query = $this->listQuery(
            searchValue: $searchValue,
            relations: $relations,
            withCount: $withCount,
            filters: $filters,
            sortBy: $sortBy,
            sortIds: $sortIds,
        );

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $this->columnFilters($filters)));
    }

    public function getCursorList(
        ?string $searchValue = null,
        int $dataLimit = DEFAULT_DATA_LIMIT,
        ?string $cursor = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): CursorPaginator {
        return $this->listQuery(
            searchValue: $searchValue,
            relations: $relations,
            withCount: $withCount,
            filters: $filters,
            sortBy: $sortBy,
        )
            ->cursorPaginate(perPage: $dataLimit, cursor: $cursor)
            ->appends($this->listQueryString($searchValue, $sortBy, $this->columnFilters($filters)));
    }

    protected function listQuery(
        ?string $searchValue,
        array $relations,
        array $withCount,
        array $filters,
        ?string $sortBy,
        array $sortIds = [],
    ): Builder {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where('name', 'like', "%{$searchValue}%"));

        if (! empty($filters[self::FILTER_VISIBLE])) {
            $query->where(fn (Builder $outer) => $outer
                ->where('author_type', self::AUTHOR_TYPE_ADMIN)
                ->orWhereHas('seller', fn (Builder $seller) => $seller->where('status', self::SELLER_STATUS_APPROVED)));
        }

        if (! empty($filters[self::FILTER_OWNERS])) {
            $owners = $filters[self::FILTER_OWNERS];
            $query->where(fn (Builder $outer) => $outer
                ->when($owners['in_house'] ?? false, fn (Builder $inner) => $inner->orWhere('author_type', self::AUTHOR_TYPE_ADMIN))
                ->when($owners['seller_ids'] ?? [], fn (Builder $inner, array $sellerIds) => $inner->orWhere(
                    fn (Builder $vendor) => $vendor->where('author_type', self::AUTHOR_TYPE_VENDOR)->whereIn('seller_id', $sellerIds),
                )));
        }

        if (! empty($filters[self::FILTER_WITH_IMAGE])) {
            $query->whereNotNull('image')->whereNotIn('image', ['', self::DEFAULT_IMAGE]);
        }

        if (! empty($filters[self::FILTER_INCLUDE_IN_HOUSE])) {
            $query->where(fn (Builder $outer) => $outer
                ->where(fn (Builder $vendor) => $this->applyVendorFilters(
                    $vendor->where('author_type', '!=', self::AUTHOR_TYPE_ADMIN),
                    $filters,
                ))
                ->orWhere(fn (Builder $inHouse) => $this->applyProductFilters(
                    $inHouse->where('author_type', self::AUTHOR_TYPE_ADMIN),
                    $filters,
                    relation: 'inHouseProducts',
                )));
        } else {
            $this->applyVendorFilters($query, $filters);
        }

        if (! empty($filters[self::FILTER_PRIORITY_SETUP])) {
            $this->applyPriorityRules(
                query: $query,
                priority: $filters[self::FILTER_PRIORITY_SETUP],
                businessModule: BusinessModule::RETAIL,
                includeInHouse: true,
                ratingPrecision: self::LISTED_RATING_PRECISION,
            );
        }

        match ($sortBy) {
            self::SORT_GIVEN => $sortIds === []
                ? $query->orderByDesc('id')
                : $query->orderByRaw('FIELD(shops.id, '.implode(',', array_map('intval', $sortIds)).')'),
            self::SORT_OLDEST => $query->orderBy('id'),
            self::SORT_NAME_ASC => $query->orderBy('name'),
            self::SORT_NAME_DESC => $query->orderByDesc('name'),
            self::SORT_RANDOM => $query->inRandomOrder(),
            self::SORT_AUTHOR_TYPE_ASC => $query->orderBy('author_type')->orderByDesc('id'),
            self::SORT_PRIORITY => $this->applyPriorityOrder(
                query: $query,
                priority: $filters[self::FILTER_PRIORITY_SETUP] ?? [],
                businessModule: BusinessModule::RETAIL,
                includeInHouse: true,
                ratingPrecision: self::LISTED_RATING_PRECISION,
            )->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $this->applyFilters($query, $this->columnFilters($filters));

        return $query;
    }

    private function columnFilters(array $filters): array
    {
        unset(
            $filters[self::FILTER_VISIBLE],
            $filters[self::FILTER_OWNERS],
            $filters[self::FILTER_SELLER_APPROVED],
            $filters[self::FILTER_SELLER_VERIFIED],
            $filters[self::FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE],
            $filters[self::FILTER_PRODUCT_CATEGORY_TREE],
            $filters[self::FILTER_INCLUDE_IN_HOUSE],
            $filters[self::FILTER_WITH_IMAGE],
            $filters[self::FILTER_PRIORITY_SETUP],
        );

        return $filters;
    }

    protected function getVendorListing(?string $shopName = null, ?string $orderBy = null): Builder
    {
        $query = $this->query()
            ->active()
            ->applyNameFilter($shopName)
            ->select($this->model->qualifyColumn('*'))
            ->selectRaw($this->productCountExpression(businessModule: BusinessModule::RETAIL).' AS products_count')
            ->selectRaw($this->reviewCountExpression(businessModule: BusinessModule::RETAIL).' AS review_count')
            ->selectRaw($this->ratingTotalExpression(businessModule: BusinessModule::RETAIL).' AS total_rating')
            ->selectRaw($this->averageRatingExpression(businessModule: BusinessModule::RETAIL).' AS average_rating')
            ->selectRaw($this->positiveReviewCountExpression(businessModule: BusinessModule::RETAIL).' AS positive_review_count')
            ->withCasts([
                'products_count' => 'integer',
                'review_count' => 'integer',
                'total_rating' => 'integer',
                'average_rating' => 'float',
                'positive_review_count' => 'integer',
            ]);

        return $this->applyVendorOrdering(query: $query, orderBy: $orderBy);
    }

    public function getCachedTopVendorRail(int $limit, int $productSample, Closure $sellerOrderCounts): Collection
    {
        $samplePoolSize = max($productSample, self::TOP_VENDOR_SAMPLE_POOL_SIZE);
        $ranking = AppCache::rememberStale(
            group: [CacheGroup::SHOPS, CacheGroup::PRODUCTS],
            key: self::TOP_VENDORS_CACHE_KEY,
            params: ['module' => BusinessModule::RETAIL, 'limit' => $limit, self::TOP_VENDOR_SAMPLE_POOL => $samplePoolSize],
            build: fn (): array => $this->rankTopVendors(
                limit: $limit,
                priority: $this->getTopVendorPriority(),
                sellerOrderCounts: $sellerOrderCounts,
                samplePoolSize: $samplePoolSize,
            ),
        );

        if ($ranking === []) {
            return new Collection;
        }

        $railQuery = $this->query()
            ->whereIn($this->model->qualifyColumn('id'), array_keys($ranking))
            ->with([
                'seller',
                'seller.coupon' => fn ($relation) => $relation->businessModule(BusinessModule::RETAIL),
            ]);

        $this->applyVendorFilters($railQuery, [self::FILTER_SELLER_APPROVED => true]);

        $shops = $railQuery->get()->keyBy('id');
        $this->loadSampledProducts(shops: $shops, sampledIds: array_map(
            fn (array $figures): array => collect($figures[self::TOP_VENDOR_SAMPLE_POOL])->shuffle()->take($productSample)->values()->all(),
            $ranking,
        ));
        $rankedShops = new Collection(array_values(array_filter(
            array_map(fn (int $shopId): ?Model => $shops->get($shopId), array_keys($ranking)),
        )));

        return $rankedShops->each(function (Model $shop) use ($ranking): void {
            $figures = $ranking[$shop->id];

            foreach (self::TOP_VENDOR_FIGURES as $figure) {
                $shop->setAttribute($figure, $figures[$figure]);
            }

            $shop->seller?->setAttribute('orders_count', $figures['orders_count']);

            $this->attachVendorStats($shop);
            $shop->coupon_list = $shop->seller?->coupon;
        });
    }

    /** @param  array<int, array<int, int>>  $sampledIds */
    private function loadSampledProducts(Collection $shops, array $sampledIds): void
    {
        $productIds = array_merge(...array_values($sampledIds));
        $products = $productIds === [] ? new Collection : $this->model->products()->getRelated()->newQuery()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->with(ProductService::RETAIL_DETAIL_RELATION)
            ->whereKey($productIds)
            ->get()
            ->keyBy('id');

        $shops->each(fn (Model $shop): Model => $shop->setRelation('products', new Collection(array_values(array_filter(array_map(
            fn (int $productId): ?Model => $products->get($productId),
            $sampledIds[$shop->id] ?? [],
        ))))));
    }

    /** @return array<int, array<int, int>> */
    private function getSampleProductPools(Collection $shops, int $poolSize): array
    {
        $shops->load(['products' => fn (HasMany $relation) => $relation->withoutGlobalScope('translate')
            ->select([$relation->getRelated()->qualifyColumn('id'), $relation->getQualifiedForeignKeyName()])
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->inRandomOrder()
            ->limit($poolSize)]);

        return $shops->mapWithKeys(fn (Model $shop): array => [
            (int) $shop->id => array_map(intval(...), $shop->products->modelKeys()),
        ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function rankTopVendors(int $limit, ?array $priority, Closure $sellerOrderCounts, int $samplePoolSize): array
    {
        $query = $this->query()
            ->select($this->model->qualifyColumn('*'))
            ->selectRaw($this->productCountExpression(businessModule: BusinessModule::RETAIL).' AS products_count')
            ->selectRaw($this->reviewCountExpression(businessModule: BusinessModule::RETAIL).' AS review_count')
            ->selectRaw($this->ratingTotalExpression(businessModule: BusinessModule::RETAIL).' AS total_rating')
            ->selectRaw($this->averageRatingExpression(businessModule: BusinessModule::RETAIL).' AS average_rating')
            ->selectRaw($this->positiveReviewCountExpression(businessModule: BusinessModule::RETAIL).' AS positive_review_count')
            ->withCasts([
                'products_count' => 'integer',
                'review_count' => 'integer',
                'total_rating' => 'integer',
                'average_rating' => 'float',
                'positive_review_count' => 'integer',
            ]);

        $this->applyVendorFilters($query, [
            self::FILTER_SELLER_APPROVED => true,
            self::FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE => BusinessModule::RETAIL,
        ]);

        if ($priority !== null) {
            $this->applyPriorityRules(query: $query, priority: $priority, businessModule: BusinessModule::RETAIL);
            $this->applyPriorityOrder(query: $query, priority: $priority, businessModule: BusinessModule::RETAIL);
        }

        $shops = $query->orderBy($this->model->qualifyColumn('id'))->limit($limit)->get();
        $orderCounts = $this->getSellerOrderCounts(shops: $shops, sellerOrderCounts: $sellerOrderCounts);
        $samplePools = $this->getSampleProductPools(shops: $shops, poolSize: $samplePoolSize);

        return $shops
            ->mapWithKeys(fn (Model $shop): array => [(int) $shop->id => [
                ...collect(self::TOP_VENDOR_FIGURES)->mapWithKeys(fn (string $figure): array => [$figure => $shop->getAttribute($figure)])->all(),
                'orders_count' => $orderCounts[(int) $shop->seller_id] ?? 0,
                self::TOP_VENDOR_SAMPLE_POOL => $samplePools[(int) $shop->id] ?? [],
            ]])
            ->all();
    }

    /** @return array<int, int> */
    private function getSellerOrderCounts(Collection $shops, Closure $sellerOrderCounts): array
    {
        $sellerIds = $shops->pluck('seller_id')->filter()->map(fn (mixed $sellerId): int => (int) $sellerId)->unique()->values()->all();

        return $sellerIds === [] ? [] : $sellerOrderCounts($sellerIds, ['business_module' => BusinessModule::RETAIL]);
    }

    protected function getTopVendorPriority(): ?array
    {
        $priority = getWebConfig(name: self::TOP_VENDOR_PRIORITY_SETTING);

        return is_array($priority) && ($priority['custom_sorting_status'] ?? 0) == 1 ? $priority : null;
    }

    public function getCachedVendorDirectory(?string $shopName, ?string $orderBy, ?Model $inHouseShop, int $perPage, Closure $sellerOrderCounts, int $page = 1): LengthAwarePaginator
    {
        $orderBy = in_array($orderBy, self::VENDOR_DIRECTORY_ORDERS, true) ? $orderBy : null;

        $directoryPage = filled($shopName) || $page > self::CACHED_DIRECTORY_PAGE_LIMIT
            ? $this->sliceVendorDirectory(shopName: $shopName, orderBy: $orderBy, inHouseShop: $inHouseShop, perPage: $perPage, page: $page)
            : AppCache::rememberStale(
                group: [CacheGroup::SHOPS, CacheGroup::PRODUCTS],
                key: self::DIRECTORY_CACHE_KEY,
                params: [
                    'module' => BusinessModule::RETAIL,
                    'sort' => $orderBy,
                    'limit' => $perPage,
                    'page' => $page,
                    'in_house_shop' => $inHouseShop === null ? null : [
                        'seller_id' => $inHouseShop->seller_id,
                        'author_type' => $inHouseShop->author_type,
                        'name' => $inHouseShop->name,
                        'products_count' => (int) $inHouseShop->products_count,
                        'average_rating' => round((float) $inHouseShop->average_rating, self::RATING_TIE_SCALE),
                    ],
                ],
                build: fn (): array => $this->sliceVendorDirectory(shopName: null, orderBy: $orderBy, inHouseShop: $inHouseShop, perPage: $perPage, page: $page),
            );

        $shops = $this->hydrateVendorDirectory(shopIds: $directoryPage['shop_ids'], sellerOrderCounts: $sellerOrderCounts);

        if ($directoryPage['in_house_index'] !== null && $inHouseShop !== null) {
            $shops->splice($directoryPage['in_house_index'], 0, [$inHouseShop]);
        }

        return new PagePaginator(
            items: $shops,
            total: $directoryPage['total'],
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    /** @return array{shop_ids: array<int, int>, in_house_index: ?int, total: int} */
    private function sliceVendorDirectory(?string $shopName, ?string $orderBy, ?Model $inHouseShop, int $perPage, int $page): array
    {
        $vendors = $this->getVendorListing(shopName: $shopName, orderBy: $orderBy);

        if ($inHouseShop === null) {
            return [
                'shop_ids' => $this->pluckShopIds(query: (clone $vendors)->forPage($page, $perPage)),
                'in_house_index' => null,
                'total' => $vendors->toBase()->getCountForPagination(),
            ];
        }

        $vendors = (clone $vendors)->whereNot(fn (Builder $sameOwner) => $sameOwner
            ->where($this->model->qualifyColumn('seller_id'), $inHouseShop->seller_id)
            ->where($this->model->qualifyColumn('author_type'), $inHouseShop->author_type));

        $inHouseRank = $this->countVendorsRankedBefore(vendors: $vendors, inHouseShop: $inHouseShop, orderBy: $orderBy);
        $pageOffset = ($page - 1) * $perPage;
        $isInHouseOnPage = $inHouseRank >= $pageOffset && $inHouseRank < $pageOffset + $perPage;

        return [
            'shop_ids' => $this->pluckShopIds(query: (clone $vendors)
                ->offset($inHouseRank < $pageOffset ? $pageOffset - 1 : $pageOffset)
                ->limit($isInHouseOnPage ? $perPage - 1 : $perPage)),
            'in_house_index' => $isInHouseOnPage ? $inHouseRank - $pageOffset : null,
            'total' => $vendors->toBase()->getCountForPagination() + 1,
        ];
    }

    /** @return array<int, int> */
    private function pluckShopIds(Builder $query): array
    {
        return $query->toBase()
            ->pluck($this->model->qualifyColumn('id'))
            ->map(fn (mixed $shopId): int => (int) $shopId)
            ->all();
    }

    private function hydrateVendorDirectory(array $shopIds, Closure $sellerOrderCounts): Collection
    {
        if ($shopIds === []) {
            return new Collection;
        }

        $shops = $this->getVendorListing()
            ->whereIn($this->model->qualifyColumn('id'), $shopIds)
            ->with('seller')
            ->get()
            ->keyBy('id');
        $orderCounts = $this->getSellerOrderCounts(shops: $shops, sellerOrderCounts: $sellerOrderCounts);

        $shops->each(function (Model $shop) use ($orderCounts): void {
            $shop->seller?->setAttribute('orders_count', $orderCounts[(int) $shop->seller_id] ?? 0);
            $this->attachVendorStats($shop);
        });

        return new Collection(array_values(array_filter(
            array_map(fn (int $shopId): ?Model => $shops->get($shopId), $shopIds),
        )));
    }

    public function prependInHouseShop(Collection $vendors, ?Model $inHouseShop): Collection
    {
        if ($inHouseShop === null) {
            return $vendors;
        }

        return $vendors
            ->reject(fn (Model $shop): bool => $shop->seller_id === $inHouseShop->seller_id
                && $shop->author_type === $inHouseShop->author_type)
            ->prepend($inHouseShop);
    }

    protected function applyVendorOrdering(Builder $query, ?string $orderBy): Builder
    {
        $name = $this->model->qualifyColumn('name');
        $id = $this->model->qualifyColumn('id');
        $productCount = new Expression($this->productCountExpression(businessModule: BusinessModule::RETAIL));
        $averageRating = new Expression($this->averageRatingExpression(businessModule: BusinessModule::RETAIL));

        return match ($orderBy) {
            self::VENDOR_ORDER_NAME_ASC => $query->orderBy($name)->orderByDesc($id),
            self::VENDOR_ORDER_NAME_DESC => $query->orderByDesc($name)->orderByDesc($id),
            self::VENDOR_ORDER_PRODUCTS_DESC => $query->orderByDesc($productCount)->orderByDesc($id),
            self::VENDOR_ORDER_PRODUCTS_ASC => $query->orderBy($productCount)->orderByDesc($id),
            self::VENDOR_ORDER_RATING_DESC => $query->orderByDesc($averageRating)->orderByDesc($id),
            self::VENDOR_ORDER_RATING_ASC => $query->orderBy($averageRating)->orderByDesc($id),
            default => $query->orderBy($id),
        };
    }

    private function countVendorsRankedBefore(Builder $vendors, Model $inHouseShop, ?string $orderBy): int
    {
        $name = $this->model->qualifyColumn('name');
        $productCount = new Expression($this->productCountExpression(businessModule: BusinessModule::RETAIL));
        $roundedAverageRating = new Expression('ROUND('.$this->averageRatingExpression(businessModule: BusinessModule::RETAIL).', '.self::RATING_TIE_SCALE.')');
        $inHouseRating = round((float) $inHouseShop->average_rating, self::RATING_TIE_SCALE);

        $comparison = match ($orderBy) {
            self::VENDOR_ORDER_NAME_ASC => [$name, '<', (string) $inHouseShop->name],
            self::VENDOR_ORDER_NAME_DESC => [$name, '>', (string) $inHouseShop->name],
            self::VENDOR_ORDER_PRODUCTS_DESC => [$productCount, '>', (int) $inHouseShop->products_count],
            self::VENDOR_ORDER_PRODUCTS_ASC => [$productCount, '<', (int) $inHouseShop->products_count],
            self::VENDOR_ORDER_RATING_DESC => [$roundedAverageRating, '>', $inHouseRating],
            self::VENDOR_ORDER_RATING_ASC => [$roundedAverageRating, '<', $inHouseRating],
            default => null,
        };

        if ($comparison === null) {
            return 0;
        }

        [$term, $operator, $value] = $comparison;

        return (clone $vendors)->reorder()->where($term, $operator, $value)->count();
    }

    private function attachVendorStats(Model $shop): void
    {
        $reviewCount = (int) $shop->review_count;

        $shop->orders_count = $shop->seller->orders_count ?? 0;
        $shop->positive_review = $reviewCount === 0
            ? 0
            : ((int) $shop->positive_review_count * 100) / $reviewCount;
        $shop->is_vacation_mode_now = $this->isOnVacationNow(shop: $shop);

        unset($shop->positive_review_count);
    }

    protected function ownedProductQuery(string $businessModule, bool $isInHouse = false): Builder
    {
        $relation = Relation::noConstraints(fn (): HasMany => $isInHouse ? $this->model->inHouseProducts() : $this->model->products());

        return $relation->getRelated()->newQuery()
            ->mergeConstraintsFrom($relation->getQuery())
            ->whereColumn($relation->getQualifiedForeignKeyName(), $relation->getQualifiedParentKeyName())
            ->active()
            ->businessModule($businessModule);
    }

    protected function ownedReviewQuery(string $businessModule, bool $isInHouse = false): Builder
    {
        return $this->activeReviewQuery(productQuery: $this->ownedProductQuery(businessModule: $businessModule, isInHouse: $isInHouse));
    }

    private function activeReviewQuery(Builder $productQuery): Builder
    {
        $relation = Relation::noConstraints(fn (): HasMany => $this->model->products()->getRelated()->reviews());
        $productKey = $relation->getRelated()->qualifyColumn($relation->getForeignKeyName());

        return $relation->getRelated()->newQuery()
            ->where($relation->getRelated()->qualifyColumn('status'), 1)
            ->whereIn($productKey, $productQuery->select($relation->getQualifiedParentKeyName()));
    }

    /**
     * @return array{products_count: int, rating_count: int, total_rating: int, average_rating: ?float, positive_percentage: float|int, orders_count: int}
     */
    public function getCachedShopFigures(?Model $shop, Closure $ownerProductFigures, Closure $orderCount): array
    {
        if ($shop === null) {
            return self::EMPTY_SHOP_FIGURES;
        }

        $isInHouse = $shop->author_type === self::AUTHOR_TYPE_ADMIN;
        $params = ['module' => BusinessModule::RETAIL, 'shop_id' => (int) $shop->id];

        $productFigures = AppCache::rememberStale(
            group: [CacheGroup::SHOPS, CacheGroup::PRODUCTS],
            key: self::SHOP_PRODUCT_FIGURES_CACHE_KEY,
            params: $params,
            build: fn (): array => $this->shopProductFigures(ownerFigures: $ownerProductFigures($isInHouse ? null : (int) $shop->seller_id)),
        );

        return $productFigures + ['orders_count' => $this->getCachedOrderCount(shop: $shop, orderCount: $orderCount)];
    }

    public function getCachedOrderCount(Model $shop, Closure $orderCount): int
    {
        return AppCache::rememberStale(
            group: CacheGroup::SHOPS,
            key: self::SHOP_ORDER_COUNT_CACHE_KEY,
            params: $this->orderCountCacheParams(sellerIs: $shop->author_type, sellerId: (int) $shop->seller_id),
            build: fn (): int => $orderCount($this->shopOrderFilters(shop: $shop)),
        );
    }

    /** @return array<string, mixed> */
    public function getCachedShopPageFacets(Model $shop, bool $clearanceOnly, Closure $facets): array
    {
        return AppCache::rememberStale(
            group: self::SHOP_PAGE_FACET_CACHE_GROUPS,
            key: self::SHOP_PAGE_FACETS_CACHE_KEY,
            params: [
                'module' => BusinessModule::RETAIL,
                'shop_id' => (int) $shop->id,
                'clearance_only' => $clearanceOnly,
                'locale' => getDefaultLanguage(),
            ],
            build: fn (): array => $facets(),
        );
    }

    public function getCachedShopPageFacetPart(Model $shop, bool $clearanceOnly, string $part, Closure $build): mixed
    {
        return AppCache::rememberStale(
            group: self::SHOP_PAGE_FACET_CACHE_GROUPS,
            key: self::SHOP_PAGE_FACET_PART_CACHE_KEY,
            params: [
                'module' => BusinessModule::RETAIL,
                'shop_id' => (int) $shop->id,
                'clearance_only' => $clearanceOnly,
                'locale' => getDefaultLanguage(),
                'part' => $part,
            ],
            build: fn (): mixed => $build(),
        );
    }

    public function forgetCachedOrderCount(?string $sellerIs, ?int $sellerId): void
    {
        AppCache::forget(
            group: CacheGroup::SHOPS,
            key: self::SHOP_ORDER_COUNT_CACHE_KEY,
            params: $this->orderCountCacheParams(sellerIs: $sellerIs, sellerId: $sellerId),
        );
    }

    /** @return array{module: string, seller_is: string, seller_id: int} */
    private function orderCountCacheParams(?string $sellerIs, ?int $sellerId): array
    {
        $isInHouse = $sellerIs === self::AUTHOR_TYPE_ADMIN;

        return [
            'module' => BusinessModule::RETAIL,
            'seller_is' => $isInHouse ? self::AUTHOR_TYPE_ADMIN : self::AUTHOR_TYPE_SELLER,
            'seller_id' => $isInHouse ? 0 : (int) $sellerId,
        ];
    }

    /**
     * @return array{products_count: int, rating_count: int, total_rating: int, average_rating: ?float, positive_percentage: float|int}
     */
    private function shopProductFigures(array $ownerFigures): array
    {
        $ratingCount = (int) $ownerFigures['review_count'];
        $totalRating = (int) $ownerFigures['rating_sum'];

        return [
            'products_count' => (int) $ownerFigures['product_count'],
            'rating_count' => $ratingCount,
            'total_rating' => $totalRating,
            'average_rating' => $ratingCount === 0 ? null : $totalRating / $ratingCount,
            'positive_percentage' => $ratingCount === 0 ? 0 : ((int) $ownerFigures['positive_review_count'] * 100) / $ratingCount,
        ];
    }

    /** @return array<string, int|string> */
    private function shopOrderFilters(Model $shop): array
    {
        return $shop->author_type === self::AUTHOR_TYPE_ADMIN
            ? ['business_module' => BusinessModule::RETAIL, 'seller_is' => self::AUTHOR_TYPE_ADMIN]
            : ['business_module' => BusinessModule::RETAIL, 'seller_is' => self::AUTHOR_TYPE_SELLER, 'seller_id' => (int) $shop->seller_id];
    }

    protected function ownedOrderQuery(string $businessModule, bool $isInHouse = false): Builder
    {
        $relation = Relation::noConstraints(fn (): HasMany => $this->model->seller()->getRelated()->orders());
        $orders = $relation->getRelated()->newQuery()->businessModule($businessModule);

        return $isInHouse
            ? $orders->where('seller_is', self::AUTHOR_TYPE_ADMIN)
            : $orders->where('seller_is', self::AUTHOR_TYPE_SELLER)
                ->whereColumn($relation->getQualifiedForeignKeyName(), $this->model->qualifyColumn('seller_id'));
    }

    protected function productCountExpression(string $businessModule, bool $includeInHouse = false): string
    {
        return $this->ownerFigureExpression(
            businessModule: $businessModule,
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedProductQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'COUNT(*)',
            figure: self::OWNER_FIGURE_PRODUCT_COUNT,
            includeInHouse: $includeInHouse,
        );
    }

    protected function reviewCountExpression(string $businessModule, bool $includeInHouse = false): string
    {
        return $this->ownerFigureExpression(
            businessModule: $businessModule,
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedReviewQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'COUNT(*)',
            figure: self::OWNER_FIGURE_REVIEW_COUNT,
            includeInHouse: $includeInHouse,
        );
    }

    protected function ratingTotalExpression(string $businessModule, bool $includeInHouse = false): string
    {
        return 'COALESCE('.$this->ownerFigureExpression(
            businessModule: $businessModule,
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedReviewQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'SUM(reviews.rating)',
            figure: self::OWNER_FIGURE_RATING_SUM,
            includeInHouse: $includeInHouse,
        ).', 0)';
    }

    protected function positiveReviewCountExpression(string $businessModule, bool $includeInHouse = false): string
    {
        return $this->ownerFigureExpression(
            businessModule: $businessModule,
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedReviewQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'COUNT(CASE WHEN reviews.rating >= '.self::POSITIVE_RATING.' THEN 1 END)',
            figure: self::OWNER_FIGURE_POSITIVE_REVIEW_COUNT,
            includeInHouse: $includeInHouse,
        );
    }

    protected function averageRatingExpression(string $businessModule, bool $includeInHouse = false, ?int $precision = null): string
    {
        $average = 'COALESCE('.$this->ownerFigureExpression(
            businessModule: $businessModule,
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedReviewQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'AVG(CAST(reviews.rating AS DECIMAL(20, 10)))',
            figure: self::OWNER_FIGURE_AVERAGE_RATING,
            includeInHouse: $includeInHouse,
        ).', 0)';

        return $precision === null ? $average : "ROUND({$average}, {$precision})";
    }

    private function ownerFigureExpression(string $businessModule, Closure $ownedQuery, string $aggregate, string $figure, bool $includeInHouse): string
    {
        if (! $this->hasOwnerFigureSummary()) {
            return $this->ownerAggregateExpression(ownedQuery: $ownedQuery, aggregate: $aggregate, includeInHouse: $includeInHouse);
        }

        $vendorFigure = '('.$this->ownedFigureSummaryQuery(businessModule: $businessModule, isInHouse: false)
            ->select(new Expression(self::OWNER_FIGURE_AGGREGATES[$figure]))
            ->toBase()
            ->toRawSql().')';

        if (! $includeInHouse) {
            return $vendorFigure;
        }

        return $this->inHouseCaseExpression(inHouse: $this->getCachedInHouseFigures(businessModule: $businessModule)[$figure], vendor: $vendorFigure);
    }

    /** @return array<string, string> */
    private function getCachedInHouseFigures(string $businessModule): array
    {
        return AppCache::remember(
            group: self::OWNER_FIGURE_CACHE_GROUPS,
            key: self::IN_HOUSE_FIGURES_CACHE_KEY,
            params: ['module' => $businessModule],
            build: function () use ($businessModule): array {
                $query = $this->ownedFigureSummaryQuery(businessModule: $businessModule, isInHouse: true);

                foreach (self::OWNER_FIGURE_AGGREGATES as $figure => $aggregate) {
                    $query->selectRaw("{$aggregate} AS {$figure}");
                }

                $figures = (array) $query->toBase()->first();

                return array_map(
                    fn (string $figure): string => is_numeric($figures[$figure] ?? null) ? (string) $figures[$figure] : 'NULL',
                    array_combine(array_keys(self::OWNER_FIGURE_AGGREGATES), array_keys(self::OWNER_FIGURE_AGGREGATES)),
                );
            },
        );
    }

    private function ownedFigureSummaryQuery(string $businessModule, bool $isInHouse): Builder
    {
        $relation = Relation::noConstraints(fn (): HasMany => $isInHouse ? $this->model->inHouseProducts() : $this->model->products());
        $product = $relation->getRelated();

        return $product->newQueryWithoutScopes()
            ->from(ProductCategoryFacetCountService::TABLE, $product->getTable())
            ->mergeConstraintsFrom($relation->getQuery())
            ->where($product->qualifyColumn('category_column'), ProductCategoryFacetCountService::WHOLE_CATALOG_CATEGORY_COLUMN)
            ->when(
                $isInHouse,
                fn (Builder $inHouse) => $inHouse->where($relation->getQualifiedForeignKeyName(), self::AUTHOR_TYPE_ADMIN),
                fn (Builder $vendor) => $vendor->whereColumn($relation->getQualifiedForeignKeyName(), $relation->getQualifiedParentKeyName()),
            )
            ->active()
            ->businessModule($businessModule);
    }

    private function hasOwnerFigureSummary(): bool
    {
        return $this->hasOwnerFigureSummary ??= $this->model->getConnection()->table(ProductCategoryFacetCountService::TABLE)->exists();
    }

    protected function orderCountExpression(string $businessModule, bool $includeInHouse = false): string
    {
        return $this->ownerAggregateExpression(
            ownedQuery: fn (bool $isInHouse): Builder => $this->ownedOrderQuery(businessModule: $businessModule, isInHouse: $isInHouse),
            aggregate: 'COUNT(*)',
            includeInHouse: $includeInHouse,
        );
    }

    protected function vacationNowExpression(string $businessModule, bool $includeInHouse = false): string
    {
        $connection = $this->model->getConnection();
        $module = $connection->escape(json_encode($businessModule));
        $now = $connection->escape(now()->toDateTimeString());
        $untilChanged = $connection->escape(self::VACATION_UNTIL_CHANGED);
        $modules = $this->model->qualifyColumn('vacation_modules');
        $status = $this->model->qualifyColumn('vacation_status');
        $durationType = $this->model->qualifyColumn('vacation_duration_type');
        $startDate = $this->model->qualifyColumn('vacation_start_date');
        $endDate = $this->model->qualifyColumn('vacation_end_date');

        $vendorOnVacation = "(CASE
            WHEN JSON_TYPE({$modules}) = 'ARRAY' AND NOT JSON_CONTAINS({$modules}, {$module}) THEN 0
            WHEN COALESCE({$status}, 0) = 0 THEN 0
            WHEN COALESCE({$durationType}, {$untilChanged}) = {$untilChanged} THEN 1
            WHEN {$startDate} IS NOT NULL AND {$endDate} IS NOT NULL AND {$now} BETWEEN {$startDate} AND {$endDate} THEN 1
            ELSE 0 END)";

        if (! $includeInHouse) {
            return $vendorOnVacation;
        }

        $inHouseOnVacation = checkVendorAbility(type: self::ABILITY_TYPE_IN_HOUSE, status: 'vacation_status', businessModule: $businessModule) ? 1 : 0;

        return $this->inHouseCaseExpression(inHouse: (string) $inHouseOnVacation, vendor: $vendorOnVacation);
    }

    protected function temporaryCloseExpression(string $businessModule, bool $includeInHouse = false): string
    {
        $column = self::TEMPORARY_CLOSE_COLUMNS[$businessModule] ?? null;
        $vendorClosed = $column === null
            ? '0'
            : '(CASE WHEN COALESCE('.$this->model->qualifyColumn($column).', 0) = 0 THEN 0 ELSE 1 END)';

        if (! $includeInHouse) {
            return $vendorClosed;
        }

        $inHouseClosed = checkVendorAbility(type: self::ABILITY_TYPE_IN_HOUSE, status: 'temporary_close', businessModule: $businessModule) ? 1 : 0;

        return $this->inHouseCaseExpression(inHouse: (string) $inHouseClosed, vendor: $vendorClosed);
    }

    protected function applyPriorityRules(
        Builder $query,
        array $priority,
        string $businessModule,
        bool $includeInHouse = false,
        ?int $ratingPrecision = null,
    ): Builder {
        $minimumRating = $priority['minimum_rating_point'] ?? null;

        if (in_array($minimumRating, self::MINIMUM_RATING_POINTS, true)) {
            $query->whereRaw(
                $this->averageRatingExpression(businessModule: $businessModule, includeInHouse: $includeInHouse, precision: $ratingPrecision).' >= ?',
                [(float) $minimumRating],
            );
        }

        if (($priority['vacation_mode_sorting'] ?? null) === self::PRIORITY_HIDE) {
            $query->whereRaw($this->vacationNowExpression(businessModule: $businessModule, includeInHouse: $includeInHouse).' = 0');
        }

        if (($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_HIDE) {
            $query->whereRaw($this->priorityTemporaryCloseExpression(businessModule: $businessModule, includeInHouse: $includeInHouse).' = 0');
        }

        return $query;
    }

    protected function priorityTemporaryCloseExpression(string $businessModule, bool $includeInHouse): string
    {
        return $this->temporaryCloseExpression(businessModule: $businessModule, includeInHouse: $includeInHouse);
    }

    protected function applyPriorityOrder(
        Builder $query,
        array $priority,
        string $businessModule,
        bool $includeInHouse = false,
        ?int $ratingPrecision = null,
    ): Builder {
        if (($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_DESC) {
            $query->orderByRaw($this->temporaryCloseExpression(businessModule: $businessModule, includeInHouse: $includeInHouse));
        }

        if (($priority['vacation_mode_sorting'] ?? null) === self::PRIORITY_DESC) {
            $query->orderByRaw($this->vacationNowExpression(businessModule: $businessModule, includeInHouse: $includeInHouse));
        }

        $averageRating = $this->averageRatingExpression(businessModule: $businessModule, includeInHouse: $includeInHouse, precision: $ratingPrecision);
        $reviewCount = $this->reviewCountExpression(businessModule: $businessModule, includeInHouse: $includeInHouse);

        match ($priority['sort_by'] ?? null) {
            self::PRIORITY_SORT_ORDER, self::PRIORITY_SORT_MOST_ORDER => $query->orderByRaw(
                $this->orderCountExpression(businessModule: $businessModule, includeInHouse: $includeInHouse).' DESC',
            ),
            self::PRIORITY_SORT_REVIEWS_COUNT => $query->orderByRaw("{$reviewCount} DESC"),
            self::PRIORITY_SORT_RATING => $query->orderByRaw("{$averageRating} DESC"),
            self::PRIORITY_SORT_RATING_AND_REVIEW => $query->orderByRaw("{$averageRating} DESC")->orderByRaw("{$reviewCount} DESC"),
            self::PRIORITY_SORT_FIRST_CREATED => $query->orderBy($this->model->qualifyColumn('id')),
            self::PRIORITY_SORT_NAME_ASC => $query->orderBy($this->model->qualifyColumn('name')),
            self::PRIORITY_SORT_NAME_DESC => $query->orderByDesc($this->model->qualifyColumn('name')),
            default => $query,
        };

        return $query;
    }

    protected function ownerAggregateExpression(Closure $ownedQuery, string $aggregate, bool $includeInHouse): string
    {
        $vendorAggregate = '('.$ownedQuery(false)->select(new Expression($aggregate))->toBase()->toRawSql().')';

        if (! $includeInHouse) {
            return $vendorAggregate;
        }

        return $this->inHouseCaseExpression(
            inHouse: '('.$ownedQuery(true)->select(new Expression($aggregate))->toBase()->toRawSql().')',
            vendor: $vendorAggregate,
        );
    }

    protected function inHouseCaseExpression(string $inHouse, string $vendor): string
    {
        $authorType = $this->model->qualifyColumn('author_type');
        $admin = $this->model->getConnection()->escape(self::AUTHOR_TYPE_ADMIN);

        return "(CASE WHEN {$authorType} = {$admin} THEN {$inHouse} ELSE {$vendor} END)";
    }

    /** @return array<string, mixed> */
    public function getShopInfo(Model $shop, mixed $averageRating, int $totalReview, int $totalOrder): array
    {
        $isInHouse = $shop['author_type'] === self::AUTHOR_TYPE_ADMIN;
        $abilityType = $isInHouse ? self::ABILITY_TYPE_IN_HOUSE : self::ABILITY_TYPE_VENDOR;

        return [
            'id' => $shop['id'],
            'is_in_house' => $isInHouse,
            'name' => $shop['name'],
            'slug' => $shop['slug'],
            'author_type' => $shop['author_type'],
            'seller_id' => $isInHouse ? 0 : $shop['seller_id'],
            'average_rating' => $averageRating,
            'total_review' => $totalReview,
            'total_order' => $totalOrder,
            'current_date' => date('Y-m-d'),
            'vacation_start_date' => date('Y-m-d', strtotime($shop->vacation_start_date)),
            'vacation_end_date' => date('Y-m-d', strtotime($shop->vacation_end_date)),
            'temporary_close' => checkVendorAbility(type: $abilityType, status: 'temporary_close', vendor: $shop),
            'vacation_status' => checkVendorAbility(type: $abilityType, status: 'vacation_status', vendor: $shop),
            'banner_full_url' => $shop->banner_full_url,
            'bottom_banner' => $shop->bottom_banner,
            'bottom_banner_full_url' => $shop->bottom_banner_full_url,
            'image_full_url' => $shop->image_full_url,
            'is_verified' => $isInHouse ? isInHouseShopVerified() : (bool) $shop->seller?->hasVerifiedBadge(),
            'minimum_order_amount' => $isInHouse
                ? getWebConfig(name: self::MINIMUM_ORDER_AMOUNT_SETTING)
                : $shop->seller->minimum_order_amount,
        ];
    }

    /** @return array{temporary_close: mixed, vacation_status: mixed, vacation_start_date: ?string, vacation_end_date: ?string} */
    public function getVacationSnapshot(Model $shop): array
    {
        return [
            'temporary_close' => $shop->temporary_close,
            'vacation_status' => $shop->vacation_status,
            'vacation_start_date' => $shop->vacation_start_date ? date('Y-m-d', strtotime($shop->vacation_start_date)) : null,
            'vacation_end_date' => $shop->vacation_end_date ? date('Y-m-d', strtotime($shop->vacation_end_date)) : null,
        ];
    }

    /** @return array{temporary_close: mixed, vacation_status: mixed, vacation_start_date: mixed, vacation_end_date: mixed} */
    public function getInHouseVacationSnapshot(): array
    {
        $vacation = getWebConfig(name: self::IN_HOUSE_VACATION_SETTING);

        return [
            'temporary_close' => getWebConfig(name: self::TEMPORARY_CLOSE_SETTING)['status'],
            'vacation_status' => $vacation['status'],
            'vacation_start_date' => $vacation['vacation_start_date'],
            'vacation_end_date' => $vacation['vacation_end_date'],
        ];
    }

    public function isClosedOn(array $snapshot, string $date): bool
    {
        return (bool) $snapshot['temporary_close'] || (
            $snapshot['vacation_status']
            && $date >= $snapshot['vacation_start_date']
            && $date <= $snapshot['vacation_end_date']
        );
    }

    public function attachRatings(Collection $shops): void
    {
        $shops->each(function (Model $shop): void {
            $shopReviews = $shop->products->flatMap->reviews;
            $reviewCount = $shopReviews->count();

            $shop->review_count = $reviewCount;
            $shop->total_rating = $shopReviews->sum('rating');
            $shop->average_rating = $shopReviews->avg('rating');
            $shop->positive_review = $reviewCount === 0
                ? 0
                : ($shopReviews->where('rating', '>=', self::POSITIVE_RATING)->count() * 100) / $reviewCount;
        });
    }

    /** @param  array<int, array{rating_count: int, total_rating: int, average_rating: ?float, positive_percentage: float|int}>  $ratingsBySeller */
    public function attachSellerRatings(Collection $shops, array $ratingsBySeller): void
    {
        $shops->each(function (Model $shop) use ($ratingsBySeller): void {
            $rating = $ratingsBySeller[(int) $shop->seller_id] ?? null;

            $shop->review_count = $rating['rating_count'] ?? 0;
            $shop->total_rating = $rating['total_rating'] ?? 0;
            $shop->average_rating = $rating['average_rating'] ?? null;
            $shop->positive_review = $rating['positive_percentage'] ?? 0;
        });
    }

    public function applyTopVendorPriority(Collection $shops, string $businessModule = BusinessModule::RETAIL): Collection
    {
        $sellers = Collection::make($shops->pluck('seller')->filter()->all());

        if ($sellers->isNotEmpty()) {
            $sellers->loadCount(['orders' => fn (Builder $builder) => $builder->businessModule($businessModule)]);
        }

        $shops->each(function (Model $shop) use ($businessModule): void {
            $shop->orders_count = $shop->seller?->orders_count ?? 0;
            $shop->coupon_list = $shop->seller?->coupon;
            $shop->is_vacation_mode_now = $this->isOnVacationNow(shop: $shop, businessModule: $businessModule);
        });

        $priority = getWebConfig(name: self::TOP_VENDOR_PRIORITY_SETTING);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            return $shops;
        }

        $sorted = $shops
            ->when(
                in_array($priority['minimum_rating_point'] ?? null, self::MINIMUM_RATING_POINTS, true),
                fn (Collection $list) => $list->filter(
                    fn (Model $shop) => (float) $shop->average_rating >= (float) $priority['minimum_rating_point'],
                ),
            )
            ->when(
                ($priority['vacation_mode_sorting'] ?? null) === self::PRIORITY_HIDE,
                fn (Collection $list) => $list->filter(fn (Model $shop) => $shop->is_vacation_mode_now != 1),
            )
            ->when(
                ($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_HIDE,
                fn (Collection $list) => $list->filter(fn (Model $shop) => $shop->temporary_close != 1),
            );

        $sorted = match ($priority['sort_by'] ?? null) {
            'order' => $sorted->sortByDesc('orders_count'),
            'reviews_count' => $sorted->sortByDesc('review_count'),
            'rating' => $sorted->sortByDesc('average_rating'),
            'rating_and_review' => $sorted->sortByDesc('review_count')->sortByDesc('average_rating'),
            default => $sorted,
        };

        if (($priority['vacation_mode_sorting'] ?? null) === self::PRIORITY_DESC) {
            $sorted = $sorted->sortBy('is_vacation_mode_now');
        }

        if (($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_DESC) {
            $sorted = $sorted->sortBy('temporary_close');
        }

        return $sorted;
    }

    public function getIndexableSlugs(): LazyCollection
    {
        return $this->query()
            ->select(['id', 'slug', 'updated_at'])
            ->whereHas('seller', fn (Builder $seller) => $seller->where('status', self::SELLER_STATUS_APPROVED))
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->lazyById(self::INDEXABLE_CHUNK_SIZE);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function findForOrderSeller(string $sellerIs, int|string|null $sellerId): ?Model
    {
        return $this->findBy(params: match ($sellerIs) {
            self::ORDER_SELLER_IS_ADMIN => ['author_type' => self::AUTHOR_TYPE_ADMIN],
            self::ORDER_SELLER_IS_SELLER => ['author_type' => self::AUTHOR_TYPE_VENDOR, 'seller_id' => $sellerId],
            default => [],
        });
    }

    public function getSellerIdByShopName(string $name): ?int
    {
        $sellerId = $this->query()->where('name', 'like', "%{$name}%")->value('seller_id');

        return $sellerId ? (int) $sellerId : null;
    }

    public function getApprovedVendorsWithProductCounts(int $limit, ?string $nameLike, string $businessModule): Collection
    {
        return $this->query()
            ->whereHas('seller', fn (Builder $q) => $q->where('status', self::SELLER_STATUS_APPROVED))
            ->when($nameLike, fn (Builder $q) => $q->where('name', 'like', "%{$nameLike}%"))
            ->withCount(['products' => fn (Builder $q) => $q->businessModule($businessModule)])
            ->orderByDesc('products_count')
            ->limit($limit)
            ->get();
    }

    /** @return array<string, int> */
    public function getSetupGuideAppSteps(Model $shop): array
    {
        $storedSteps = is_array($shop->setup_guide_app) ? $shop->setup_guide_app : [];

        return array_map(
            static fn (string $step): int => (int) ($storedSteps[$step] ?? 0),
            array_combine(self::SETUP_GUIDE_APP_STEPS, self::SETUP_GUIDE_APP_STEPS),
        );
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $shop = $this->findBy(params: $params, relations: []);

        if ($shop === null) {
            return null;
        }

        $shop->update($data);

        return $shop->refresh();
    }

    public function isOnVacationNow(Model $shop, string $businessModule = BusinessModule::RETAIL): bool
    {
        return (bool) checkVendorAbility(
            type: $shop->author_type === self::AUTHOR_TYPE_ADMIN ? self::ABILITY_TYPE_IN_HOUSE : self::ABILITY_TYPE_VENDOR,
            status: 'vacation_status',
            vendor: $shop,
            businessModule: $businessModule,
        );
    }

    public function getCachedTemporaryClose(int $sellerId): bool
    {
        return AppCache::remember(
            group: CacheGroup::SHOPS,
            key: self::TEMPORARY_CLOSE_CACHE_KEY,
            params: ['seller_id' => $sellerId],
            build: fn (): bool => (bool) $this->query()->where('seller_id', $sellerId)->value('temporary_close'),
        );
    }

    public function isTemporarilyClosed(Model $shop, string $businessModule = BusinessModule::RETAIL): bool
    {
        return (bool) checkVendorAbility(
            type: $shop->author_type === self::AUTHOR_TYPE_ADMIN ? self::ABILITY_TYPE_IN_HOUSE : self::ABILITY_TYPE_VENDOR,
            status: 'temporary_close',
            vendor: $shop,
            businessModule: $businessModule,
        );
    }

    /** @return array{temporary_close: bool, vacation_status: bool, is_vacation_mode_now: bool, vacation_duration_type: ?string, vacation_start_date: mixed, vacation_end_date: mixed} */
    public function getAvailability(Model $shop, string $businessModule = BusinessModule::RETAIL): array
    {
        return [
            'temporary_close' => $this->isTemporarilyClosed(shop: $shop, businessModule: $businessModule),
            'vacation_status' => (bool) $shop->vacation_status,
            'is_vacation_mode_now' => $this->isOnVacationNow(shop: $shop, businessModule: $businessModule),
            'vacation_duration_type' => $shop->vacation_duration_type,
            'vacation_start_date' => $shop->vacation_start_date,
            'vacation_end_date' => $shop->vacation_end_date,
        ];
    }

    public function isClosedForAuthor(?string $authorType, ?Model $shop, string $businessModule = BusinessModule::RETAIL): bool
    {
        $abilityType = $authorType === self::AUTHOR_TYPE_SELLER ? self::ABILITY_TYPE_VENDOR : self::ABILITY_TYPE_IN_HOUSE;
        $vendor = $abilityType === self::ABILITY_TYPE_VENDOR ? $shop : null;

        return (bool) checkVendorAbility(type: $abilityType, status: 'temporary_close', vendor: $vendor, businessModule: $businessModule)
            || (bool) checkVendorAbility(type: $abilityType, status: 'vacation_status', vendor: $vendor, businessModule: $businessModule);
    }

    public function create(array $data, array $images = [], ?UploadedFile $tinCertificate = null): ?Model
    {
        $storage = $this->storageDisk();
        $certificate = $images['tin_certificate'] ?? null;

        return $this->query()->create([
            'seller_id' => $data['seller_id'],
            'name' => $data['name'],
            'slug' => $this->uniqueRandomSuffixSlug(text: $data['name'], fallback: 'shop', query: $this->model->newQuery()),
            'address' => $data['address'] ?? '',
            'contact' => $data['contact'] ?? null,
            'image' => $data['image'] ?? self::DEFAULT_IMAGE,
            'tax_identification_number' => $data['tax_identification_number'] ?? null,
            'tin_expire_date' => empty($data['tin_expire_date']) ? null : Carbon::parse($data['tin_expire_date']),
            'tin_certificate' => $certificate instanceof UploadedFile
                ? $this->fileUpload(dir: self::DOCUMENT_DIRECTORY, format: $certificate->getClientOriginalExtension(), file: $certificate)
                : null,
            'tin_certificate_storage_type' => $certificate instanceof UploadedFile ? $storage : null,
            ...$this->uploadedImageData(shop: null, images: $images),
            ...$this->uploadedDocumentData(tinCertificate: $tinCertificate),
        ]);
    }

    /** @param  array<string, UploadedFile|null>  $images */
    public function update(mixed $id, array $data, array $images = [], ?UploadedFile $tinCertificate = null): ?Model
    {
        $shop = $this->query()->find($id);

        if ($shop === null) {
            return null;
        }

        $columns = array_filter([
            'name' => $data['name'] ?? null,
            'address' => $data['address'] ?? null,
            'contact' => $data['company_phone'] ?? null,
        ], static fn ($value) => $value !== null);

        if (array_key_exists('tax_identification_number', $data)) {
            $columns['tax_identification_number'] = $data['tax_identification_number'];
        }

        if (array_key_exists('tin_expire_date', $data)) {
            $columns['tin_expire_date'] = empty($data['tin_expire_date']) ? null : Carbon::parse($data['tin_expire_date']);
        }

        if ($tinCertificate === null && ! empty($data['remove_certificate']) && ! empty($shop->tin_certificate)) {
            $this->deleteFile(filePath: self::DOCUMENT_DIRECTORY.$shop->tin_certificate);
            $columns['tin_certificate'] = null;
            $columns['tin_certificate_storage_type'] = null;
        }

        $shop->update([
            ...$columns,
            ...$this->uploadedImageData(shop: $shop, images: $images),
            ...$this->uploadedDocumentData(tinCertificate: $tinCertificate),
        ]);

        return $shop->refresh();
    }

    public function delete(mixed $id): bool
    {
        $shop = $this->query()->find($id);

        if ($shop === null) {
            return false;
        }

        return (bool) $shop->delete();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $isVisible = ! empty($filters[self::FILTER_VISIBLE]);
        unset($filters[self::FILTER_VISIBLE]);

        $query = $this->query();

        if ($isVisible) {
            $query->where(fn (Builder $outer) => $outer
                ->where('author_type', self::AUTHOR_TYPE_ADMIN)
                ->orWhereHas('seller', fn (Builder $seller) => $seller->where('status', self::SELLER_STATUS_APPROVED)));
        }

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function getProductShopId(int $shopId): int
    {
        return $this->exists(params: ['id' => $shopId, 'author_type' => self::AUTHOR_TYPE_ADMIN])
            ? self::IN_HOUSE_ID
            : $shopId;
    }

    public function getVendorOptions(): Collection
    {
        $shops = $this->query()
            ->active()
            ->where('author_type', self::AUTHOR_TYPE_VENDOR)
            ->get(['id', 'name', 'slug']);

        return $shops->prepend(getInHouseShopConfig());
    }

    /**
     * @param  array<string, string>  $moduleLabels
     * @param  array<string, bool>  $availability
     * @return array<int, array{key: string, label: string, description_on: string, description_off: string, is_open: bool}>
     */
    public function getAvailabilityModules(array $moduleLabels, array $availability): array
    {
        $rows = [];
        foreach ($moduleLabels as $moduleKey => $label) {
            if (! array_key_exists($moduleKey, $availability)) {
                continue;
            }

            $label = translate($label);
            $rows[] = [
                'key' => $moduleKey,
                'label' => $label,
                'description_on' => $this->getAvailabilityDescription(moduleKey: $moduleKey, label: $label, isOpen: true),
                'description_off' => $this->getAvailabilityDescription(moduleKey: $moduleKey, label: $label, isOpen: false),
                'is_open' => $availability[$moduleKey],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $moduleLabels
     * @param  string[]|null  $selectedModuleKeys
     * @return array<int, array{key: string, label: string, is_selected: bool}>
     */
    public function getVacationModules(array $moduleLabels, ?array $selectedModuleKeys): array
    {
        $rows = [];
        foreach ($moduleLabels as $moduleKey => $label) {
            $rows[] = [
                'key' => $moduleKey,
                'label' => translate($label),
                'is_selected' => $selectedModuleKeys === null || in_array($moduleKey, $selectedModuleKeys, true),
            ];
        }

        return $rows;
    }

    /** @return array{vacation_start_date: ?string, vacation_end_date: ?string} */
    public function getVacationPeriod(?string $durationType, bool $isTurningOn, ?string $startDate, ?string $endDate): array
    {
        if ($durationType === self::VACATION_UNTIL_CHANGED) {
            return ['vacation_start_date' => null, 'vacation_end_date' => null];
        }

        if ($durationType === self::VACATION_ONE_DAY && $isTurningOn) {
            $startsAt = now();

            return [
                'vacation_start_date' => $startsAt->toDateTimeString(),
                'vacation_end_date' => $startsAt->copy()->addDay()->toDateTimeString(),
            ];
        }

        return ['vacation_start_date' => $startDate, 'vacation_end_date' => $endDate];
    }

    /**
     * @param  array<int, array{key: string, label: string, is_selected: bool}>  $vacationModules
     * @return array{businesses: string, covers_all_businesses: bool, start_date: ?string, end_date: ?string, is_open_ended: bool, is_upcoming: bool}|null
     */
    public function getVacationSchedule(
        bool $isOnVacation,
        ?string $durationType,
        ?string $startDate,
        ?string $endDate,
        array $vacationModules,
    ): ?array {
        $selectedModules = array_filter($vacationModules, fn (array $module) => $module['is_selected']);
        $businesses = $this->joinBusinessLabels(array_column($selectedModules, 'label'));

        if (! $isOnVacation || $businesses === null) {
            return null;
        }

        $coversAllBusinesses = count($selectedModules) === count($vacationModules);

        if ($durationType === self::VACATION_UNTIL_CHANGED) {
            return [
                'businesses' => $businesses,
                'covers_all_businesses' => $coversAllBusinesses,
                'start_date' => null,
                'end_date' => null,
                'is_open_ended' => true,
                'is_upcoming' => false,
            ];
        }

        if (empty($startDate) || empty($endDate) || now()->greaterThan(Carbon::parse($endDate))) {
            return null;
        }

        return [
            'businesses' => $businesses,
            'covers_all_businesses' => $coversAllBusinesses,
            'start_date' => Carbon::parse($startDate)->format(self::VACATION_DISPLAY_FORMAT),
            'end_date' => Carbon::parse($endDate)->format(self::VACATION_DISPLAY_FORMAT),
            'is_open_ended' => false,
            'is_upcoming' => now()->lessThan(Carbon::parse($startDate)),
        ];
    }

    /** @return array<int, array{label: string, url: string}> */
    public function getStorefrontLinks(?string $slug): array
    {
        if ($slug === null || $slug === '') {
            return [];
        }

        $links = [];

        foreach (self::STOREFRONT_SHOP_ROUTES as $moduleKey => $routeName) {
            if (! businessModuleManager()->isAvailable($moduleKey) || ! Route::has($routeName)) {
                continue;
            }

            $links[] = [
                'label' => translate(businessModuleManager()->get($moduleKey)?->label ?? ucfirst($moduleKey)),
                'url' => route($routeName, ['slug' => $slug]),
            ];
        }

        return $links;
    }

    /** @param  array<int, array{key: string, label: string, is_open: bool}>  $availabilityModules */
    public function getClosedBusinessesLabel(array $availabilityModules): ?string
    {
        return $this->joinBusinessLabels(array_column(
            array_filter($availabilityModules, fn (array $module) => ! $module['is_open']),
            'label',
        ));
    }

    /** @param  string[]  $labels */
    private function joinBusinessLabels(array $labels): ?string
    {
        if ($labels === []) {
            return null;
        }

        $lastLabel = array_pop($labels);

        return $labels ? implode(', ', $labels).' & '.$lastLabel : $lastLabel;
    }

    private function getAvailabilityDescription(string $moduleKey, string $label, bool $isOpen): string
    {
        return match ([$moduleKey, $isOpen]) {
            [BusinessModule::RETAIL, true] => translate('Disable your retail store to temporarily stop new retail orders.').' '.translate('Existing orders will remain unaffected.'),
            [BusinessModule::RETAIL, false] => translate('Enable your retail store to let customers browse products and place individual orders through the app and website.'),
            [BusinessModule::WHOLESALE, true] => translate('Disable wholesale to temporarily stop new bulk orders.').' '.translate('Existing wholesale orders will remain unaffected.'),
            [BusinessModule::WHOLESALE, false] => translate('Enable wholesale to accept bulk purchase orders and make your wholesale products visible to business buyers.'),
            [BusinessModule::AUCTION, true] => translate('Disable auctions to temporarily stop new bids and participation.').' '.translate('Your auction listings stay visible and existing bids remain unaffected.'),
            [BusinessModule::AUCTION, false] => translate('Enable auctions to let customers discover, bid on, and participate in your live auction listings.'),
            default => $isOpen
                ? translate('Disable :business to temporarily stop new orders.', ['business' => $label])
                : translate('Enable :business to start accepting new orders.', ['business' => $label]),
        };
    }

    /**
     * @param  array<string, UploadedFile|null>  $images
     * @return array<string, string>
     */
    private function uploadedImageData(?Model $shop, array $images): array
    {
        $storage = $this->storageDisk();

        $data = [];
        foreach (self::IMAGE_DIRECTORIES as $column => $directory) {
            if (! ($images[$column] ?? null) instanceof UploadedFile) {
                continue;
            }

            $data[$column] = $shop === null
                ? $this->upload(dir: $directory, format: 'webp', image: $images[$column])
                : $this->updateFile(dir: $directory, oldImage: $shop[$column], format: 'webp', image: $images[$column]);
            $data[$column.'_storage_type'] = $storage;
        }

        return $data;
    }

    /** @return array<string, string> */
    private function uploadedDocumentData(?UploadedFile $tinCertificate): array
    {
        if ($tinCertificate === null) {
            return [];
        }

        return [
            'tin_certificate' => $this->fileUpload(
                dir: self::DOCUMENT_DIRECTORY,
                format: $tinCertificate->getClientOriginalExtension(),
                file: $tinCertificate,
            ),
            'tin_certificate_storage_type' => $this->storageDisk(),
        ];
    }

    private function applyVendorFilters(Builder $query, array $filters): void
    {
        if (! empty($filters[self::FILTER_SELLER_APPROVED])) {
            $query->whereHas('seller', fn (Builder $seller) => $seller->where('status', self::SELLER_STATUS_APPROVED));
        }

        if (! empty($filters[self::FILTER_SELLER_VERIFIED])) {
            $query->whereHas('seller', fn (Builder $seller) => $seller->verified());
        }

        $this->applyProductFilters($query, $filters, relation: 'products');
    }

    private function applyProductFilters(Builder $query, array $filters, string $relation): void
    {
        if (empty($filters[self::FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE]) && empty($filters[self::FILTER_PRODUCT_CATEGORY_TREE])) {
            return;
        }

        $businessModule = $filters[self::FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE] ?? null;
        $categoryTree = $filters[self::FILTER_PRODUCT_CATEGORY_TREE] ?? [];

        $query->whereHas($relation, function (Builder $product) use ($businessModule, $categoryTree): void {
            $product->active();

            if ($businessModule !== null) {
                $product->businessModule($businessModule);
            }

            $product->where(fn (Builder $inner) => $inner
                ->when($categoryTree['category_ids'] ?? [], fn (Builder $builder, array $ids) => $builder->orWhereIn('category_id', $ids))
                ->when($categoryTree['sub_category_ids'] ?? [], fn (Builder $builder, array $ids) => $builder->orWhereIn('sub_category_id', $ids))
                ->when($categoryTree['sub_sub_category_ids'] ?? [], fn (Builder $builder, array $ids) => $builder->orWhereIn('sub_sub_category_id', $ids)));
        });
    }

    public function getShopIdsByOwner(): array
    {
        return $this->query()
            ->get(['id', 'seller_id', 'author_type'])
            ->mapWithKeys(fn (Model $shop): array => [$shop->author_type === self::AUTHOR_TYPE_ADMIN ? self::AUTHOR_TYPE_ADMIN : (string) $shop->seller_id => $shop->id])
            ->all();
    }

    public function getShopNamesBySellerIds(array $sellerIds): array
    {
        if ($sellerIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->where('author_type', self::AUTHOR_TYPE_VENDOR)
            ->whereIn('seller_id', $sellerIds)
            ->toBase()
            ->pluck('name', 'seller_id')
            ->mapWithKeys(fn (mixed $name, mixed $sellerId): array => [(string) $sellerId => (string) $name])
            ->all();
    }
}
