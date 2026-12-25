<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Enums\ClearanceDiscountType;
use App\Events\ProductFacetsChangedEvent;
use App\Events\ProductPortfolioChangedEvent;
use App\Events\RestockProductNotificationEvent;
use App\Exceptions\InsufficientStockException;
use App\Library\CappedTotalPaginator;
use App\Models\Product;
use App\Models\RestockProduct;
use App\Models\RestockProductCustomer;
use App\Models\Translation;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\BusinessModuleScopeTrait;
use App\Traits\FileManagerTrait;
use App\Traits\GeneratesUniqueSlug;
use App\Utils\Helpers;
use App\Utils\RichText;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

abstract class ProductService extends BaseService
{
    use BusinessModuleScopeTrait;
    use FileManagerTrait {
        update as updateFile;
        delete as deleteFile;
    }
    use GeneratesUniqueSlug;

    public const SHIFT_BRAND = 'brand';

    public const SHIFT_CATEGORY = 'category';

    public const SHIFT_SUB_CATEGORY = 'sub_category';

    public const SHIFT_SUB_SUB_CATEGORY = 'sub_sub_category';

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public const SORT_BEST_SELLING = 'best-selling';

    public const SORT_MOST_FAVORITE = 'most-favorite';

    public const SORT_MOST_REVIEWED = 'most-reviewed';

    public const SORT_STOCK_ASC = 'quantity_asc';

    public const SORT_STOCK_DESC = 'quantity_desc';

    public const SORT_ORDERS_ASC = 'order_asc';

    public const SORT_ORDERS_DESC = 'order_desc';

    public const SORT_ID_ASC = 'default';

    public const STOCK_SORTS = [
        self::SORT_STOCK_ASC,
        self::SORT_STOCK_DESC,
        self::SORT_ORDERS_ASC,
        self::SORT_ORDERS_DESC,
        self::SORT_ID_ASC,
    ];

    public const SORT_RANDOM = 'random';

    public const SORT_PRICE_ASC = 'price_asc';

    public const SORT_NAME_ASC = 'a-z';

    protected const CUSTOMER_REVIEW_COUNT_ALIAS = 'customer_reviews_count';

    protected const REVIEW_STATUS_ACTIVE = 1;

    protected const STOREFRONT_REVIEW_CONDITION = 'reviews.delivery_man_id is null and reviews.status = '.self::REVIEW_STATUS_ACTIVE;

    private const FULLTEXT_WORD_PATTERN = '/^[\p{L}\p{N}\p{M}]+$/u';

    public const TAX_TYPE_PERCENT = 'percent';

    public const TAX_TYPE_FLAT = 'flat';

    public const TAX_MODEL_EXCLUDE = 'exclude';

    public const BASE_LANGUAGE = 'en';

    public const ADDED_BY_ADMIN = 'admin';

    public const ADDED_BY_SELLER = 'seller';

    public const ADDED_BY_IN_HOUSE = 'in_house';

    public const VENDOR_STOCK_LIMIT_COLUMN = 'stock_limit';

    private const STOCK_LEVEL_CHUNK_SIZE = 1000;

    public const DELIVERY_STATUS_DELIVERED = 'delivered';

    protected const SOLD_QUANTITY_COLUMN = 'sold_qty';

    private const MATERIALIZED_SUBQUERY_HINT = '/*+ SUBQUERY(MATERIALIZATION) */';

    private const PORTFOLIO_SHIPPING_INDEX = 'idx_products_portfolio_shipping';

    private const BEST_SELLING_TABLE_ALIAS = 'best_selling_sales';

    private const BEST_SELLING_QTY_ALIAS = 'total_qty_sold';

    private const BEST_SELLING_AMOUNT_ALIAS = 'totalSoldAmount';

    /** @var array<int, string> */
    public const STOCK_RESTORING_ORDER_STATUSES = ['returned', 'failed', 'canceled'];

    public const PRODUCT_TYPE_PHYSICAL = 'physical';

    public const PRODUCT_TYPE_DIGITAL = 'digital';

    public const DISCOUNT_TYPE_FLAT = 'flat';

    public const DISCOUNT_TYPE_PERCENT = 'percent';

    public const REQUEST_STATUS_PENDING = 0;

    public const REQUEST_STATUS_APPROVED = 1;

    public const REQUEST_STATUS_DENIED = 2;

    public const REQUEST_STATE_ALL = 'all';

    public const REQUEST_STATE_NEW = 'new';

    public const REQUEST_STATE_SHIPPING_UPDATE = 'update';

    public const REQUEST_STATE_APPROVED = 'approved';

    public const REQUEST_STATE_DENIED = 'denied';

    public const SEARCH_RESULT_LIMIT = 20;

    public const IMAGE_DIRECTORY = 'product/';

    public const THUMBNAIL_DIRECTORY = 'product/thumbnail/';

    public const META_DIRECTORY = 'product/meta/';

    public const REASON_INVALID_FILE = 'invalid-file';

    public const REASON_EMPTY_FILE = 'empty-file';

    public const REASON_UNKNOWN_COLUMN = 'unknown-column';

    public const REASON_MISSING_VALUE = 'missing-value';

    private const DIGITAL_PRODUCT_STOCK = 999999999;

    private const RANDOM_CANDIDATE_MULTIPLIER = 10;

    public const DISCOUNTED_UNIT_PRICE_COLUMN = 'discounted_unit_price';

    private const CLEARANCE_DISCOUNT_ALIAS = 'running_clearance';

    private const LIST_TOTAL_CACHE_KEY = 'products.list-total';

    private const LIST_TOTAL_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::PROMOTIONS, CacheGroup::SETTINGS];

    private const ACTIVE_FACET_COUNTS_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::SETTINGS];

    private const ACTIVE_CATEGORY_COUNTS_CACHE_KEY = 'products.active-category-counts';

    private const ACTIVE_BRAND_COUNTS_CACHE_KEY = 'products.active-brand-counts';

    private const FACET_SUMMARY_CATEGORY_COLUMN = 'category_id';

    private const FACET_FIGURE_SUMS = 'SUM(product_count) AS product_count, SUM(discounted_count) AS discounted_count, SUM(non_zero_discount_count) AS non_zero_discount_count';

    private const CATEGORY_INDEX_VISIBILITY_COLUMNS = ['status', 'business_module', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type'];

    private const BRAND_COUNT_INDEX = 'idx_products_module_listing_visibility';

    private const BRAND_INDEX_VISIBILITY_COLUMNS = ['business_module', 'status', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type'];

    private const FACET_PRODUCT_COUNT = 0;

    private const FACET_DISCOUNTED_COUNT = 1;

    private const FACET_NON_ZERO_DISCOUNT_COUNT = 2;

    private const FACET_NO_BRAND = 0;

    private const LIST_TOTAL_WINDOW_COLUMN = 'list_total_rows';

    private const KEYWORD_RANKING_CACHE_KEY = 'products.keyword-ranking';

    private const PACKED_ID_BYTES = 8;

    private const BOUNDED_TRANSLATED_MATCH_CACHE_KEY = 'products.bounded-translated-name-ids';

    private const SORT_WINDOW_COLUMNS = ['id', 'name', 'created_at', 'unit_price', 'discounted_unit_price', 'rating_avg', 'rating_count', 'order_count', 'sold_qty', 'wishlist_count'];

    private const MATCHED_ROW_SORT_COLUMNS = [
        ...self::SORT_WINDOW_COLUMNS,
        'added_by',
        'user_id',
        'product_type',
        'current_stock',
        'discount',
    ];

    private const MATERIALIZED_ROWS_HINT = '/*+ NO_MERGE(%s) */';

    private const NAME_ORDERED_MATCH_CAP_MACRO = 'capsMatchesInNameOrder';

    private const NAME_INDEX_ORDER_COLUMNS = ['name', 'brand_id', 'added_by', 'user_id', 'product_type', 'discounted_unit_price', 'id'];

    private const CAPPED_MATCHES_ALIAS = 'capped_matches';

    private const MYSQL_WINDOW_FUNCTION_VERSION = '8.0.0';

    private const MARIADB_WINDOW_FUNCTION_VERSION = '10.2.0';

    private const TIME_OF_DAY_LITERAL_PATTERN = "/'(\\d{4}-\\d{2}-\\d{2})?\\s?\\d{2}:\\d{2}:\\d{2}'/";

    protected const SEARCH_NOISE_CHARACTERS = ['\'', '"', ',', ';', '<', '>', '?', '\\'];

    public const FILTER_ACTIVE = 'active';

    public const FILTER_CREATED_BETWEEN = 'created_between';

    public const FILTER_EXCLUDE_IDS = 'exclude_ids';

    public const FILTER_EXCLUDE_OWNER = 'exclude_owner';

    public const FILTER_FLASH_DEAL = 'flash_deal_id';

    public const FILTER_FEATURED_DEAL = 'featured_deal_id';

    public const FILTER_DISCOUNTED_OR_IDS = 'discounted_or_ids';

    public const FILTER_ATTRIBUTE_ID = 'attribute_id';

    public const SORT_NEWEST_ID = 'newest-id';

    public const SORT_OLDEST_ID = 'oldest-id';

    public const OWNER_IN_HOUSE = 'in-house';

    public const OWNER_QUERY_PRODUCT_COLUMN = 'product_id';

    public const OWNER_QUERY_OWNER_COLUMN = 'owner_key';

    public const BARCODE_LAYOUT_DEFAULT = 'default';

    public const BARCODE_LAYOUT_COMPACT = 'compact';

    public const BARCODE_LAYOUTS = [self::BARCODE_LAYOUT_DEFAULT, self::BARCODE_LAYOUT_COMPACT];

    public const BARCODE_MAX_QUANTITY = 270;

    public const BARCODE_DEFAULT_QUANTITY = 4;

    public const REFUND_STATUS_APPROVED = 'approved';

    public const IMAGE_TYPE_PRODUCT = 'product';

    private const BARCODE_LABELS_PER_PAGE = [
        self::BARCODE_LAYOUT_DEFAULT => 21,
        self::BARCODE_LAYOUT_COMPACT => 1,
    ];

    /** @var array<string, string> */
    private const PRIORITY_FALLBACK_SORTS = [
        'top_rated_product_list_priority' => 'reviews_avg_rating',
        'best_selling_product_list_priority' => 'order_details_count',
        'new_arrival_product_list_priority' => 'order_details_count',
    ];

    /** @var array<int, string> */
    public const PRIORITY_SORTS = [
        'flash_deal_priority',
        'feature_deal_priority',
        'stock_clearance_product_list_priority',
        'featured_product_priority',
        'top_rated_product_list_priority',
        'best_selling_product_list_priority',
        'new_arrival_product_list_priority',
    ];

    private const INDEXABLE_CHUNK_SIZE = 1000;

    private const PANEL_BADGE_COUNTS_CACHE_KEY = 'products.panel-badge-counts';

    public const CLEARANCE_SALE_RELATION = 'clearanceSale';

    public const RETAIL_DETAIL_RELATION = 'retailDetail';

    private const CLEARANCE_SALE_SETUP_RELATION = 'setup';

    public const SELLER_DASHBOARD_TOP_PRODUCTS_CACHE_KEY = 'vendor-dashboard.ranked-top-products';

    private const RANK_PRODUCT_ID = 'product_id';

    private const SELLER_TOP_SELLING_RANKING_CACHE_KEY = 'vendor-api.top-selling-ranking';

    private const ACTIVE_COUNTS_BY_OWNER_CACHE_KEY = 'products.active-counts-by-owner';

    private const ACTIVE_OWNER_FIGURES_CACHE_KEY = 'products.active-owner-figures';

    private const ID_BOUNDS_CACHE_KEY = 'products.id-bounds';

    public const OWNER_FIGURE_COLUMNS = ['product_count', 'review_count', 'rating_sum', 'positive_review_count'];

    private const FACET_OWNER_FIGURES_INDEX = 'product_category_facet_counts_owner_figures_index';

    private const OWNER_FIGURE_SUMS = 'SUM(product_count) AS product_count, SUM(review_count) AS review_count, SUM(rating_sum) AS rating_sum, SUM(positive_review_count) AS positive_review_count';

    private const OWNER_SOURCE_FIGURES = 'COUNT(*) AS product_count, COALESCE(SUM(product_reviews.review_count), 0) AS review_count, COALESCE(SUM(product_reviews.rating_sum), 0) AS rating_sum, COALESCE(SUM(product_reviews.positive_review_count), 0) AS positive_review_count';

    /** @var array<int, string> */
    private const ASSISTANT_GENERIC_QUERY_TERMS = [
        'product', 'products', 'item', 'items', 'thing', 'things', 'stuff',
        'good', 'goods', 'merchandise', 'catalog', 'catalogue',
        'trending', 'popular', 'bestseller', 'bestsellers', 'best-seller',
        'all', 'everything', 'anything', 'something', 'available',
        'vendor', 'vendors', 'store', 'stores', 'shop', 'shops',
        'seller', 'sellers', 'brand', 'brands',
    ];

    /** @var array<int, string> */
    private const ASSISTANT_STOP_WORDS = [
        'the', 'and', 'for', 'with', 'this', 'that', 'any', 'some', 'one',
        'please', 'want', 'need', 'buy', 'show', 'find', 'get', 'looking',
        'have', 'you', 'your', 'are', 'phone', 'mobile', 'smartphone', 'device',
    ];

    /** @var array<string, bool> */
    protected array $fulltextNameMatches = [];

    /** @var array<string, array<int, int>|null> */
    private array $boundedTranslatedIds = [];

    public function __construct(Product $product)
    {
        parent::__construct($product);
    }

    abstract protected function businessModule(): string;

    public function processImages(array $data, array $files): array
    {
        $storage = $this->storageDisk();
        $images = [];

        foreach ($data['existing_images'] ?? [] as $imageName) {
            $images[] = ['image_name' => $imageName, 'storage' => $storage];
        }

        foreach ($files['images'] ?? [] as $file) {
            $images[] = [
                'image_name' => $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $file),
                'storage' => $storage,
            ];
        }

        return ['image_names' => $images, 'colored_image_names' => []];
    }

    public function processUpdateImages(array $data, array $files, Model $product): array
    {
        $keptNames = $data['existing_images'] ?? [];
        $storage = $this->storageDisk();

        $images = array_values(array_filter(
            $this->storedGallery($product),
            static fn (array $image): bool => in_array($image['image_name'], $keptNames, true),
        ));

        foreach ($files['images'] ?? [] as $file) {
            $images[] = [
                'image_name' => $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $file),
                'storage' => $storage,
            ];
        }

        return ['image_names' => $images, 'colored_image_names' => []];
    }

    protected function query(): Builder
    {
        return parent::query()->businessModule($this->businessModule());
    }

    public function isBrandVisible(): bool
    {
        return Product::isBrandVisibleInModule(module: $this->businessModule());
    }

    public function isCodeTaken(string $code, mixed $exceptId = null): bool
    {
        return $this->model->newQuery()
            ->where('code', $code)
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    public function listFilters(
        string $state,
        ?string $addedBy = null,
        mixed $sellerId = null,
        array $catalogFilters = [],
        array $statuses = [],
    ): array {
        $statuses = $this->supportsStatusFilter($state) ? $statuses : [];
        $stateForStatusFilter = $statuses === [] ? $state : self::REQUEST_STATE_APPROVED;

        return array_filter([
            ...$catalogFilters,
            ...match ($stateForStatusFilter) {
                self::REQUEST_STATE_NEW => ['request_status' => self::REQUEST_STATUS_PENDING],
                self::REQUEST_STATE_APPROVED => ['request_status' => self::REQUEST_STATUS_APPROVED],
                self::REQUEST_STATE_DENIED => ['request_status' => self::REQUEST_STATUS_DENIED],
                self::REQUEST_STATE_SHIPPING_UPDATE => ['is_shipping_cost_updated' => 0],
                default => [],
            },
            'added_by' => $addedBy,
            'seller_id' => is_numeric($sellerId) ? (int) $sellerId : null,
            'status' => $statuses,
        ], static fn ($value): bool => $value !== null && $value !== []);
    }

    public function supportsStatusFilter(string $state): bool
    {
        return in_array($state, [self::REQUEST_STATE_ALL, self::REQUEST_STATE_APPROVED], true);
    }

    public function resolveOwner(?string $type): string
    {
        return match ($type) {
            'in-house', self::ADDED_BY_IN_HOUSE, self::ADDED_BY_ADMIN => self::ADDED_BY_IN_HOUSE,
            default => self::ADDED_BY_SELLER,
        };
    }

    public function resolveRequestState(mixed $value): string
    {
        return match ((string) $value) {
            (string) self::REQUEST_STATUS_PENDING, 'new-request', self::REQUEST_STATE_NEW => self::REQUEST_STATE_NEW,
            (string) self::REQUEST_STATUS_APPROVED, self::REQUEST_STATE_APPROVED => self::REQUEST_STATE_APPROVED,
            (string) self::REQUEST_STATUS_DENIED, self::REQUEST_STATE_DENIED => self::REQUEST_STATE_DENIED,
            self::REQUEST_STATE_SHIPPING_UPDATE => self::REQUEST_STATE_SHIPPING_UPDATE,
            default => self::REQUEST_STATE_ALL,
        };
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->getListQuery(searchValue: $searchValue, relations: $relations, withCount: $withCount, filters: $filters, sortBy: $sortBy);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $this->withoutListScopeFilters($filters)));
    }

    protected function getListPageIdsWithTotal(array $filters, ?string $sortBy, int $perPage, int $page): array
    {
        $query = $this->getListQuery(searchValue: null, relations: [], withCount: [], filters: $filters, sortBy: $sortBy)->withoutGlobalScope('translate');

        return $this->getPageIdsWithTotal(query: $query, perPage: $perPage, page: $page)
            ?? ['ids' => [], 'total' => $query->toBase()->getCountForPagination()];
    }

    protected function getListQuery(?string $searchValue, array $relations, array $withCount, array $filters, ?string $sortBy): Builder
    {
        $query = $this->relationQuery($relations)->withCount($this->withReviewCountForSort($withCount, $sortBy));

        if (! empty($filters[self::FILTER_ACTIVE])) {
            $query->active();
        }

        if (! empty($filters[self::FILTER_EXCLUDE_IDS])) {
            $query->whereNotIn('id', $filters[self::FILTER_EXCLUDE_IDS]);
        }

        if (! empty($filters[self::FILTER_FLASH_DEAL])) {
            $query->flashDeal($filters[self::FILTER_FLASH_DEAL]);
        }

        $filters = $this->withoutListScopeFilters($filters);

        $this->applyOwnershipFilters($query, $filters);
        $this->applySearch($query, $searchValue);
        $this->applyColumnFilters($query, $filters);

        in_array($sortBy, static::PRIORITY_SORTS, true)
            ? $this->applyPriority($query, $sortBy)
            : $this->applySort($query, $sortBy);

        return $query;
    }

    protected function withoutListScopeFilters(array $filters): array
    {
        return array_diff_key($filters, array_flip([self::FILTER_ACTIVE, self::FILTER_EXCLUDE_IDS, self::FILTER_FLASH_DEAL]));
    }

    public function getIndexableSlugs(): LazyCollection
    {
        return $this->query()
            ->withoutGlobalScope('translate')
            ->select(['id', 'slug', 'updated_at'])
            ->active()
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->lazyById(self::INDEXABLE_CHUNK_SIZE);
    }

    public function find(mixed $id, array $relations = [], array $withCount = []): ?Model
    {
        return $this->relationQuery($relations)->withCount($withCount)->find($id);
    }

    public function findUnscoped(mixed $id, array $relations = []): ?Model
    {
        return $this->query()
            ->withoutGlobalScopes()
            ->with(['translations', 'reviews', ...$relations])
            ->find($id);
    }

    public function existsInAnyBusinessModule(mixed $id): bool
    {
        return $this->model->newQuery()->withoutGlobalScopes()->whereKey($id)->exists();
    }

    public function findBy(array $filters = [], array $relations = []): ?Model
    {
        $query = $this->relationQuery($relations);

        $this->applyFilters($query, $filters);

        return $query->first();
    }

    public function getRandomDiscountedProduct(array $relations = []): ?Model
    {
        return $this->relationQuery($relations)
            ->active()
            ->where('discount', '>', 0)
            ->inRandomOrder()
            ->first();
    }

    public function findActiveBy(array $filters = [], array $relations = [], array $withCount = []): ?Model
    {
        $query = $this->relationQuery($relations)->active()->withCount($withCount);

        $this->applyFilters($query, $filters);

        return $query->first();
    }

    public function isVisibleOnStorefront(mixed $id): bool
    {
        return $this->query()
            ->active()
            ->whereKey($id)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->exists();
    }

    public function canBeActivated(Model $product): bool
    {
        return $product->added_by !== self::ADDED_BY_SELLER
            || (int) $product->request_status === self::REQUEST_STATUS_APPROVED;
    }

    public function isDenied(Model $product): bool
    {
        return (int) $product->request_status === self::REQUEST_STATUS_DENIED;
    }

    public function isApprovable(Model $product): bool
    {
        return $product->added_by === self::ADDED_BY_SELLER
            && in_array((int) $product->request_status, [self::REQUEST_STATUS_PENDING, self::REQUEST_STATUS_DENIED], true);
    }

    public function isApprovedOnAdminEdit(Model $product): bool
    {
        return $this->isApprovable(product: $product);
    }

    private function applyPriority(Builder $query, string $configName): void
    {
        $priority = getWebConfig(name: $configName);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            $fallbackColumn = self::PRIORITY_FALLBACK_SORTS[$configName] ?? null;

            match ($fallbackColumn) {
                null => $query->orderByDesc('id'),
                'reviews_avg_rating' => $this->orderByHighestRating($query),
                default => $query->orderByDesc($this->sortColumn($fallbackColumn)),
            };

            return;
        }

        $this->applyTemporaryCloseHide($query, $priority['temporary_close_sorting'] ?? null);

        if (($priority['out_of_stock_product'] ?? null) === 'hide') {
            $this->applyInStockOnly($query);
        }

        if (($priority['temporary_close_sorting'] ?? null) === 'desc') {
            $query->orderByRaw($this->shopTemporaryCloseExpression());
        }

        if (($priority['out_of_stock_product'] ?? null) === 'desc') {
            $query->orderByRaw($this->inStockSortExpression());
        }

        match ($priority['sort_by'] ?? null) {
            'latest_created' => $query->orderByDesc('id'),
            'first_created' => $query->orderBy('id'),
            'most_order' => $query->orderByDesc($this->sortColumn('order_details_count')),
            'reviews_count' => $query->orderByDesc($this->sortColumn('reviews_count')),
            'rating' => $this->orderByHighestRating($query),
            'a_to_z' => $query->orderBy('name'),
            'z_to_a' => $query->orderByDesc('name'),
            default => $query->orderByDesc('id'),
        };
    }

    protected function orderByHighestRating(Builder $query): Builder
    {
        return $query
            ->orderByDesc($this->sortColumn('reviews_avg_rating'))
            ->orderByDesc($this->sortColumn('reviews_count'))
            ->orderByDesc('products.id');
    }

    protected function isSortSourceDenormalized(): bool
    {
        return config('product.sort_source', 'denormalized') === 'denormalized';
    }

    protected function sortColumn(string $alias): string|Expression
    {
        if ($this->isSortSourceDenormalized()) {
            return [
                'reviews_avg_rating' => 'rating_avg',
                'reviews_count' => 'rating_count',
                'order_details_count' => 'order_count',
                'wish_list_count' => 'wishlist_count',
            ][$alias] ?? $alias;
        }

        return match ($alias) {
            'order_details_count' => DB::raw('(select count(*) from order_details where order_details.product_id = products.id)'),
            self::SOLD_QUANTITY_COLUMN => DB::raw("(select coalesce(sum(order_details.qty), 0) from order_details where order_details.product_id = products.id and order_details.delivery_status = '".self::DELIVERY_STATUS_DELIVERED."')"),
            'reviews_count' => DB::raw('(select count(*) from reviews where reviews.product_id = products.id and '.self::STOREFRONT_REVIEW_CONDITION.')'),
            'reviews_avg_rating' => DB::raw('(select avg(reviews.rating) from reviews where reviews.product_id = products.id and '.self::STOREFRONT_REVIEW_CONDITION.')'),
            default => $alias,
        };
    }

    public function countIdsAfter(int $afterId): int
    {
        return $this->model->newQuery()->where('id', '>', $afterId)->count();
    }

    public function getIdsAfter(int $afterId, int $limit): array
    {
        return $this->model->newQuery()
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function getRandomIds(int $limit): array
    {
        return $this->model->newQuery()->inRandomOrder()->limit($limit)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    public function refreshRatingAggregates(array $productIds): void
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));

        DB::update(
            'UPDATE products
             LEFT JOIN ('.$this->storefrontRatingAggregateSql($placeholders).') AS rated ON rated.product_id = products.id
             SET products.rating_avg = COALESCE(rated.rating_average, 0), products.rating_count = COALESCE(rated.rating_total, 0)
             WHERE products.id IN ('.$placeholders.')',
            [...$productIds, ...$productIds],
        );
    }

    public function refreshReviewFacetCounts(array $productIds): void
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return;
        }

        $categoryPaths = $this->model->newQueryWithoutScopes()
            ->toBase()
            ->whereIn('id', $productIds)
            ->distinct()
            ->get(array_keys(ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES))
            ->map(fn (object $categoryPath): array => (array) $categoryPath)
            ->all();

        if ($categoryPaths !== []) {
            event(ProductFacetsChangedEvent::forProductRows(productRows: $categoryPaths));
        }
    }

    public function refreshAggregates(array $productIds): int
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));

        return DB::update(
            'UPDATE products
             LEFT JOIN ('.$this->storefrontRatingAggregateSql($placeholders).') AS rated ON rated.product_id = products.id
             LEFT JOIN ('.$this->deliveredOrderAggregateSql($placeholders).') AS ordered ON ordered.product_id = products.id
             SET products.rating_avg = COALESCE(rated.rating_average, 0),
                 products.rating_count = COALESCE(rated.rating_total, 0),
                 products.order_count = COALESCE(ordered.order_total, 0),
                 products.sold_qty = COALESCE(ordered.unit_total, 0)
             WHERE products.id IN ('.$placeholders.')',
            [...$productIds, self::DELIVERY_STATUS_DELIVERED, ...$productIds, ...$productIds],
        );
    }

    public function refreshWishlistAggregates(array $productIds): int
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));

        return DB::update(
            'UPDATE products
             LEFT JOIN (SELECT wishlists.product_id, COUNT(*) AS saved_total FROM wishlists WHERE wishlists.product_id IN ('.$placeholders.') GROUP BY wishlists.product_id) AS saved ON saved.product_id = products.id
             SET products.wishlist_count = COALESCE(saved.saved_total, 0)
             WHERE products.id IN ('.$placeholders.')',
            [...$productIds, ...$productIds],
        );
    }

    public function getAggregateDriftIds(array $productIds): array
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));

        return array_map(fn (object $row): int => (int) $row->id, DB::select(
            'SELECT products.id
             FROM products
             LEFT JOIN ('.$this->storefrontRatingAggregateSql($placeholders).') AS rated ON rated.product_id = products.id
             LEFT JOIN ('.$this->deliveredOrderAggregateSql($placeholders).') AS ordered ON ordered.product_id = products.id
             WHERE products.id IN ('.$placeholders.')
               AND (products.rating_avg <> COALESCE(rated.rating_average, 0)
                 OR products.rating_count <> COALESCE(rated.rating_total, 0)
                 OR products.order_count <> COALESCE(ordered.order_total, 0)
                 OR products.sold_qty <> COALESCE(ordered.unit_total, 0))',
            [...$productIds, self::DELIVERY_STATUS_DELIVERED, ...$productIds, ...$productIds],
        ));
    }

    private function aggregateProductIds(array $productIds): array
    {
        return array_values(array_unique(array_filter(array_map(intval(...), $productIds), fn (int $id): bool => $id > 0)));
    }

    private function storefrontRatingAggregateSql(string $placeholders): string
    {
        return 'SELECT reviews.product_id, TRUNCATE(AVG(reviews.rating), 2) AS rating_average, COUNT(*) AS rating_total
            FROM reviews
            WHERE reviews.product_id IN ('.$placeholders.') AND '.self::STOREFRONT_REVIEW_CONDITION.'
            GROUP BY reviews.product_id';
    }

    private function deliveredOrderAggregateSql(string $placeholders): string
    {
        return 'SELECT order_details.product_id, COUNT(*) AS order_total, COALESCE(SUM(order_details.qty), 0) AS unit_total
            FROM order_details
            WHERE order_details.delivery_status = ? AND order_details.product_id IN ('.$placeholders.')
            GROUP BY order_details.product_id';
    }

    public function refreshDiscountedUnitPrices(array $productIds, ?QueryBuilder $runningClearanceDiscounts = null): int
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $clearance = $this->clearanceDiscountJoin($runningClearanceDiscounts);

        return DB::update(
            'UPDATE products '.$clearance['sql'].'
             SET products.discounted_unit_price = '.$this->discountedUnitPriceSql(hasClearance: $runningClearanceDiscounts !== null).'
             WHERE products.id IN ('.$placeholders.') AND products.business_module = ?',
            [...$clearance['bindings'], ...$this->discountedUnitPriceBindings(hasClearance: $runningClearanceDiscounts !== null), ...$productIds, $this->businessModule()],
        );
    }

    public function syncDiscountedUnitPrices(array $productIds, ?QueryBuilder $runningClearanceDiscounts = null): int
    {
        $changedCount = 0;

        foreach (array_chunk($this->aggregateProductIds($productIds), self::INDEXABLE_CHUNK_SIZE) as $chunk) {
            $changedCount += $this->refreshDiscountedUnitPrices(productIds: $chunk, runningClearanceDiscounts: $runningClearanceDiscounts);
        }

        if ($changedCount > 0) {
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
        }

        return $changedCount;
    }

    public function getDiscountedUnitPriceDriftIds(array $productIds, ?QueryBuilder $runningClearanceDiscounts = null): array
    {
        $productIds = $this->aggregateProductIds($productIds);

        if ($productIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $clearance = $this->clearanceDiscountJoin($runningClearanceDiscounts);

        return array_map(fn (object $row): int => (int) $row->id, DB::select(
            'SELECT products.id FROM products '.$clearance['sql'].'
             WHERE products.id IN ('.$placeholders.') AND products.business_module = ?
               AND products.discounted_unit_price <> CAST('.$this->discountedUnitPriceSql(hasClearance: $runningClearanceDiscounts !== null).' AS DECIMAL(30,12))',
            [...$clearance['bindings'], ...$productIds, $this->businessModule(), ...$this->discountedUnitPriceBindings(hasClearance: $runningClearanceDiscounts !== null)],
        ));
    }

    private function clearanceDiscountJoin(?QueryBuilder $runningClearanceDiscounts): array
    {
        if ($runningClearanceDiscounts === null) {
            return ['sql' => '', 'bindings' => []];
        }

        return [
            'sql' => 'LEFT JOIN ('.$runningClearanceDiscounts->toSql().') AS '.self::CLEARANCE_DISCOUNT_ALIAS.' ON '.self::CLEARANCE_DISCOUNT_ALIAS.'.product_id = products.id',
            'bindings' => $runningClearanceDiscounts->getBindings(),
        ];
    }

    private function discountedUnitPriceSql(bool $hasClearance): string
    {
        $productDiscount = 'CASE WHEN BINARY products.discount_type = ? THEN products.unit_price * products.discount / 100
            WHEN BINARY products.discount_type = ? THEN products.discount ELSE 0 END';

        if (! $hasClearance) {
            return 'products.unit_price - ('.$productDiscount.')';
        }

        $clearance = self::CLEARANCE_DISCOUNT_ALIAS;

        return "products.unit_price - CASE WHEN {$clearance}.product_id IS NULL THEN ({$productDiscount})
            ELSE (CASE WHEN BINARY {$clearance}.discount_type = ? THEN products.unit_price * ROUND({$clearance}.discount_amount) / 100
                WHEN BINARY {$clearance}.discount_type = ? THEN {$clearance}.discount_amount ELSE 0 END) END";
    }

    private function discountedUnitPriceBindings(bool $hasClearance): array
    {
        $productDiscountTypes = [self::DISCOUNT_TYPE_PERCENT, self::DISCOUNT_TYPE_FLAT];

        return $hasClearance
            ? [...$productDiscountTypes, ClearanceDiscountType::PERCENTAGE, ClearanceDiscountType::FLAT]
            : $productDiscountTypes;
    }

    protected function paginateListQuery(
        Builder $query,
        int|string $dataLimit,
        int $page,
        bool $isKeywordList = false,
        array $knownTotals = [],
        array $matchFigures = [],
    ): Collection|LengthAwarePaginator {
        if ($dataLimit === 'all') {
            return $isKeywordList ? $this->getKeywordMatchRows(query: $query) : $query->get();
        }

        if (! $this->isSortWindowPageable($query)) {
            return $query->paginate(perPage: (int) $dataLimit, page: $page, total: $this->getCachedListTotal(query: $query, knownTotals: $knownTotals));
        }

        return $this->paginateWithinSortWindow(query: $query, perPage: (int) $dataLimit, page: $page, isKeywordList: $isKeywordList, knownTotals: $knownTotals, matchFigures: $matchFigures);
    }

    protected function getKeywordMatchRows(Builder $query): Collection
    {
        return $query->limit($this->getKeywordMatchLimit())->get();
    }

    protected function getKeywordMatchLimit(): int
    {
        return max(1, (int) config('product.keyword_match_limit'));
    }

    /**
     * @return array{ids: array<int, int>, total: int, is_total_capped: bool, match_figures: array<string, int>}
     */
    protected function getKeywordPageSlice(Builder $query, int $perPage, int $page, array $matchFigures = []): array
    {
        $matchLimit = $this->getKeywordMatchLimit();
        $countedPage = $this->getPageIdsWithTotal(query: $query, perPage: $perPage, page: $page, matchLimit: $matchLimit, matchFigures: $matchFigures);
        $matchedTotal = $countedPage['total'] ?? $this->countMatchedRows(query: $query, matchLimit: $matchLimit);

        return [
            'ids' => array_slice($countedPage['ids'] ?? [], 0, max(0, $matchLimit - ($page - 1) * $perPage)),
            'total' => min($matchedTotal, $matchLimit),
            'is_total_capped' => $matchedTotal > $matchLimit,
            'match_figures' => $countedPage['match_figures'] ?? [],
        ];
    }

    protected function paginateKeywordSection(Builder $query, int|string $dataLimit, int $page, bool $isSliceCached = false): Collection|LengthAwarePaginator
    {
        if ($dataLimit === 'all') {
            return $this->getKeywordMatchRows(query: $query);
        }

        $perPage = max(1, (int) $dataLimit);
        $page = max(1, $page);
        $slice = $isSliceCached
            ? $this->getCachedKeywordPageSlice(query: $query, perPage: $perPage, page: $page)
            : $this->getKeywordPageSlice(query: $query, perPage: $perPage, page: $page);

        return $this->newCappedTotalPaginator(
            items: $this->hydratePageRows(query: $query, ids: $slice['ids']),
            total: $slice['total'],
            perPage: $perPage,
            page: $page,
            isTotalCapped: $slice['is_total_capped'],
        );
    }

    protected function hydratePageRows(Builder $query, array $ids): Collection
    {
        if ($ids === []) {
            return Collection::make();
        }

        $pageQuery = $this->query()
            ->setEagerLoads($query->getEagerLoads())
            ->whereIn($query->qualifyColumn('id'), $ids);

        $pageQuery->getQuery()
            ->select($query->getQuery()->columns ?? [$query->qualifyColumn('*')])
            ->addBinding($query->getQuery()->getRawBindings()['select'], 'select');

        return $this->sortByIdPosition(products: $pageQuery->get(), ids: $ids);
    }

    protected function sortByIdPosition(Collection $products, array $ids): Collection
    {
        $positions = array_flip($ids);

        return $products
            ->sortBy(fn (Model $product): int => $positions[$product->id] ?? PHP_INT_MAX)
            ->values();
    }

    protected function newCappedTotalPaginator(mixed $items, int $total, int $perPage, int $page, bool $isTotalCapped = false, array $matchFigures = []): CappedTotalPaginator
    {
        return new CappedTotalPaginator(
            items: $items,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
            isTotalCapped: $isTotalCapped,
            matchFigures: $matchFigures,
        );
    }

    private function paginateWithinSortWindow(Builder $query, int $perPage, int $page, bool $isKeywordList, array $knownTotals, array $matchFigures): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);

        $slice = $isKeywordList
            ? $this->getCachedKeywordPageSlice(query: $query, perPage: $perPage, page: $page, matchFigures: $matchFigures)
            : $this->getPageSlice(query: $query, perPage: $perPage, page: $page, knownTotals: $knownTotals);

        return $this->newCappedTotalPaginator(
            items: $this->hydrateSortWindowPage(query: $query, ids: $slice['ids'], isVisibilityRechecked: $isKeywordList),
            total: $slice['total'],
            perPage: $perPage,
            page: $page,
            isTotalCapped: $slice['is_total_capped'] ?? false,
            matchFigures: $slice['match_figures'] ?? [],
        );
    }

    private function getCachedKeywordPageSlice(Builder $query, int $perPage, int $page, array $matchFigures = []): array
    {
        $ranking = AppCache::rememberStale(
            group: self::LIST_TOTAL_CACHE_GROUPS,
            key: self::KEYWORD_RANKING_CACHE_KEY,
            params: [
                'scope' => hash('xxh128', preg_replace(self::TIME_OF_DAY_LITERAL_PATTERN, "'\\1'", $this->pageIdQuery(query: $query)->toRawSql())),
                'match_limit' => $this->getKeywordMatchLimit(),
                'match_figures' => $matchFigures === [] ? null : hash('xxh128', serialize($matchFigures)),
            ],
            build: fn (): array => $this->getKeywordRanking(query: $query, matchFigures: $matchFigures),
        );

        return $this->sliceKeywordRanking(ranking: $ranking, perPage: $perPage, page: $page);
    }

    /**
     * @return array{ids: string, match_figures: array<string, int>}
     */
    protected function getKeywordRanking(Builder $query, array $matchFigures = []): array
    {
        $rankedQuery = $this->countedPageIdQuery(query: $query, matchLimit: $this->getKeywordMatchLimit());

        foreach ($matchFigures as $alias => $expression) {
            $rankedQuery->selectRaw($expression.' AS '.$rankedQuery->getGrammar()->wrap($alias));
        }

        $rows = $rankedQuery->get();

        return [
            'ids' => $this->packIds(ids: $rows->map(fn (object $row): int => (int) $row->id)->all()),
            'match_figures' => array_map(fn (string $alias): int => (int) $rows->sum($alias), array_combine(array_keys($matchFigures), array_keys($matchFigures))),
        ];
    }

    /** @return array{ids: array<int, int>, total: int, is_total_capped: bool, match_figures: array<string, int>} */
    protected function sliceKeywordRanking(array $ranking, int $perPage, int $page): array
    {
        $matchLimit = $this->getKeywordMatchLimit();
        $matchedTotal = intdiv(strlen($ranking['ids']), self::PACKED_ID_BYTES);
        $pageIds = $this->unpackIds(packedIds: substr($ranking['ids'], max(0, ($page - 1) * $perPage) * self::PACKED_ID_BYTES, $perPage * self::PACKED_ID_BYTES));

        return [
            'ids' => array_slice($pageIds, 0, max(0, $matchLimit - ($page - 1) * $perPage)),
            'total' => min($matchedTotal, $matchLimit),
            'is_total_capped' => $matchedTotal > $matchLimit,
            'match_figures' => $pageIds === [] ? [] : $ranking['match_figures'],
        ];
    }

    private function countMatchedRows(Builder $query, int $matchLimit): int
    {
        return DB::query()
            ->fromSub($this->matchedSortRowsQuery(query: $query)->limit($matchLimit + 1), $query->getModel()->getTable())
            ->count();
    }

    /**
     * @return array{ids: array<int, int>, total: int}
     */
    private function getPageSlice(Builder $query, int $perPage, int $page, array $knownTotals): array
    {
        $countedPageIds = null;

        $total = $this->getCachedListTotal(
            query: $query,
            knownTotals: $knownTotals,
            countWithPage: $this->getLeadingSortKey($query->getQuery()) === null
                ? function () use ($query, $perPage, $page, &$countedPageIds): ?int {
                    $countedPage = $this->getPageIdsWithTotal(query: $query, perPage: $perPage, page: $page);
                    $countedPageIds = $countedPage['ids'] ?? null;

                    return $countedPage['total'] ?? null;
                }
            : null,
        );

        return [
            'ids' => $countedPageIds ?? ($total > ($page - 1) * $perPage ? $this->getSortWindowPageIds(query: $query, perPage: $perPage, page: $page, total: $total) : []),
            'total' => $total,
        ];
    }

    private function getCachedListTotal(Builder $query, ?Closure $countWithPage = null, array $knownTotals = []): int
    {
        $countQuery = $this->countableListQuery($query);

        return AppCache::rememberStale(
            group: self::LIST_TOTAL_CACHE_GROUPS,
            key: self::LIST_TOTAL_CACHE_KEY,
            params: ['scope' => hash('xxh128', preg_replace(self::TIME_OF_DAY_LITERAL_PATTERN, "'\\1'", $countQuery->toRawSql()))],
            build: fn (): int => $this->resolveKnownListTotal(countQuery: $countQuery, knownTotals: $knownTotals)
                ?? $countWithPage?->__invoke()
                ?? $countQuery->getCountForPagination(),
        );
    }

    private function resolveKnownListTotal(QueryBuilder $countQuery, array $knownTotals): ?int
    {
        $countSql = $countQuery->toRawSql();

        foreach ([[$this->query()->active(), fn (): int => $this->getActiveTotal()], ...$knownTotals] as [$referenceQuery, $total]) {
            if ($countSql === $this->countableListQuery($referenceQuery)->toRawSql()) {
                return $total();
            }
        }

        return null;
    }

    private function isSortWindowPageable(Builder $query): bool
    {
        $baseQuery = $query->getQuery();

        return empty($baseQuery->joins) && empty($baseQuery->groups) && empty($baseQuery->havings) && empty($baseQuery->unions)
            && $baseQuery->limit === null && $baseQuery->offset === null;
    }

    private function countableListQuery(Builder $query): QueryBuilder
    {
        $baseQuery = (clone $query)->toBase();

        if (! empty($baseQuery->havings) || ! empty($baseQuery->groups) || ! empty($baseQuery->unions)) {
            return $baseQuery->cloneWithout(['orders', 'limit', 'offset'])->cloneWithoutBindings(['order']);
        }

        return $baseQuery->cloneWithout(['columns', 'orders', 'limit', 'offset'])->cloneWithoutBindings(['select', 'order']);
    }

    /**
     * @return array{ids: array<int, int>, total: int}|null
     */
    private function getPageIdsWithTotal(Builder $query, int $perPage, int $page, ?int $matchLimit = null, array $matchFigures = []): ?array
    {
        if (! $this->supportsWindowFunctions()) {
            return $this->getPageIdsWithSeparateTotal(pageQuery: $this->countedPageIdQuery(query: $query, matchLimit: $matchLimit), perPage: $perPage, page: $page, matchFigures: $matchFigures);
        }

        $pageQuery = $this->countedPageIdQuery(query: $query, matchLimit: $matchLimit)
            ->selectRaw('COUNT(*) OVER () AS '.self::LIST_TOTAL_WINDOW_COLUMN);

        foreach ($matchFigures as $alias => $expression) {
            $pageQuery->selectRaw('SUM('.$expression.') OVER () AS '.$pageQuery->getGrammar()->wrap($alias));
        }

        $rows = $pageQuery->forPage($page, $perPage)->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $firstRow = $rows->first();

        return [
            'ids' => $rows->map(fn (object $row): int => (int) $row->id)->all(),
            'total' => (int) $firstRow->{self::LIST_TOTAL_WINDOW_COLUMN},
            'match_figures' => array_map(fn (string $alias): int => (int) $firstRow->{$alias}, array_combine(array_keys($matchFigures), array_keys($matchFigures))),
        ];
    }

    private function getPageIdsWithSeparateTotal(QueryBuilder $pageQuery, int $perPage, int $page, array $matchFigures): ?array
    {
        $rows = (clone $pageQuery)->forPage($page, $perPage)->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $matchedRows = $pageQuery->cloneWithout(['orders', 'limit', 'offset'])->cloneWithoutBindings(['order']);
        $totalsQuery = $matchedRows->cloneWithout(['columns'])->cloneWithoutBindings(['select'])
            ->selectRaw('COUNT(*) AS '.self::LIST_TOTAL_WINDOW_COLUMN);

        foreach ($matchFigures as $alias => $expression) {
            $totalsQuery->selectRaw('SUM('.$expression.') AS '.$totalsQuery->getGrammar()->wrap($alias));
        }

        $totals = empty($matchedRows->groups) && empty($matchedRows->havings) && ! $matchedRows->distinct
            ? $totalsQuery->first()
            : (object) [self::LIST_TOTAL_WINDOW_COLUMN => DB::query()->fromSub($matchedRows, 'matched_rows')->count()];

        return [
            'ids' => $rows->map(fn (object $row): int => (int) $row->id)->all(),
            'total' => (int) $totals->{self::LIST_TOTAL_WINDOW_COLUMN},
            'match_figures' => array_map(fn (string $alias): int => (int) ($totals->{$alias} ?? 0), array_combine(array_keys($matchFigures), array_keys($matchFigures))),
        ];
    }

    private function supportsWindowFunctions(): bool
    {
        $connection = DB::connection();

        if (! $connection instanceof MySqlConnection) {
            return true;
        }

        return version_compare(
            $connection->getServerVersion(),
            $connection->isMaria() ? self::MARIADB_WINDOW_FUNCTION_VERSION : self::MYSQL_WINDOW_FUNCTION_VERSION,
            '>=',
        );
    }

    private function pageIdQuery(Builder $query): QueryBuilder
    {
        $idQuery = clone (clone $query)->toBase();

        if (! $this->isOrderedBySelectAlias($idQuery)) {
            $idQuery->columns = null;
            $idQuery->bindings['select'] = [];
            $idQuery->select($query->qualifyColumn('id'));
        }

        return $idQuery;
    }

    private function isFulltextMatched(QueryBuilder $query): bool
    {
        foreach ($query->wheres as $where) {
            if (($where['boolean'] ?? 'and') !== 'and') {
                continue;
            }

            $nestedWheres = $where['type'] === 'Nested' ? $where['query']->wheres : [];
            $isFulltextGroup = count($nestedWheres) === 1 && $nestedWheres[0]['type'] === 'Fulltext';

            if ($where['type'] === 'Fulltext' || $isFulltextGroup) {
                return true;
            }
        }

        return false;
    }

    private function countedPageIdQuery(Builder $query, ?int $matchLimit = null): QueryBuilder
    {
        $baseQuery = (clone $query)->toBase();
        $isOrderedBySelectAlias = $this->isOrderedBySelectAlias($baseQuery);

        if ($matchLimit === null && (! $this->isFulltextMatched($baseQuery) || $isOrderedBySelectAlias)) {
            return $this->pageIdQuery(query: $query);
        }

        $table = $query->getModel()->getTable();
        $matchedRows = $isOrderedBySelectAlias ? $this->matchedSortRowsWithAliasesQuery(query: $query) : $this->matchedSortRowsQuery(query: $query);

        $pageIdQuery = DB::query()
            ->fromSub($this->capMatchedRows(query: $query, matchedRows: $matchedRows, matchLimit: $matchLimit), $table)
            ->selectRaw(sprintf(self::MATERIALIZED_ROWS_HINT, $table).' '.$baseQuery->getGrammar()->wrap($table.'.id'));

        $pageIdQuery->orders = $baseQuery->orders;
        $pageIdQuery->bindings['order'] = $baseQuery->bindings['order'];

        return $pageIdQuery;
    }

    protected function capMatchesInNameOrder(Builder $query): Builder
    {
        $query->macro(self::NAME_ORDERED_MATCH_CAP_MACRO, fn (): bool => true);

        return $query;
    }

    private function capMatchedRows(Builder $query, QueryBuilder $matchedRows, ?int $matchLimit): QueryBuilder
    {
        if ($matchLimit === null) {
            return $matchedRows;
        }

        if (! $query->hasMacro(self::NAME_ORDERED_MATCH_CAP_MACRO)) {
            return $matchedRows->limit($matchLimit + 1);
        }

        $table = $query->getModel()->getTable();

        return $matchedRows->whereIn($table.'.id', DB::query()
            ->fromSub($this->nameOrderedMatchIdQuery(query: $query)->limit($matchLimit + 1), self::CAPPED_MATCHES_ALIAS)
            ->select(self::CAPPED_MATCHES_ALIAS.'.id'));
    }

    private function nameOrderedMatchIdQuery(Builder $query): QueryBuilder
    {
        $table = $query->getModel()->getTable();
        $idQuery = (clone $query)->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->select($table.'.id');

        foreach (self::NAME_INDEX_ORDER_COLUMNS as $column) {
            $idQuery->orderBy($table.'.'.$column);
        }

        return $idQuery;
    }

    private function matchedSortRowsQuery(Builder $query): QueryBuilder
    {
        $table = $query->getModel()->getTable();

        return (clone $query)->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->select(array_map(fn (string $column): string => $table.'.'.$column, self::MATCHED_ROW_SORT_COLUMNS));
    }

    private function matchedSortRowsWithAliasesQuery(Builder $query): QueryBuilder
    {
        $aliasedColumns = $this->getUniqueAliasedColumns(query: (clone $query)->toBase());

        $matchedRows = $this->matchedSortRowsQuery(query: $query);
        $matchedRows->columns = [...$matchedRows->columns, ...$aliasedColumns['columns']];
        $matchedRows->bindings['select'] = $aliasedColumns['bindings'];

        return $matchedRows;
    }

    /** @return array{columns: array<int, Expression>, bindings: array<int, mixed>} */
    private function getUniqueAliasedColumns(QueryBuilder $query): array
    {
        $grammar = $query->getGrammar();
        $selectBindings = $query->bindings['select'];
        $expressions = array_values(array_filter($query->columns ?? [], fn (mixed $column): bool => $column instanceof Expression));
        $columns = [];
        $bindings = [];
        $keptAliases = [];
        $bindingOffset = 0;

        foreach ($expressions as $expression) {
            $columnSql = (string) $expression->getValue($grammar);
            $placeholderCount = substr_count($columnSql, '?');
            $columnBindings = array_slice($selectBindings, $bindingOffset, $placeholderCount);
            $bindingOffset += $placeholderCount;
            $alias = $this->getSelectAlias(columnSql: $columnSql);

            if ($alias !== null && isset($keptAliases[$alias])) {
                continue;
            }

            if ($alias !== null) {
                $keptAliases[$alias] = true;
            }

            $columns[] = $expression;
            array_push($bindings, ...$columnBindings);
        }

        if ($bindingOffset !== count($selectBindings)) {
            return ['columns' => $expressions, 'bindings' => $selectBindings];
        }

        return ['columns' => $columns, 'bindings' => $bindings];
    }

    private function getSortWindowPageIds(Builder $query, int $perPage, int $page, int $total): array
    {
        $idQuery = $this->pageIdQuery(query: $query);

        if ($total > (int) config('product.sort_window_min_total', 10000)) {
            $this->applySortWindow(query: $idQuery, rowsNeeded: $page * $perPage);
        }

        return $idQuery->forPage($page, $perPage)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function applySortWindow(QueryBuilder $query, int $rowsNeeded): void
    {
        $key = $this->getLeadingSortKey($query);

        if ($key === null || $rowsNeeded < 1) {
            return;
        }

        $boundary = $query->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->orderBy($key['column'], $key['direction'])
            ->offset($rowsNeeded - 1)
            ->limit(1)
            ->value($key['column']);

        if ($boundary === null) {
            return;
        }

        if ($key['direction'] === 'desc') {
            $query->where($key['column'], '>=', $boundary);

            return;
        }

        $query->where(fn (QueryBuilder $window) => $window->where($key['column'], '<=', $boundary)->orWhereNull($key['column']));
    }

    private function getLeadingSortKey(QueryBuilder $query): ?array
    {
        $leadingOrder = $query->orders[0] ?? null;
        $name = is_string($leadingOrder['column'] ?? null) ? Str::after(str_replace('`', '', $leadingOrder['column']), $query->from.'.') : null;

        if ($name === null || ! in_array($name, self::SORT_WINDOW_COLUMNS, true)) {
            return null;
        }

        return [
            'name' => $name,
            'column' => $query->from.'.'.$name,
            'direction' => strtolower((string) $leadingOrder['direction']) === 'desc' ? 'desc' : 'asc',
        ];
    }

    protected function getSelectAliases(QueryBuilder $query): array
    {
        $grammar = $query->getGrammar();
        $aliases = [];

        foreach ($query->columns ?? [] as $column) {
            $alias = $this->getSelectAlias(columnSql: $column instanceof Expression ? (string) $column->getValue($grammar) : (string) $column);

            if ($alias !== null) {
                $aliases[] = $alias;
            }
        }

        return $aliases;
    }

    private function getSelectAlias(string $columnSql): ?string
    {
        return preg_match('/\sas\s+`?(\w+)`?\s*$/i', $columnSql, $match) === 1 ? $match[1] : null;
    }

    private function isOrderedBySelectAlias(QueryBuilder $query): bool
    {
        $grammar = $query->getGrammar();
        $aliases = $this->getSelectAliases(query: $query);

        foreach ($query->orders ?? [] as $order) {
            $orderSql = match (true) {
                isset($order['sql']) => (string) $order['sql'],
                ($order['column'] ?? null) instanceof Expression => (string) $order['column']->getValue($grammar),
                default => (string) ($order['column'] ?? ''),
            };

            foreach ($aliases as $alias) {
                if (preg_match('/(^|[^\w.])`?'.preg_quote($alias, '/').'`?($|[^\w])/', $orderSql) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hydrateSortWindowPage(Builder $query, array $ids, bool $isVisibilityRechecked = false): Collection
    {
        if ($ids === []) {
            return $this->model->newCollection();
        }

        $pageQuery = clone $query;
        $pageBaseQuery = $pageQuery->getQuery();
        $pageBaseQuery->wheres = [];
        $pageBaseQuery->bindings['where'] = [];
        $pageBaseQuery->orders = null;
        $pageBaseQuery->bindings['order'] = [];

        $positions = array_flip($ids);

        return $pageQuery->whereIn($query->qualifyColumn('id'), $ids)
            ->when($isVisibilityRechecked, fn (Builder $builder) => $builder->active())
            ->get()
            ->sortBy(fn (Model $product): int => $positions[$product->id] ?? PHP_INT_MAX)
            ->values();
    }

    protected function shopTemporaryCloseExpression(): string
    {
        $inHouseClosed = isInHouseShopTemporarilyClosed() ? 1 : 0;

        return "CASE WHEN products.added_by = 'admin' THEN {$inHouseClosed}
            ELSE COALESCE((SELECT shops.temporary_close FROM shops WHERE shops.seller_id = products.user_id LIMIT 1), 0) END";
    }

    public function getActiveOptions(): Collection
    {
        return $this->query()->active()->get(['id', 'name', 'slug']);
    }

    public function getReviewedOptions(?string $searchValue, int $limit, array $relations = []): Collection
    {
        return $this->getListQuery(searchValue: $searchValue, relations: $relations, withCount: [], filters: ['has_reviews' => true], sortBy: null)
            ->limit($limit)
            ->get();
    }

    public function getPortfolioSourceRow(int $id, array $columns): ?array
    {
        $row = $this->model->newQuery()->whereKey($id)->toBase()->first($columns);

        return $row === null ? null : (array) $row;
    }

    /** @return array<int, int> */
    public function getVendorIdsOfProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereKey($productIds)
            ->where('added_by', self::ADDED_BY_SELLER)
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($userId): int => (int) $userId)
            ->all();
    }

    public function getSellerProductCountsByBusinessModule(int $sellerId): array
    {
        return $this->model->newQuery()
            ->where(['added_by' => self::ADDED_BY_SELLER, 'user_id' => $sellerId])
            ->selectRaw('business_module, COUNT(*) as total')
            ->groupBy('business_module')
            ->pluck('total', 'business_module')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        if (! empty($filters[self::FILTER_ACTIVE])) {
            $query->active();
        }

        if (! empty($filters[self::FILTER_CREATED_BETWEEN])) {
            $query->whereBetween('created_at', $filters[self::FILTER_CREATED_BETWEEN]);
        }

        if (isset($filters[self::FILTER_DISCOUNTED_OR_IDS])) {
            $ids = (array) $filters[self::FILTER_DISCOUNTED_OR_IDS];

            $query->where(fn (Builder $builder) => $builder
                ->where('discount', '!=', 0)
                ->when($ids !== [], fn (Builder $inner) => $inner->orWhereIn('id', $ids)));
        }

        if (! empty($filters[self::FILTER_EXCLUDE_IDS])) {
            $query->whereNotIn('id', $filters[self::FILTER_EXCLUDE_IDS]);
        }

        if (! empty($filters[self::FILTER_FLASH_DEAL])) {
            $query->flashDeal($filters[self::FILTER_FLASH_DEAL]);
        }

        if (! empty($filters[self::FILTER_FEATURED_DEAL])) {
            $query->featuredDeal($filters[self::FILTER_FEATURED_DEAL]);
        }

        unset(
            $filters[self::FILTER_ACTIVE],
            $filters[self::FILTER_CREATED_BETWEEN],
            $filters[self::FILTER_DISCOUNTED_OR_IDS],
            $filters[self::FILTER_EXCLUDE_IDS],
            $filters[self::FILTER_FLASH_DEAL],
            $filters[self::FILTER_FEATURED_DEAL],
        );

        $this->applyAttributeFilter(query: $query, filters: $filters);
        unset($filters[self::FILTER_ATTRIBUTE_ID]);

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function exists(array $params): bool
    {
        $query = $this->query();

        $this->applyAttributeFilter(query: $query, filters: $params);
        unset($params[self::FILTER_ATTRIBUTE_ID]);

        return $this->applyFilters($query, $params)->exists();
    }

    private function applyAttributeFilter(Builder $query, array $filters): void
    {
        if (empty($filters[self::FILTER_ATTRIBUTE_ID])) {
            return;
        }

        $attributeId = (int) $filters[self::FILTER_ATTRIBUTE_ID];
        $validAttributes = "IF(JSON_VALID(`attributes`), `attributes`, '[]')";

        $query->whereRaw(
            sql: "(JSON_CONTAINS({$validAttributes}, ?) OR JSON_CONTAINS({$validAttributes}, ?))",
            bindings: [json_encode((string) $attributeId), json_encode($attributeId)],
        );
    }

    public function getActiveProductIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->query()->active()->whereIn('id', $productIds)->pluck('id')->all();
    }

    public function getIds(array $filters = [], ?string $searchValue = null): array
    {
        return $this->getIdQuery(filters: $filters, searchValue: $searchValue)->pluck('id')->toArray();
    }

    public function getIdQuery(array $filters = [], ?string $searchValue = null): Builder
    {
        $query = $this->query();

        if (! empty($filters[self::FILTER_ACTIVE])) {
            $query->active();
        }

        $this->applyOwnershipFilters($query, $filters);
        $this->applySearch($query, $searchValue);
        $this->applyColumnFilters($query, $filters);

        return $query->select($query->qualifyColumn('id'));
    }

    public function getCountsBySeller(array $sellerIds): array
    {
        if ($sellerIds === []) {
            return [];
        }

        return $this->query()
            ->where('added_by', self::ADDED_BY_SELLER)
            ->whereIn('user_id', $sellerIds)
            ->selectRaw('user_id, COUNT(*) AS seller_count')
            ->groupBy('user_id')
            ->pluck('seller_count', 'user_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    public function getSellerProductIdsMatchingAllWords(int $sellerId, string $searchValue): array
    {
        return $this->query()
            ->where('added_by', self::ADDED_BY_SELLER)
            ->where('user_id', $sellerId)
            ->where(function (Builder $matched) use ($searchValue): void {
                foreach (explode(' ', $searchValue) as $word) {
                    $matched->where('name', 'like', "%{$word}%");
                }
            })
            ->pluck('id')
            ->all();
    }

    public function getSellerRestockSearchIds(int $sellerId, string $searchValue): array
    {
        $likeValue = $this->escapeLikeWildcards($searchValue);
        $translatedIds = $this->translatedIds(searchValue: $searchValue);

        return $this->query()
            ->where('added_by', self::ADDED_BY_SELLER)
            ->where('user_id', $sellerId)
            ->where(fn (Builder $matched) => $matched
                ->where('name', 'like', "%{$likeValue}%")
                ->orWhere('code', 'like', "%{$likeValue}%")
                ->orWhereIn('id', $translatedIds))
            ->pluck('id')
            ->all();
    }

    public function getActiveIds(array $filters = []): array
    {
        return $this->getActiveIdQuery(filters: $filters)->pluck('id')->all();
    }

    public function getActiveIdQuery(array $filters = []): Builder
    {
        $query = $this->query()->active();

        $this->applyOwnershipFilters($query, $filters);
        $this->applyColumnFilters($query, $filters);

        return $query->select($query->qualifyColumn('id'));
    }

    public function countActive(array $filters = []): int
    {
        return $this->getActiveIdQuery(filters: $filters)->count();
    }

    public function existsActive(array $filters = []): bool
    {
        return $this->getActiveIdQuery(filters: $filters)->exists();
    }

    public function getLimitedActiveList(
        array $filters = [],
        array $excludeIds = [],
        array $relations = [],
        array $withCount = [],
        int $dataLimit = DEFAULT_DATA_LIMIT,
        ?string $sortBy = null,
    ): Collection {
        $query = $this->getActiveIdQuery(filters: $filters)
            ->select($this->model->qualifyColumn('*'))
            ->with($relations)
            ->withCount($this->withReviewCountForSort($withCount, $sortBy));

        if ($excludeIds !== []) {
            $query->whereNotIn($this->model->qualifyColumn('id'), $excludeIds);
        }

        $this->applySort($query, $sortBy);

        return $query->limit($dataLimit)->get();
    }

    public function getRandomActiveIds(int $limit, array $filters = []): array
    {
        $idColumn = $this->model->qualifyColumn('id');
        [$firstId, $lastId] = $this->getCachedIdBounds();

        if ($limit < 1 || $lastId === 0) {
            return [];
        }

        $sampledIds = $this->getActiveIdQuery(filters: $filters)
            ->whereIn($idColumn, $this->drawCandidateIds(firstId: $firstId, lastId: $lastId, count: $limit * self::RANDOM_CANDIDATE_MULTIPLIER))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->shuffle()
            ->take($limit)
            ->values()
            ->all();

        if (count($sampledIds) === $limit) {
            return $sampledIds;
        }

        return [...$sampledIds, ...$this->getActiveIdsAroundPivot(
            filters: $filters,
            pivotId: random_int($firstId, $lastId),
            excludeIds: $sampledIds,
            limit: $limit - count($sampledIds),
        )];
    }

    /** @return array{0: int, 1: int} */
    private function getCachedIdBounds(): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::PRODUCTS,
            key: self::ID_BOUNDS_CACHE_KEY,
            params: ['module' => $this->businessModule()],
            build: function (): array {
                $idColumn = $this->model->qualifyColumn('id');

                return [
                    (int) $this->query()->toBase()->orderBy($idColumn)->value($idColumn),
                    (int) $this->query()->toBase()->orderByDesc($idColumn)->value($idColumn),
                ];
            },
        );
    }

    private function drawCandidateIds(int $firstId, int $lastId, int $count): array
    {
        if ($lastId - $firstId < $count) {
            return range($firstId, $lastId);
        }

        $candidateIds = [];

        while (count($candidateIds) < $count) {
            $candidateIds[random_int($firstId, $lastId)] = true;
        }

        return array_keys($candidateIds);
    }

    private function getActiveIdsAroundPivot(array $filters, int $pivotId, array $excludeIds, int $limit): array
    {
        $idColumn = $this->model->qualifyColumn('id');
        $idsFromPivot = fn (string $operator, string $direction, int $count): array => $this->getActiveIdQuery(filters: $filters)
            ->whereNotIn($idColumn, $excludeIds)
            ->where($idColumn, $operator, $pivotId)
            ->orderBy($idColumn, $direction)
            ->limit($count)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $idsAbove = $idsFromPivot('>=', 'asc', $limit);

        return count($idsAbove) === $limit
            ? $idsAbove
            : [...$idsAbove, ...$idsFromPivot('<', 'desc', $limit - count($idsAbove))];
    }

    public function getInHouseIdQuery(): Builder
    {
        return $this->query()
            ->withoutGlobalScope('translate')
            ->select('id')
            ->where('added_by', self::ADDED_BY_ADMIN);
    }

    public function getActiveInHouseIds(): array
    {
        return $this->query()
            ->active()
            ->where('added_by', self::ADDED_BY_ADMIN)
            ->pluck('id')
            ->all();
    }

    public function getActiveIdsBySellers(array $sellerIds, bool $includeInHouse = false): array
    {
        if ($sellerIds === [] && ! $includeInHouse) {
            return [];
        }

        $idsByOwner = [];

        if ($includeInHouse) {
            $idsByOwner[self::OWNER_IN_HOUSE] = $this->query()->withoutGlobalScope('translate')->active()
                ->where('added_by', self::ADDED_BY_ADMIN)
                ->pluck('id')
                ->all();
        }

        if ($sellerIds !== []) {
            $rows = $this->query()->withoutGlobalScope('translate')->active()
                ->where('added_by', self::ADDED_BY_SELLER)
                ->whereIn('user_id', $sellerIds)
                ->get(['id', 'user_id']);

            foreach ($rows as $row) {
                $idsByOwner[(int) $row->user_id][] = (int) $row->id;
            }
        }

        return $idsByOwner;
    }

    public function getActiveOwnerQueries(array $sellerIds, bool $includeInHouse = false): array
    {
        $sortedSellerIds = array_values(array_unique(array_map('intval', $sellerIds)));
        sort($sortedSellerIds);

        return array_values(array_filter([
            $includeInHouse ? $this->activeOwnerQuery(sellerIds: null) : null,
            $sortedSellerIds !== [] ? $this->activeOwnerQuery(sellerIds: $sortedSellerIds) : null,
        ]));
    }

    private function activeOwnerQuery(?array $sellerIds): Builder
    {
        $query = $this->query()->withoutGlobalScope('translate')->active();
        $addedByColumn = $query->qualifyColumn('added_by');
        $userIdColumn = $query->qualifyColumn('user_id');

        $sellerIds === null
            ? $query->where($addedByColumn, self::ADDED_BY_ADMIN)
            : $query->where($addedByColumn, self::ADDED_BY_SELLER)->whereIn($userIdColumn, $sellerIds);

        return $query
            ->select($query->qualifyColumn('id').' AS '.self::OWNER_QUERY_PRODUCT_COLUMN)
            ->selectRaw(
                "CASE WHEN {$addedByColumn} = ? THEN ? ELSE CAST({$userIdColumn} AS CHAR) END AS ".self::OWNER_QUERY_OWNER_COLUMN,
                [self::ADDED_BY_ADMIN, self::OWNER_IN_HOUSE],
            );
    }

    public function getCachedActiveCountsByOwners(array $sellerIds, bool $includeInHouse = false): array
    {
        $counts = [];

        foreach ($this->getActiveOwnerQueries(sellerIds: $sellerIds, includeInHouse: $includeInHouse) as $ownerQuery) {
            $counts += AppCache::rememberStale(
                group: [CacheGroup::SHOPS, CacheGroup::PRODUCTS],
                key: self::ACTIVE_COUNTS_BY_OWNER_CACHE_KEY,
                params: ['module' => $this->businessModule(), 'owner_query' => md5($ownerQuery->toRawSql())],
                build: fn (): array => $this->countActiveByOwners(ownerQuery: $ownerQuery),
            );
        }

        return $counts;
    }

    private function countActiveByOwners(Builder $ownerQuery): array
    {
        $ownerColumn = self::OWNER_QUERY_OWNER_COLUMN;

        return $this->model->newQueryWithoutScopes()
            ->fromSub($ownerQuery, 'owned_products')
            ->groupBy($ownerColumn)
            ->selectRaw("{$ownerColumn}, COUNT(*) AS total_product")
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [self::castOwnerKey($row->{$ownerColumn}) => (int) $row->total_product])
            ->all();
    }

    public function getActiveCategoryCountResolver(bool $isDiscountedOnly = false): Closure
    {
        return fn (string $column, array $categoryIds): array => $this->getActiveCountsByCategory(
            column: $column,
            categoryIds: $categoryIds,
            isDiscountedOnly: $isDiscountedOnly,
        );
    }

    public function getActiveBrandCountResolver(): Closure
    {
        return fn (): array => $this->getActiveBrandCounts();
    }

    /** @return array<int, int> */
    public function getActiveCountsByCategory(string $column, array $categoryIds, bool $isDiscountedOnly = false): array
    {
        $index = ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES[$column] ?? null;
        $categoryIds = array_values(array_unique(array_map(intval(...), $categoryIds)));
        sort($categoryIds);

        if ($index === null || $categoryIds === []) {
            return [];
        }

        $figure = $isDiscountedOnly ? self::FACET_DISCOUNTED_COUNT : self::FACET_PRODUCT_COUNT;

        $figures = AppCache::rememberStale(
            group: self::ACTIVE_FACET_COUNTS_CACHE_GROUPS,
            key: self::ACTIVE_CATEGORY_COUNTS_CACHE_KEY,
            params: ['column' => $column, 'category_ids' => hash('xxh128', implode(',', $categoryIds))],
            build: function () use ($column, $index, $categoryIds): array {
                $counts = [];

                foreach ($this->countActiveFacets(index: $index, groupColumns: [$column, ...self::CATEGORY_INDEX_VISIBILITY_COLUMNS], facetColumns: [$column], scope: [$column => $categoryIds]) as $row) {
                    $counts[(int) $row->{$column}] = $this->facetFigures(row: $row);
                }

                return $counts;
            },
        );

        return array_map(fn (array $facetFigures): int => $facetFigures[$figure], $figures);
    }

    /**
     * @return array<int, int>
     */
    public function getActiveBrandCounts(): array
    {
        $counts = [];

        foreach ($this->getCachedActiveBrandCensus() as $brands) {
            foreach ($brands as $brandId => $figures) {
                $counts[$brandId] = ($counts[$brandId] ?? 0) + $figures[self::FACET_PRODUCT_COUNT];
            }
        }

        unset($counts[self::FACET_NO_BRAND]);

        return $counts;
    }

    public function getActiveTotal(): int
    {
        return array_sum(array_column($this->getCachedActiveBrandCensus()[$this->businessModule()] ?? [], self::FACET_PRODUCT_COUNT));
    }

    public function getActiveNonZeroDiscountTotal(): int
    {
        return array_sum(array_column($this->getCachedActiveBrandCensus()[$this->businessModule()] ?? [], self::FACET_NON_ZERO_DISCOUNT_COUNT));
    }

    public function getActiveOwnerFigureResolver(): Closure
    {
        return fn (?int $sellerId): array => $this->getActiveOwnerFigures(sellerId: $sellerId);
    }

    /**
     * @return array{product_count: int, review_count: int, rating_sum: int, positive_review_count: int}
     */
    public function getActiveOwnerFigures(?int $sellerId): array
    {
        return $this->getCachedActiveOwnerCensus()[$sellerId ?? self::OWNER_IN_HOUSE] ?? array_fill_keys(self::OWNER_FIGURE_COLUMNS, 0);
    }

    /**
     * @return array<int|string, array<string, int>>
     */
    private function getCachedActiveOwnerCensus(): array
    {
        return AppCache::rememberStale(
            group: self::ACTIVE_FACET_COUNTS_CACHE_GROUPS,
            key: self::ACTIVE_OWNER_FIGURES_CACHE_KEY,
            params: ['module' => $this->businessModule()],
            build: function (): array {
                $census = [];
                $ownerColumn = self::OWNER_QUERY_OWNER_COLUMN;

                $rows = $this->getOwnerFigureSource()
                    ->active()
                    ->businessModule($this->businessModule())
                    ->where(fn (Builder $owners) => $owners
                        ->where('added_by', self::ADDED_BY_ADMIN)
                        ->orWhere(fn (Builder $vendors) => $vendors->where('added_by', self::ADDED_BY_SELLER)->whereNotNull('user_id')))
                    ->toBase()
                    ->selectRaw("CASE WHEN added_by = ? THEN ? ELSE CAST(user_id AS CHAR) END AS {$ownerColumn}", [self::ADDED_BY_ADMIN, self::OWNER_IN_HOUSE])
                    ->selectRaw(self::OWNER_FIGURE_SUMS)
                    ->groupBy($ownerColumn)
                    ->get();

                foreach ($rows as $row) {
                    $census[self::castOwnerKey($row->{$ownerColumn})] = array_map(
                        fn (string $figure): int => (int) $row->{$figure},
                        array_combine(self::OWNER_FIGURE_COLUMNS, self::OWNER_FIGURE_COLUMNS),
                    );
                }

                return $census;
            },
        );
    }

    private function getOwnerFigureSource(): Builder
    {
        if (DB::table(ProductCategoryFacetCountService::TABLE)->exists()) {
            return $this->model->newQueryWithoutScopes()
                ->from(ProductCategoryFacetCountService::TABLE, $this->model->getTable())
                ->forceIndex(self::FACET_OWNER_FIGURES_INDEX)
                ->where('category_column', ProductCategoryFacetCountService::WHOLE_CATALOG_CATEGORY_COLUMN);
        }

        return $this->model->newQueryWithoutScopes()->fromSub($this->getProductOwnerFigureGroups(), $this->model->getTable());
    }

    private function getProductOwnerFigureGroups(): QueryBuilder
    {
        $visibilityColumns = array_map(fn (string $column): string => $this->model->qualifyColumn($column), ProductCategoryFacetCountService::VISIBILITY_COLUMNS);

        return $this->model->newQueryWithoutScopes()
            ->toBase()
            ->leftJoinSub(
                DB::table('reviews')
                    ->selectRaw('reviews.product_id, '.ProductCategoryFacetCountService::PRODUCT_REVIEW_FIGURES, [ProductCategoryFacetCountService::POSITIVE_REVIEW_RATING])
                    ->where('reviews.status', ProductCategoryFacetCountService::REVIEW_STATUS_ACTIVE)
                    ->groupBy('reviews.product_id'),
                'product_reviews',
                'product_reviews.product_id',
                '=',
                $this->model->qualifyColumn('id'),
            )
            ->select($visibilityColumns)
            ->selectRaw(self::OWNER_SOURCE_FIGURES)
            ->groupBy($visibilityColumns);
    }

    /**
     * @return array<string, array<int, array<int, int>>>
     */
    private function getCachedActiveBrandCensus(): array
    {
        return AppCache::rememberStale(
            group: self::ACTIVE_FACET_COUNTS_CACHE_GROUPS,
            key: self::ACTIVE_BRAND_COUNTS_CACHE_KEY,
            build: function (): array {
                $census = [];

                foreach ($this->countActiveFacets(index: self::BRAND_COUNT_INDEX, groupColumns: self::BRAND_INDEX_VISIBILITY_COLUMNS, facetColumns: ['business_module', 'brand_id']) as $row) {
                    $census[(string) $row->business_module][(int) $row->brand_id] = $this->facetFigures(row: $row);
                }

                return $census;
            },
        );
    }

    private function countActiveFacets(string $index, array $groupColumns, array $facetColumns, array $scope = []): SupportCollection
    {
        if (! DB::table(ProductCategoryFacetCountService::TABLE)->exists()) {
            return $this->model->newQueryWithoutScopes()
                ->fromSub($this->getProductVisibilityGroups(index: $index, groupColumns: $groupColumns, scope: $scope), $this->model->getTable())
                ->active()
                ->toBase()
                ->select($facetColumns)
                ->selectRaw(self::FACET_FIGURE_SUMS)
                ->groupBy($facetColumns)
                ->get();
        }

        $categoryColumn = $scope === [] ? null : array_key_first($scope);
        $summaryColumns = array_map(fn (string $column): string => $column === $categoryColumn ? self::FACET_SUMMARY_CATEGORY_COLUMN : $column, $facetColumns);

        return $this->model->newQueryWithoutScopes()
            ->from(ProductCategoryFacetCountService::TABLE, $this->model->getTable())
            ->active()
            ->toBase()
            ->where('category_column', $categoryColumn ?? ProductCategoryFacetCountService::WHOLE_CATALOG_CATEGORY_COLUMN)
            ->when($categoryColumn !== null, fn (QueryBuilder $builder) => $builder->whereIn(self::FACET_SUMMARY_CATEGORY_COLUMN, reset($scope)))
            ->select(array_map(
                fn (string $summaryColumn, string $facetColumn): string => $summaryColumn === $facetColumn ? $facetColumn : "{$summaryColumn} as {$facetColumn}",
                $summaryColumns,
                $facetColumns,
            ))
            ->selectRaw(self::FACET_FIGURE_SUMS)
            ->groupBy($summaryColumns)
            ->get();
    }

    private function getProductVisibilityGroups(string $index, array $groupColumns, array $scope): QueryBuilder
    {
        return $this->model->newQueryWithoutScopes()
            ->toBase()
            ->forceIndex($index)
            ->when($scope !== [], fn (QueryBuilder $builder) => $builder->whereIn(array_key_first($scope), reset($scope)))
            ->select($groupColumns)
            ->selectRaw('COUNT(*) AS product_count, SUM(discount > 0) AS discounted_count, SUM(discount <> 0) AS non_zero_discount_count')
            ->groupBy($groupColumns);
    }

    /**
     * @return array<int, int>
     */
    private function facetFigures(object $row): array
    {
        return [
            self::FACET_PRODUCT_COUNT => (int) $row->product_count,
            self::FACET_DISCOUNTED_COUNT => (int) $row->discounted_count,
            self::FACET_NON_ZERO_DISCOUNT_COUNT => (int) $row->non_zero_discount_count,
        ];
    }

    public static function castOwnerKey(int|string $ownerKey): int|string
    {
        return $ownerKey === self::OWNER_IN_HOUSE ? $ownerKey : (int) $ownerKey;
    }

    public function getStockLimitList(
        int $stockLimit,
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()->with($relations)->withCount($withCount);

        $this->applyOwnershipFilters($query, $filters);
        $this->applySearch($query, $searchValue);
        $this->applyLowStockCondition(query: $query, stockLimit: $stockLimit);
        $this->applyColumnFilters($query, $filters);

        in_array($sortBy, self::STOCK_SORTS, true)
            ? $this->applyStockSort($query, $sortBy)
            : $this->applySort($query, $sortBy);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    /** @return array{0: string, 1: array<int, int>} */
    public function getLowStockCondition(int $stockLimit): array
    {
        return [$this->lowestStockExpression().' <= '.$this->stockThresholdExpression(), [max($stockLimit, 0)]];
    }

    /** @return array<int, array{threshold: int, lowest_stock: int}> */
    public function getStockLevels(array $productIds, int $stockLimit): array
    {
        $levels = [];

        foreach (array_chunk(array_values(array_unique(array_map('intval', $productIds))), self::STOCK_LEVEL_CHUNK_SIZE) as $chunk) {
            $rows = $this->query()
                ->whereIntegerInRaw('products.id', $chunk)
                ->selectRaw('products.id, '.$this->stockThresholdExpression().' AS stock_threshold, '.$this->lowestStockExpression().' AS lowest_stock', [max($stockLimit, 0)])
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $levels[(int) $row->id] = ['threshold' => (int) $row->stock_threshold, 'lowest_stock' => (int) $row->lowest_stock];
            }
        }

        return $levels;
    }

    protected function applyLowStockCondition(Builder $query, int $stockLimit): void
    {
        [$condition, $bindings] = $this->getLowStockCondition(stockLimit: $stockLimit);

        $query->whereRaw($condition, $bindings);
    }

    protected function productStockLevelExpression(): ?string
    {
        return null;
    }

    protected function lowestVariationStockExpression(): string
    {
        return '(SELECT products_retail.lowest_variation_stock FROM products_retail WHERE products_retail.product_id = products.id)';
    }

    private function stockThresholdExpression(): string
    {
        $vendorStockLimit = 'sellers.'.static::VENDOR_STOCK_LIMIT_COLUMN;
        $vendorStockLimitExpression = "(SELECT CASE WHEN {$vendorStockLimit} > 0 THEN {$vendorStockLimit} END FROM sellers WHERE sellers.id = products.user_id AND products.added_by = '".self::ADDED_BY_SELLER."')";

        return 'COALESCE('.implode(', ', array_filter([$this->productStockLevelExpression(), $vendorStockLimitExpression, '?'])).')';
    }

    private function lowestStockExpression(): string
    {
        return 'LEAST(products.current_stock, COALESCE('.$this->lowestVariationStockExpression().', products.current_stock))';
    }

    public function getStatusCounts(?string $searchValue = null, array $filters = []): array
    {
        $query = $this->query();

        $this->applyOwnershipFilters($query, $filters);
        $this->applySearch($query, $searchValue);
        $this->applyColumnFilters($query, array_diff_key($filters, ['status' => null]));

        $counts = $query->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'active' => (int) ($counts[1] ?? 0),
            'inactive' => (int) ($counts[0] ?? 0),
        ];
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $updated = (bool) $this->query()->where('id', $id)->update(['status' => $status]);
        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        if ($updated) {
            event(new ProductPortfolioChangedEvent(productId: (int) $id, previousValues: ['status' => (int) ! $status]));
            event(ProductFacetsChangedEvent::forProductRows(productRows: $this->getCategoryPaths(query: $this->query()->whereKey($id))));
        }

        return $updated;
    }

    public function create(
        array $data,
        array $files = [],
        string $addedBy = self::ADDED_BY_ADMIN,
        ?int $userId = null,
        int|string $shopId = 0,
        array $colorNames = [],
        ?array $images = null,
    ): ?Model {
        $images ??= $this->processImages($data, $files);
        $variations = $this->buildVariations($data, $colorNames);

        $attributes = $this->buildCommonAttributes($data, $images, $variations, $addedBy, $userId, $shopId, $files);

        return DB::transaction(function () use ($attributes): Model {
            return $this->query()->create($attributes);
        });
    }

    public function update(
        mixed $id,
        array $data,
        array $files = [],
        string $updateBy = self::ADDED_BY_ADMIN,
        array $colorNames = [],
        ?array $images = null,
    ): ?Model {
        $product = $this->findUnscoped($id);

        if ($product === null) {
            return null;
        }

        $images ??= $this->processUpdateImages($data, $files, $product);
        $variations = $this->buildVariations($data, $colorNames);

        $attributes = $this->buildCommonUpdateAttributes($data, $images, $variations, $product, $updateBy, $files);

        return DB::transaction(function () use ($product, $attributes): Model {
            $product->update($attributes);
            AppCache::forgetGroup(CacheGroup::PRODUCTS);

            return $product->refresh();
        });
    }

    public function updateQuantity(mixed $id, int $currentStock): bool
    {
        $product = $this->query()->find($id);

        if ($product === null) {
            return false;
        }

        return (bool) DB::transaction(function () use ($product, $currentStock): bool {
            $product->update(['current_stock' => $currentStock]);

            return true;
        });
    }

    public function findForCart(mixed $id): ?Model
    {
        return $this->query()
            ->active()
            ->with(['digitalVariation', 'retailDetail', 'seller.shop', ...self::activeClearanceSaleRelation()])
            ->where('id', $id)
            ->first();
    }

    public function getActiveCartProducts(array $ids): Collection
    {
        return $this->query()
            ->active()
            ->whereIn('id', $ids)
            ->with(['digitalVariation', 'retailDetail', 'seller.shop'])
            ->get()
            ->keyBy('id');
    }

    public function updateStockForOrderDetail(object|array $orderDetail, string $status, bool $allowStockShortage = false): ?array
    {
        $isRestoring = in_array($status, self::STOCK_RESTORING_ORDER_STATUSES, true);

        if ($orderDetail['is_stock_decreased'] != ($isRestoring ? 1 : 0)) {
            return null;
        }

        $product = $this->model->newQuery()->find($orderDetail['product_id']);

        if ($product === null) {
            return null;
        }

        $quantityChange = (int) ($isRestoring ? $orderDetail['qty'] : -$orderDetail['qty']);
        $isStockGuarded = ! $allowStockShortage && $quantityChange < 0 && $product['product_type'] === self::PRODUCT_TYPE_PHYSICAL;
        $isShortageClamped = $allowStockShortage && $quantityChange < 0;

        DB::transaction(function () use ($product, $orderDetail, $quantityChange, $isStockGuarded, $isShortageClamped): void {
            $retailDetail = $product->retailDetail()->lockForUpdate()->first();
            $variationData = [];

            foreach (json_decode($retailDetail?->variation ?? '[]', true) as $variation) {
                if ($orderDetail['variant'] == $variation['type']) {
                    if ($isStockGuarded && (float) $variation['qty'] + $quantityChange < 0) {
                        throw new InsufficientStockException;
                    }

                    $variation['qty'] = $isShortageClamped ? max(0, $variation['qty'] + $quantityChange) : $variation['qty'] + $quantityChange;
                }
                $variationData[] = $variation;
            }

            $isStockUpdated = $this->model->newQuery()
                ->where('id', $product['id'])
                ->when($isStockGuarded, fn (Builder $builder) => $builder->where('current_stock', '>=', -$quantityChange))
                ->update(['current_stock' => DB::raw($isShortageClamped ? 'GREATEST(COALESCE(current_stock, 0) + '.$quantityChange.', 0)' : 'COALESCE(current_stock, 0) + '.$quantityChange)]) === 1;

            if ($isStockGuarded && ! $isStockUpdated) {
                throw new InsufficientStockException;
            }

            if ($isStockUpdated) {
                $stockBefore = (int) ($product['current_stock'] ?? 0);
                $stockAfter = $isShortageClamped ? max(0, $stockBefore + $quantityChange) : $stockBefore + $quantityChange;
                $this->announceStockChange(productId: (int) $product['id'], quantityChange: $stockAfter - $stockBefore, isChanged: true);
            }
            $product->retailDetail()->updateOrCreate(
                ['product_id' => $product['id']],
                ['variation' => json_encode($variationData)],
            );
        });

        return ['is_stock_decreased' => $isRestoring ? 0 : 1, 'delivery_status' => $status];
    }

    public function getOrderSnapshotAttributes(mixed $id): ?array
    {
        return $this->model->newQuery()
            ->where(['id' => $id])
            ->with(['digitalVariation', ...self::activeClearanceSaleRelation()])
            ->first()
            ?->toArray();
    }

    public function deductStockForOrderItem(array $product, mixed $variant, int|float $quantity): bool
    {
        if (($product['product_type'] ?? null) !== self::PRODUCT_TYPE_PHYSICAL || $quantity <= 0) {
            return true;
        }

        return DB::transaction(fn (): bool => $this->deductVariationStock(productId: $product['id'], variant: $variant, quantity: $quantity)
            && $this->announceStockChange(
                productId: (int) $product['id'],
                quantityChange: (int) -$quantity,
                isChanged: $this->model->newQuery()
                    ->where(['id' => $product['id']])
                    ->where('current_stock', '>=', $quantity)
                    ->decrement('current_stock', $quantity) === 1,
            ));
    }

    protected function announceStockChange(int $productId, int $quantityChange, bool $isChanged): bool
    {
        if ($isChanged && $quantityChange !== 0) {
            event(new ProductPortfolioChangedEvent(productId: $productId, stockChange: $quantityChange));
        }

        return $isChanged;
    }

    private function deductVariationStock(mixed $productId, mixed $variant, int|float $quantity): bool
    {
        if (blank($variant)) {
            return true;
        }

        $retailDetail = $this->model->newFromBuilder(['id' => $productId])->retailDetail()->lockForUpdate()->first();
        $variations = json_decode((string) ($retailDetail['variation'] ?? ''), true);

        if (! is_array($variations) || $variations === []) {
            return true;
        }

        $isVariantFound = false;

        foreach ($variations as $index => $variation) {
            if (($variation['type'] ?? null) != $variant) {
                continue;
            }

            if ((float) ($variation['qty'] ?? 0) < $quantity) {
                return false;
            }

            $variations[$index]['qty'] = $variation['qty'] - $quantity;
            $isVariantFound = true;
        }

        return ! $isVariantFound || $this->model->newFromBuilder(['id' => $productId])->retailDetail()->updateOrCreate(
            ['product_id' => $productId],
            ['variation' => json_encode($variations)],
        ) !== null;
    }

    public function delete(mixed $id): bool
    {
        $product = $this->findUnscoped($id);

        if ($product === null) {
            return false;
        }

        $filePaths = array_map(
            static fn (mixed $image): string => self::IMAGE_DIRECTORY.(is_array($image) ? $image['image_name'] : $image),
            json_decode($product->images, true) ?: [],
        );
        $filePaths[] = self::THUMBNAIL_DIRECTORY.$product->thumbnail;

        return (bool) DB::transaction(function () use ($product, $filePaths): bool {
            $this->deleteTranslations([$product->id]);
            $this->deleteSeoMetaRows([$product->id]);
            $isDeleted = (bool) $product->delete();

            DB::afterCommit(function () use ($filePaths): void {
                foreach ($filePaths as $filePath) {
                    $this->deleteFile(filePath: $filePath);
                }
            });

            return $isDeleted;
        });
    }

    public function deleteMany(array $filters): bool
    {
        $query = $this->query();

        $this->applyColumnFilters($query, $filters);

        $productIds = $query->pluck('id')->toArray();

        if ($productIds === []) {
            return false;
        }

        return (bool) DB::transaction(function () use ($productIds): bool {
            $categoryPaths = $this->getCategoryPaths(query: $this->query()->whereIn('id', $productIds));
            $this->deleteTranslations($productIds);
            $this->deleteSeoMetaRows($productIds);
            $vendorIds = $this->getVendorIdsOfProducts(productIds: $productIds);
            $deleted = (bool) $this->query()->whereIn('id', $productIds)->delete();
            CacheGroupObserver::forgetGroupsOfVendors(model: Product::class, vendorIds: $vendorIds);
            event(ProductFacetsChangedEvent::forProductRows(productRows: $categoryPaths));

            return $deleted;
        });
    }

    private function deleteSeoMetaRows(array $productIds): void
    {
        $this->model->seoMeta()->getRelated()->newQuery()
            ->whereIn('product_id', $productIds)
            ->lazyById()
            ->each(function (Model $seoMeta): void {
                $seoMeta->delete();
            });
    }

    public function updateShift(string $type, mixed $fromId, mixed $toId): bool
    {
        if (! $toId) {
            return false;
        }

        return DB::transaction(function () use ($type, $fromId, $toId): bool {
            $categoryPaths = match ($type) {
                self::SHIFT_BRAND => $this->getCategoryPaths(query: $this->query()->where('brand_id', $fromId)),
                self::SHIFT_CATEGORY => [...$this->getCategoryPaths(query: $this->query()->where('category_id', $fromId)), ['category_id' => $toId]],
                default => [],
            };

            $isShifted = match ($type) {
                self::SHIFT_BRAND => (bool) $this->query()
                    ->where('brand_id', $fromId)
                    ->update(['brand_id' => $toId]),
                self::SHIFT_CATEGORY => (bool) $this->query()
                    ->where('category_id', $fromId)
                    ->update([
                        'category_ids' => json_encode([['id' => $toId, 'position' => 1]]),
                        'category_id' => $toId,
                        'sub_category_id' => null,
                        'sub_sub_category_id' => null,
                    ]),
                default => false,
            };
            AppCache::forgetGroup(CacheGroup::PRODUCTS);

            if ($isShifted) {
                event(ProductFacetsChangedEvent::forProductRows(productRows: $categoryPaths));
            }

            return $isShifted;
        });
    }

    public function updateCategoryPathShift(string $type, mixed $fromId, array $categoryPath): bool
    {
        $fromColumn = match ($type) {
            self::SHIFT_SUB_CATEGORY => 'sub_category_id',
            self::SHIFT_SUB_SUB_CATEGORY => 'sub_sub_category_id',
            default => null,
        };

        $categoryPath = array_values(array_filter($categoryPath));

        if ($fromColumn === null || $categoryPath === []) {
            return false;
        }

        return DB::transaction(function () use ($fromColumn, $fromId, $categoryPath): bool {
            $categoryPaths = [
                ...$this->getCategoryPaths(query: $this->query()->where($fromColumn, $fromId)),
                ['category_id' => $categoryPath[0], 'sub_category_id' => $categoryPath[1] ?? null, 'sub_sub_category_id' => $categoryPath[2] ?? null],
            ];

            $isShifted = (bool) $this->query()
                ->where($fromColumn, $fromId)
                ->update([
                    'category_ids' => json_encode(array_map(
                        fn (mixed $categoryId, int $index): array => ['id' => (string) $categoryId, 'position' => $index + 1],
                        $categoryPath,
                        array_keys($categoryPath),
                    )),
                    'category_id' => $categoryPath[0],
                    'sub_category_id' => $categoryPath[1] ?? null,
                    'sub_sub_category_id' => $categoryPath[2] ?? null,
                ]);
            AppCache::forgetGroup(CacheGroup::PRODUCTS);

            if ($isShifted) {
                event(ProductFacetsChangedEvent::forProductRows(productRows: $categoryPaths));
            }

            return $isShifted;
        });
    }

    public function updateParentCategory(mixed $subCategoryId, mixed $parentCategoryId): void
    {
        DB::transaction(function () use ($subCategoryId, $parentCategoryId): void {
            $previousCategoryPaths = $this->getCategoryPaths(query: $this->query()->where('sub_category_id', $subCategoryId));

            $updatedRows = $this->query()
                ->where('sub_category_id', $subCategoryId)
                ->update([
                    'category_id' => $parentCategoryId,
                    'category_ids' => DB::raw("JSON_SET(CAST(category_ids AS JSON), '$[0].id', '{$parentCategoryId}')"),
                ]);
            AppCache::forgetGroup(CacheGroup::PRODUCTS);

            if ($updatedRows > 0) {
                event(ProductFacetsChangedEvent::forProductRows(productRows: [
                    ...$previousCategoryPaths,
                    ...array_map(fn (array $categoryPath): array => ['category_id' => $parentCategoryId, ...array_diff_key($categoryPath, ['category_id' => null])], $previousCategoryPaths),
                ]));
            }
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategoryPaths(Builder $query): array
    {
        return $query->toBase()
            ->distinct()
            ->lockForUpdate()
            ->get(array_keys(ProductCategoryFacetCountService::CATEGORY_COLUMN_INDEXES))
            ->map(fn (object $categoryPath): array => (array) $categoryPath)
            ->all();
    }

    public function getUniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while ($this->isCodeTaken($code));

        return $code;
    }

    public function getDefaultContentLanguage(): string
    {
        return getSystemDefaultLanguage();
    }

    public function syncTags(Model $product, ?string $tags): void
    {
        $names = array_filter(array_map('trim', explode(',', (string) $tags)), static fn (string $name): bool => $name !== '');

        $tagIds = [];

        foreach ($names as $name) {
            $tag = $product->tags()->getRelated()->newQuery()->firstOrCreate(['tag' => $name]);
            $tagIds[] = $tag->id;
        }

        $product->tags()->sync($tagIds);
    }

    public function getCombinations(array $options): array
    {
        return array_reduce(
            $options,
            static fn (array $carry, array $values): array => array_merge(...array_map(
                static fn (array $row): array => array_map(
                    static fn ($value): array => [...$row, $value],
                    $values,
                ),
                $carry,
            )),
            [[]],
        );
    }

    public function getOptions(array $data): array
    {
        $options = [];

        if ($this->hasColors($data)) {
            $options[] = $data['colors'];
        }

        foreach ($data['choice_no'] ?? [] as $no) {
            $options[] = array_values(array_filter(
                explode(',', implode('|', $data['choice_options_'.$no] ?? [])),
                static fn (string $value): bool => $value !== '',
            ));
        }

        return $options;
    }

    public function getChoiceOptions(array $data): array
    {
        $choiceOptions = [];

        foreach ($data['choice_no'] ?? [] as $index => $no) {
            $choiceOptions[] = [
                'name' => 'choice_'.$no,
                'title' => $data['choice'][$index] ?? null,
                'options' => explode(',', implode('|', $data['choice_options_'.$no] ?? [])),
            ];
        }

        return $choiceOptions;
    }

    public function getCategoriesArray(array $data): array
    {
        $levels = [
            1 => $data['category_id'] ?? null,
            2 => $data['sub_category_id'] ?? null,
            3 => $data['sub_sub_category_id'] ?? null,
        ];

        $categories = [];

        foreach ($levels as $position => $id) {
            if ($id !== null && $id !== '') {
                $categories[] = ['id' => (string) $id, 'position' => $position];
            }
        }

        return $categories;
    }

    public function getSlug(array $data): string
    {
        return $this->uniqueRandomSuffixSlug(text: $this->baseLocaleValue($data, 'name'), fallback: 'product', query: $this->model->newQuery());
    }

    public function buildVariations(array $data, array $colorNames = []): array
    {
        $combinations = $this->getCombinations($this->getOptions($data));

        if (empty($combinations[0])) {
            return [];
        }

        $hasColors = $this->hasColors($data);
        $variations = [];

        foreach ($combinations as $combination) {
            $type = '';

            foreach ($combination as $index => $value) {
                if ($index > 0) {
                    $type .= '-'.str_replace(' ', '', $value);

                    continue;
                }

                $type .= $hasColors ? ($colorNames[$value] ?? $value) : str_replace(' ', '', $value);
            }

            $key = str_replace('.', '_', $type);

            $variations[] = [
                'type' => $type,
                'price' => currencyConverter(abs($data['price_'.$key] ?? 0)),
                'sku' => $data['sku_'.$key] ?? null,
                'qty' => abs($data['qty_'.$key] ?? 0),
            ];
        }

        return $variations;
    }

    public function getTotalQuantity(array $variations): int
    {
        return (int) array_sum(array_column($variations, 'qty'));
    }

    protected function applyOwnershipFilters(Builder $query, array $filters): void
    {
        $addedBy = $filters['added_by'] ?? null;

        if (in_array($addedBy, [self::ADDED_BY_IN_HOUSE, self::ADDED_BY_ADMIN], true)) {
            $query->where('added_by', self::ADDED_BY_ADMIN);
        } elseif ($addedBy !== null) {
            $query->where('added_by', self::ADDED_BY_SELLER);
        }

        if (! in_array($filters['request_status'] ?? null, [null, '', self::REQUEST_STATE_ALL], true)) {
            $query->where('request_status', $filters['request_status']);
        }

        if (! in_array($filters['seller_id'] ?? null, [null, '', self::REQUEST_STATE_ALL], true)) {
            $query->where('user_id', $filters['seller_id']);
        }

        if (! empty($filters[self::FILTER_EXCLUDE_OWNER])) {
            $this->excludeOwnerProducts(
                query: $query,
                addedBy: (string) ($filters[self::FILTER_EXCLUDE_OWNER]['added_by'] ?? ''),
                ownerId: (int) ($filters[self::FILTER_EXCLUDE_OWNER]['user_id'] ?? 0),
            );
        }
    }

    private function excludeOwnerProducts(Builder $query, string $addedBy, int $ownerId): void
    {
        if (in_array($addedBy, [self::ADDED_BY_IN_HOUSE, self::ADDED_BY_ADMIN], true)) {
            $query->where('added_by', '!=', self::ADDED_BY_ADMIN);

            return;
        }

        $query->where(fn (Builder $otherOwner) => $otherOwner
            ->where('added_by', '!=', self::ADDED_BY_SELLER)
            ->orWhere('user_id', '!=', $ownerId));
    }

    protected function applySearch(Builder $query, ?string $searchValue): void
    {
        if (! $searchValue) {
            return;
        }

        $likeValue = $this->escapeLikeWildcards($searchValue);

        $query->where(function (Builder $inner) use ($searchValue, $likeValue): void {
            $this->applyNameSearch($inner, $searchValue);

            $inner->orWhere('code', 'like', "%{$likeValue}%")
                ->when(is_numeric($searchValue), fn (Builder $builder) => $builder->orWhere('id', $searchValue));

            $this->applyTranslatedNameMatch(query: $inner, searchValue: $searchValue);
        });
    }

    private function applyTranslatedNameMatch(Builder $query, string $searchValue): void
    {
        $translatedIds = $this->getBoundedTranslatedIds(searchValue: $searchValue);

        $translatedIds === null
            ? $query->orWhereExists($this->translatedIdQuery(searchValue: $searchValue)->whereColumn('translationable_id', $query->qualifyColumn('id')))
            : $query->orWhereIn('id', $translatedIds);
    }

    /**
     * @return array<int, int>|null
     */
    private function getBoundedTranslatedIds(string $searchValue): ?array
    {
        $bound = $this->getKeywordMatchLimit();
        $scope = hash('xxh128', serialize(['model' => $this->model::class, 'value' => $searchValue, 'bound' => $bound]));

        if (! array_key_exists($scope, $this->boundedTranslatedIds)) {
            $packedIds = AppCache::rememberStale(
                group: CacheGroup::PRODUCTS,
                key: self::BOUNDED_TRANSLATED_MATCH_CACHE_KEY,
                params: ['scope' => $scope],
                build: fn (): ?string => $this->packBoundedTranslatedIds(searchValue: $searchValue, bound: $bound),
            );

            $this->boundedTranslatedIds[$scope] = $packedIds === null ? null : $this->unpackIds(packedIds: $packedIds);
        }

        return $this->boundedTranslatedIds[$scope];
    }

    private function packBoundedTranslatedIds(string $searchValue, int $bound): ?string
    {
        $translatedIds = $this->translatedIdQuery(searchValue: $searchValue)
            ->distinct()
            ->limit($bound + 1)
            ->pluck('translationable_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        return count($translatedIds) > $bound ? null : $this->packIds(ids: $translatedIds);
    }

    protected function packIds(array $ids): string
    {
        return $ids === [] ? '' : pack('J*', ...$ids);
    }

    /**
     * @return array<int, int>
     */
    protected function unpackIds(string $packedIds): array
    {
        return $packedIds === '' ? [] : array_values(unpack('J*', $packedIds));
    }

    protected function applyNameSearch(Builder $query, string $searchValue, array $terms = [], bool $isInsideWordMatch = false): void
    {
        $fulltextQuery = $this->isFulltextSearch() && ! $isInsideWordMatch
            ? $this->nameFulltextQuery(searchValue: $searchValue, terms: $terms)
            : null;

        if ($fulltextQuery !== null) {
            $query->whereFullText('name', $fulltextQuery, ['mode' => 'boolean']);

            return;
        }

        foreach ($terms === [] ? [$searchValue] : $terms as $term) {
            $query->orWhere('name', 'like', '%'.$this->escapeLikeWildcards($term).'%');
        }
    }

    protected function isFulltextNameMatched(string $keyword, array $terms): bool
    {
        return $this->fulltextNameMatches[$this->nameMatchScope(keyword: $keyword, terms: $terms)] ??= $this->isFulltextNameSearch(searchValue: $keyword, terms: $terms)
            && $this->nameMatchedIdQuery(keyword: $keyword, terms: $terms, isInsideWordMatch: false)->exists();
    }

    protected function nameMatchScope(string $keyword, array $terms): string
    {
        return hash('xxh128', serialize(['keyword' => $keyword, 'terms' => $terms, 'driver' => config('search.driver')]));
    }

    protected function nameMatchedIdQuery(string $keyword, array $terms, bool $isInsideWordMatch): QueryBuilder
    {
        return $this->query()
            ->select('products.id')
            ->where(fn (Builder $inner) => $this->applyNameSearch($inner, $keyword, $terms, $isInsideWordMatch))
            ->toBase();
    }

    protected function applyWholeWordNameMatch(Builder $query, string $keyword): void
    {
        if ($keyword !== '' && $this->isFulltextNameMatched(keyword: $keyword, terms: [])) {
            $query->where(fn (Builder $inner) => $this->applyNameSearch($inner, $keyword));

            return;
        }

        $this->applyNameTerms($query, $keyword);
    }

    protected function applyNameTerms(Builder $query, ?string $searchValue): void
    {
        if ($searchValue === null || $searchValue === '') {
            return;
        }

        foreach (explode(' ', $searchValue) as $term) {
            $query->where('name', 'like', "%{$term}%");
        }
    }

    protected function isFulltextNameSearch(string $searchValue, array $terms = []): bool
    {
        return $this->isFulltextSearch() && $this->nameFulltextQuery(searchValue: $searchValue, terms: $terms) !== null;
    }

    private function isFulltextSearch(): bool
    {
        return config('search.driver', 'fulltext') === 'fulltext';
    }

    private function nameFulltextQuery(string $searchValue, array $terms): ?string
    {
        $isEveryWordRequired = $terms === [];
        $words = $isEveryWordRequired ? preg_split('/\s+/u', trim($searchValue), flags: PREG_SPLIT_NO_EMPTY) : $terms;

        if ($words === [] || collect($words)->contains(fn (mixed $word): bool => ! is_string($word) || ! $this->isFulltextServableWord($word))) {
            return null;
        }

        return implode(' ', array_map(fn (string $word): string => ($isEveryWordRequired ? '+' : '').$word.'*', $words));
    }

    private function isFulltextServableWord(string $word): bool
    {
        $length = mb_strlen($word);

        if ($length < (int) config('search.fulltext_min_token_size', 3)
            || $length > (int) config('search.fulltext_max_token_size', 84)
            || preg_match(self::FULLTEXT_WORD_PATTERN, $word) !== 1) {
            return false;
        }

        $lowerWord = mb_strtolower($word);

        return ! collect((array) config('search.fulltext_stopwords', []))
            ->contains(fn (string $stopword): bool => str_starts_with($stopword, $lowerWord));
    }

    protected function applyTemporaryCloseHide(Builder $query, ?string $temporaryCloseSorting): void
    {
        if ($temporaryCloseSorting !== 'hide') {
            return;
        }

        $query->where(fn (Builder $outer) => $outer
            ->where('added_by', self::ADDED_BY_SELLER)
            ->whereHas('seller.shop', fn (Builder $shop) => $shop->where('temporary_close', 0))
            ->orWhere(fn (Builder $inner) => isInHouseShopTemporarilyClosed()
                ? $inner
                : $inner->where('added_by', self::ADDED_BY_ADMIN)));
    }

    protected function applyInStockOnly(Builder $query): void
    {
        $query->where(fn (Builder $outer) => $outer
            ->where('product_type', self::PRODUCT_TYPE_DIGITAL)
            ->orWhere(fn (Builder $inner) => $inner
                ->where('product_type', self::PRODUCT_TYPE_PHYSICAL)
                ->where('current_stock', '>', 0)));
    }

    protected function inStockSortExpression(): string
    {
        return "CASE WHEN products.product_type = 'digital' OR products.current_stock > 0 THEN 0 ELSE 1 END";
    }

    protected function normalizeSearchKeyword(string $keyword): string
    {
        return str_ireplace(self::SEARCH_NOISE_CHARACTERS, ' ', preg_replace('/\s\s+/', ' ', $keyword));
    }

    protected function applyColumnFilters(Builder $query, array $filters): void
    {
        $columns = [
            'shop_id' => 'shop_id',
            'brand_id' => 'brand_id',
            'category_id' => 'category_id',
            'sub_category_id' => 'sub_category_id',
            'sub_sub_category_id' => 'sub_sub_category_id',
            'product_type' => 'product_type',
            'status' => 'status',
            'featured_status' => 'featured_status',
            'code' => 'code',
            'is_shipping_cost_updated' => 'is_shipping_cost_updated',
            'added_by_user' => 'added_by',
            'user_id' => 'user_id',
        ];

        foreach ($columns as $key => $column) {
            if (! isset($filters[$key]) || $filters[$key] === 'all' || $filters[$key] === '') {
                continue;
            }

            is_array($filters[$key])
                ? $query->whereIn($column, $filters[$key])
                : $query->where($column, $filters[$key]);
        }

        if (isset($filters['id'])) {
            $query->whereIn('id', (array) $filters['id']);
        }

        $this->applyAttributeFilter(query: $query, filters: $filters);

        if (! empty($filters['has_reviews'])) {
            $query->whereHas('reviews');
        }

        if (! empty($filters['has_orders'])) {
            $query->whereHas('orderDetails');
        }

        if (! empty($filters['publishing_house_id'])) {
            $query->whereHas(
                'digitalProductPublishingHouse',
                fn (Builder $builder) => $builder->where('publishing_house_id', $filters['publishing_house_id']),
            );
        }

        if (! empty($filters['author_id'])) {
            $query->whereHas(
                'digitalProductAuthors',
                fn (Builder $builder) => $builder->where('author_id', $filters['author_id']),
            );
        }

        $this->applyCategoryTreeFilter($query, $filters);
    }

    private function applyCategoryTreeFilter(Builder $query, array $filters): void
    {
        $categoryIds = $this->selectedIds($filters, 'filter_category_ids');
        $subCategoryIds = $this->selectedIds($filters, 'filter_sub_category_ids');
        $subSubCategoryIds = $this->selectedIds($filters, 'filter_sub_sub_category_ids');
        $directCategoryIds = $this->selectedIds($filters, 'filter_direct_category_ids');
        $directSubCategoryIds = $this->selectedIds($filters, 'filter_direct_sub_category_ids');

        if ($categoryIds === [] && $subCategoryIds === [] && $subSubCategoryIds === [] && $directCategoryIds === [] && $directSubCategoryIds === []) {
            return;
        }

        $query->where(fn (Builder $inner) => $inner
            ->when($categoryIds !== [], fn (Builder $builder) => $builder->orWhereIn('category_id', $categoryIds))
            ->when($subCategoryIds !== [], fn (Builder $builder) => $builder->orWhereIn('sub_category_id', $subCategoryIds))
            ->when($subSubCategoryIds !== [], fn (Builder $builder) => $builder->orWhereIn('sub_sub_category_id', $subSubCategoryIds))
            ->when($directCategoryIds !== [], fn (Builder $builder) => $builder->orWhere(fn (Builder $direct) => $direct
                ->whereIn('category_id', $directCategoryIds)
                ->where(fn (Builder $unassigned) => $unassigned->whereNull('sub_category_id')->orWhereIn('sub_category_id', ['', '0']))))
            ->when($directSubCategoryIds !== [], fn (Builder $builder) => $builder->orWhere(fn (Builder $direct) => $direct
                ->whereIn('sub_category_id', $directSubCategoryIds)
                ->where(fn (Builder $unassigned) => $unassigned->whereNull('sub_sub_category_id')->orWhereIn('sub_sub_category_id', ['', '0'])))));
    }

    private function selectedIds(array $filters, string $key): array
    {
        return is_array($filters[$key] ?? null) ? array_values(array_filter($filters[$key])) : [];
    }

    private function applyStockSort(Builder $query, ?string $sortBy): void
    {
        match ($sortBy) {
            self::SORT_STOCK_ASC => $query->orderBy('current_stock'),
            self::SORT_STOCK_DESC => $query->orderByDesc('current_stock'),
            self::SORT_ORDERS_ASC => $query->orderBy('order_details_count'),
            self::SORT_ORDERS_DESC => $query->orderByDesc('order_details_count'),
            self::SORT_ID_ASC => $query->orderBy('id'),
            default => $query->orderByDesc('id'),
        };
    }

    protected function materializedModuleOrderIds(?Closure $constraint = null): Builder
    {
        $order = $this->model->orderDetails()->getRelated()->order();

        return $order->getRelated()->newQuery()
            ->selectRaw(self::MATERIALIZED_SUBQUERY_HINT.' '.$order->getQualifiedOwnerKeyName())
            ->businessModule($this->businessModule())
            ->when($constraint !== null, $constraint);
    }

    private function orderByBestSelling(Builder $query): Builder
    {
        $deliveredSales = $this->model->orderDetails()->getRelated()->newQuery()
            ->where('order_details.delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->whereIn('order_details.order_id', $this->materializedModuleOrderIds())
            ->select('order_details.product_id')
            ->selectRaw('SUM(order_details.qty) AS '.self::BEST_SELLING_QTY_ALIAS)
            ->selectRaw('SUM(order_details.price) - SUM(order_details.discount) AS '.self::BEST_SELLING_AMOUNT_ALIAS)
            ->groupBy('order_details.product_id');

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        return $query
            ->leftJoinSub($deliveredSales, self::BEST_SELLING_TABLE_ALIAS, self::BEST_SELLING_TABLE_ALIAS.'.product_id', '=', $query->qualifyColumn('id'))
            ->addSelect([
                self::BEST_SELLING_TABLE_ALIAS.'.'.self::BEST_SELLING_QTY_ALIAS,
                self::BEST_SELLING_TABLE_ALIAS.'.'.self::BEST_SELLING_AMOUNT_ALIAS,
            ])
            ->orderByDesc(self::BEST_SELLING_QTY_ALIAS)
            ->orderByDesc($query->qualifyColumn('id'));
    }

    protected function applySort(Builder $query, ?string $sortBy): void
    {
        match ($sortBy) {
            self::SORT_OLDEST => $query->orderBy('id'),
            self::SORT_BEST_SELLING => $this->orderByBestSelling($query),
            self::SORT_MOST_REVIEWED => $this->orderByCustomerReviewCount($query),
            self::SORT_PRICE_ASC => $query->orderBy('unit_price'),
            self::SORT_NAME_ASC => $query->orderBy('name'),
            self::SORT_RANDOM => $query->inRandomOrder(),
            self::SORT_MOST_FAVORITE => $query
                ->withCount(['reviews' => fn ($builder) => $builder->whereNull('delivery_man_id')])
                ->withAvg('rating as ratings_average', 'rating')
                ->orderByDesc(config('product.sort_source', 'computed') === 'denormalized' ? $this->sortColumn('reviews_count') : 'reviews_count')
                ->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
    }

    private function orderByCustomerReviewCount(Builder $query): Builder
    {
        if (config('product.sort_source', 'computed') === 'denormalized') {
            return $query->orderByDesc($this->sortColumn('reviews_count'))->orderByDesc('id');
        }

        return $query
            ->withCount(['reviews as '.self::CUSTOMER_REVIEW_COUNT_ALIAS => fn (Builder $reviews) => $this->constrainToActiveCustomerReviews($reviews)])
            ->orderByDesc(self::CUSTOMER_REVIEW_COUNT_ALIAS)
            ->orderByDesc('id');
    }

    protected function constrainToActiveCustomerReviews(Builder $reviews): Builder
    {
        return $reviews
            ->where('reviews.status', self::REVIEW_STATUS_ACTIVE)
            ->whereNull('reviews.delivery_man_id');
    }

    protected function hasColors(array $data): bool
    {
        return filter_var($data['colors_active'] ?? false, FILTER_VALIDATE_BOOLEAN) && ! empty($data['colors']);
    }

    public function sanitizeProductDescriptions(array $data): array
    {
        if (isset($data['description']) && is_array($data['description'])) {
            $data['description'] = array_map(
                fn (mixed $description): mixed => is_string($description) ? RichText::clean($description) : $description,
                $data['description'],
            );
        }

        return $data;
    }

    protected function baseLocaleValue(array $data, string $field): mixed
    {
        $index = array_search(getSystemDefaultLanguage(), $data['lang'] ?? [], true);

        return $index === false ? ($data[$field][0] ?? null) : ($data[$field][$index] ?? null);
    }

    protected function storedGallery(Model $product): array
    {
        return collect(json_decode($product->images, true) ?: [])
            ->map(static fn ($image): array => is_array($image)
                ? ['image_name' => $image['image_name'], 'storage' => $image['storage'] ?? 'public']
                : ['image_name' => $image, 'storage' => 'public'])
            ->unique('image_name')
            ->values()
            ->all();
    }

    protected function rejectImage(array $images, string $imageName): array
    {
        return array_values(array_filter(
            $images,
            static fn (array $image): bool => $image['image_name'] !== $imageName,
        ));
    }

    protected function resolveStock(array $data, array $variations): int
    {
        if (($data['product_type'] ?? null) !== self::PRODUCT_TYPE_PHYSICAL) {
            return self::DIGITAL_PRODUCT_STOCK;
        }

        return abs($variations !== [] ? $this->getTotalQuantity($variations) : (int) ($data['current_stock'] ?? 0));
    }

    protected function isPhysical(array $data): bool
    {
        return ($data['product_type'] ?? null) === self::PRODUCT_TYPE_PHYSICAL;
    }

    protected function buildCommonAttributes(
        array $data,
        array $images,
        array $variations,
        string $addedBy,
        ?int $userId,
        int|string $shopId,
        array $files,
    ): array {
        $isPhysical = $this->isPhysical($data);
        $thumbnail = $files['image'] ?? null;

        return [
            'business_module' => $this->businessModule(),
            'added_by' => $addedBy,
            'user_id' => $userId,
            'shop_id' => $shopId,
            'name' => $this->baseLocaleValue($data, 'name'),
            'code' => $data['code'],
            'slug' => $this->getSlug($data),
            'category_ids' => json_encode($this->getCategoriesArray($data)),
            'category_id' => $data['category_id'],
            'sub_category_id' => $data['sub_category_id'] ?? null,
            'sub_sub_category_id' => $data['sub_sub_category_id'] ?? null,
            'brand_id' => $isPhysical ? ($data['brand_id'] ?? null) : null,
            'unit' => $isPhysical ? ($data['unit'] ?? null) : null,
            'product_type' => $data['product_type'],
            'details' => $this->baseLocaleValue($data, 'description'),
            'colors' => json_encode($isPhysical && $this->hasColors($data) ? $data['colors'] : []),
            'choice_options' => json_encode($isPhysical ? $this->getChoiceOptions($data) : []),
            'unit_price' => currencyConverter(amount: $data['unit_price'] ?? 0),
            ...$this->buildTaxAttributes($data),
            ...$this->buildDiscountAttributes($data),
            'attributes' => json_encode($isPhysical ? ($data['choice_attributes'] ?? []) : []),
            'current_stock' => $this->resolveStock($data, $variations),
            'minimum_order_qty' => $data['minimum_order_qty'] ?? 1,
            'video_provider' => 'youtube',
            'video_url' => $data['video_url'] ?? null,
            'status' => $addedBy === self::ADDED_BY_ADMIN ? 1 : 0,
            'request_status' => $this->resolveRequestStatus($addedBy),
            'shipping_cost' => $isPhysical ? currencyConverter(amount: $data['shipping_cost'] ?? 0) : 0,
            'multiply_qty' => $isPhysical && ($data['multiply_qty'] ?? null) === 'on' ? 1 : 0,
            'images' => json_encode($images['image_names']),
            'thumbnail' => $thumbnail instanceof UploadedFile
                ? $this->upload(dir: self::THUMBNAIL_DIRECTORY, format: 'webp', image: $thumbnail)
                : ($data['existing_thumbnail'] ?? null),
            'thumbnail_storage_type' => $thumbnail instanceof UploadedFile ? $this->storageDisk() : null,
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'meta_image' => isset($files['meta_image'])
                ? $this->upload(dir: self::META_DIRECTORY, format: 'webp', image: $files['meta_image'])
                : ($data['existing_meta_image'] ?? null),
        ];
    }

    protected function buildDiscountAttributes(array $data): array
    {
        $discountType = $data['discount_type'] ?? self::DISCOUNT_TYPE_FLAT;
        $discount = $data['discount'] ?? 0;

        return [
            'discount' => $discountType === self::DISCOUNT_TYPE_FLAT ? currencyConverter(amount: $discount) : $discount,
            'discount_type' => $discountType,
        ];
    }

    protected function buildTaxAttributes(array $data, ?Model $product = null): array
    {
        $taxType = $this->postedOrStoredTax($data, $product, 'tax_type', self::TAX_TYPE_PERCENT);
        $tax = $this->postedOrStoredTax($data, $product, 'tax', 0);

        return [
            'tax' => $taxType === self::TAX_TYPE_FLAT ? currencyConverter(amount: $tax) : $tax,
            'tax_type' => $taxType,
            'tax_model' => $this->postedOrStoredTax($data, $product, 'tax_model', self::TAX_MODEL_EXCLUDE),
        ];
    }

    private function postedOrStoredTax(array $data, ?Model $product, string $column, mixed $default): mixed
    {
        foreach ([$data[$column] ?? null, $product?->{$column}] as $value) {
            if (! blank($value)) {
                return $value;
            }
        }

        return $default;
    }

    protected function resolveRequestStatus(string $addedBy): int
    {
        if ($addedBy === self::ADDED_BY_ADMIN) {
            return 1;
        }

        return getWebConfig(name: 'new_product_approval') == 1 ? 0 : 1;
    }

    protected function buildCommonUpdateAttributes(
        array $data,
        array $images,
        array $variations,
        Model $product,
        string $updateBy,
        array $files,
    ): array {
        $isPhysical = $this->isPhysical($data);

        $attributes = [
            'name' => $this->baseLocaleValue($data, 'name'),
            'code' => $data['code'],
            'product_type' => $data['product_type'],
            'category_ids' => json_encode($this->getCategoriesArray($data)),
            'category_id' => $data['category_id'],
            'sub_category_id' => $data['sub_category_id'] ?? null,
            'sub_sub_category_id' => $data['sub_sub_category_id'] ?? null,
            'brand_id' => $isPhysical ? (array_key_exists('brand_id', $data) ? $data['brand_id'] : $product['brand_id']) : null,
            'unit' => $isPhysical ? ($data['unit'] ?? null) : null,
            'details' => $this->baseLocaleValue($data, 'description'),
            'colors' => json_encode($isPhysical && $this->hasColors($data) ? $data['colors'] : []),
            'choice_options' => json_encode($isPhysical ? $this->getChoiceOptions($data) : []),
            'unit_price' => currencyConverter(amount: $data['unit_price'] ?? 0),
            ...$this->buildTaxAttributes($data, $product),
            ...$this->buildDiscountAttributes($data),
            'attributes' => json_encode($isPhysical ? ($data['choice_attributes'] ?? []) : []),
            'current_stock' => $this->resolveStock($data, $variations),
            'minimum_order_qty' => $data['minimum_order_qty'] ?? 1,
            'video_provider' => 'youtube',
            'video_url' => $data['video_url'] ?? null,
            'multiply_qty' => $isPhysical && ($data['multiply_qty'] ?? null) === 'on' ? 1 : 0,
            'images' => json_encode($images['image_names']),
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'meta_image' => isset($files['meta_image'])
                ? $this->updateFile(dir: self::META_DIRECTORY, oldImage: $product->meta_image, format: 'png', image: $files['meta_image'])
                : $product->meta_image,
        ];

        if (isset($files['image'])) {
            $attributes['thumbnail'] = $this->updateFile(dir: self::THUMBNAIL_DIRECTORY, oldImage: $product->thumbnail, format: 'webp', image: $files['image'], fileType: 'image');
            $attributes['thumbnail_storage_type'] = $this->storageDisk();
        }

        return $attributes + $this->buildShippingAttributes($data, $product, $updateBy) + $this->buildApprovalAttributes($product, $updateBy);
    }

    protected function buildShippingAttributes(array $data, Model $product, string $updateBy): array
    {
        $posted = currencyConverter(amount: $data['shipping_cost'] ?? 0);

        $needsApproval = $updateBy === self::ADDED_BY_SELLER
            && getWebConfig(name: 'product_wise_shipping_cost_approval') == 1
            && $product->shipping_cost != $posted;

        if ($needsApproval) {
            return [
                'temp_shipping_cost' => $posted,
                'is_shipping_cost_updated' => 0,
                'shipping_cost' => $product->shipping_cost,
            ];
        }

        return ['shipping_cost' => $this->isPhysical($data) ? $posted : 0];
    }

    protected function buildApprovalAttributes(Model $product, string $updateBy): array
    {
        if ($updateBy === self::ADDED_BY_SELLER && $product->request_status == 2) {
            return ['request_status' => 0];
        }

        if ($updateBy === self::ADDED_BY_ADMIN && $this->isApprovedOnAdminEdit($product)) {
            return ['request_status' => self::REQUEST_STATUS_APPROVED];
        }

        return [];
    }

    public function getSkuCombinations(array $data, ?Model $product = null, array $colorNames = []): array
    {
        $combinations = $this->generatePhysicalVariationCombination(
            $data,
            $this->getCombinations($this->getOptions($data)),
            $product,
            $colorNames,
        );

        $regenerated = collect(json_decode($data['generated_combinations'] ?? '[]', true) ?: [])
            ->filter(static fn ($item): bool => isset($item['option']))
            ->keyBy(static fn (array $item): string => strtolower($item['option']));

        return array_map(static function (array $combination) use ($regenerated): array {
            $posted = $regenerated->get(strtolower($combination['type']));

            if (! $posted) {
                return $combination;
            }

            return [
                'type' => $combination['type'],
                'price' => isset($posted['price']) ? round($posted['price']) : $combination['price'],
                'sku' => $posted['sku'] ?? $combination['sku'],
                'qty' => $posted['stock'] ?? $combination['qty'],
            ];
        }, $combinations);
    }

    public function generatePhysicalVariationCombination(
        array $data,
        array $combinations,
        ?Model $product = null,
        array $colorNames = [],
    ): array {
        $stored = collect($this->storedVariations($product))->keyBy('type');
        $skuPrefix = $this->skuPrefix($this->baseLocaleValue($data, 'name'));
        $hasColors = $this->hasColors($data);

        $generated = [];

        foreach (array_filter($combinations) as $combination) {
            $type = '';

            foreach ($combination as $index => $value) {
                if ($index > 0) {
                    $type .= '-'.str_replace(' ', '', $value);

                    continue;
                }

                $type .= $hasColors ? ($colorNames[$value] ?? $value) : str_replace(' ', '', $value);
            }

            if ($stored->has($type)) {
                $variation = $stored->get($type);
                $variation['sku'] = str_replace(' ', '', $variation['sku']);
                $generated[] = $variation;

                continue;
            }

            $generated[] = [
                'type' => $type,
                'price' => currencyConverter(amount: $data['unit_price'] ?? 0),
                'sku' => str_replace(' ', '', $skuPrefix.'-'.$type),
                'qty' => 1,
            ];
        }

        return $generated;
    }

    public function getSeoData(array $data, array $files, ?Model $product = null, ?string $action = null): array
    {
        return [
            'product_id' => $product?->id,
            'title' => $data['meta_title'] ?? $product?->meta_title,
            'description' => $data['meta_description'] ?? $product?->meta_description,
            'index' => ($data['meta_index'] ?? null) === 'index' ? '' : 'noindex',
            'no_follow' => ! empty($data['meta_no_follow']) ? 'nofollow' : '',
            'no_image_index' => ! empty($data['meta_no_image_index']) ? 'noimageindex' : '',
            'no_archive' => ! empty($data['meta_no_archive']) ? 'noarchive' : '',
            'no_snippet' => $data['meta_no_snippet'] ?? 0,
            'max_snippet' => $data['meta_max_snippet'] ?? 0,
            'max_snippet_value' => $data['meta_max_snippet_value'] ?? 0,
            'max_video_preview' => $data['meta_max_video_preview'] ?? 0,
            'max_video_preview_value' => $data['meta_max_video_preview_value'] ?? 0,
            'max_image_preview' => $data['meta_max_image_preview'] ?? 0,
            'max_image_preview_value' => $data['meta_max_image_preview_value'] ?? 0,
            'image' => $this->resolveMetaImage($files, $product, $action),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function syncSeoData(Model $product, array $data, array $files, string $action): void
    {
        $product->seoMeta()->updateOrCreate(
            ['product_id' => $product->id],
            $this->getSeoData(data: $data, files: $files, product: $product, action: $action),
        );
    }

    private function resolveMetaImage(array $files, ?Model $product, ?string $action): ?string
    {
        if (isset($files['meta_image'])) {
            return $product
                ? $this->updateFile(dir: self::META_DIRECTORY, oldImage: $product->meta_image, format: 'png', image: $files['meta_image'])
                : $this->upload(dir: self::META_DIRECTORY, format: 'webp', image: $files['meta_image']);
        }

        if (isset($files['image']) && $action === 'add') {
            return $this->upload(dir: self::META_DIRECTORY, format: 'webp', image: $files['image']);
        }

        return $product?->seoInfo?->image ?? $product?->meta_image;
    }

    protected function storedVariations(?Model $product): array
    {
        return [];
    }

    protected function skuPrefix(?string $productName): string
    {
        return implode('', array_map(
            static fn (string $word): string => substr($word, 0, 1),
            explode(' ', (string) $productName),
        ));
    }

    public function getBarcodeSheet(int $quantity, ?string $layout = null): array
    {
        $resolvedLayout = array_key_exists((string) $layout, self::BARCODE_LABELS_PER_PAGE)
            ? (string) $layout
            : self::BARCODE_LAYOUT_DEFAULT;

        $labelCount = min(max($quantity, 1), self::BARCODE_MAX_QUANTITY);

        return [
            'layout' => $resolvedLayout,
            'pages' => array_chunk(range(1, $labelCount), self::BARCODE_LABELS_PER_PAGE[$resolvedLayout]),
        ];
    }

    public function createMany(array $products, array $codes): Collection
    {
        return DB::transaction(function () use ($products, $codes): Collection {
            $this->model->newQuery()->insert($products);
            event(ProductFacetsChangedEvent::forProductRows(productRows: $products));
            $productIds = $this->query()->whereIn('code', $codes)->pluck('id')->all();
            $this->refreshDiscountedUnitPrices(productIds: $productIds);
            CacheGroupObserver::forgetGroupsOfVendors(model: Product::class, vendorIds: $this->getVendorIdsOfProducts(productIds: $productIds));

            foreach ($productIds as $productId) {
                event(new ProductPortfolioChangedEvent(productId: (int) $productId, previousValues: null));
            }

            return $this->query()->whereIn('id', $productIds)->get();
        });
    }

    public function updateRestockRequestListAndNotify(object|array $product, object|array $updatedProduct): void
    {
        $productVariation = json_decode($product->retailDetail?->variation ?? '[]', true) ?? [];
        $productUpdateVariation = json_decode($updatedProduct->retailDetail?->variation ?? '[]', true) ?? [];

        $restockedVariants = $this->getRestockedVariationTypes(previousVariations: $productVariation, updatedVariations: $productUpdateVariation);
        if ($restockedVariants !== []) {
            $this->fulfilRestockRequests(
                restockRequests: RestockProduct::with(['product'])->where('product_id', $product['id'])->whereIn('variant', $restockedVariants)->get(),
                type: 'restocked',
            );
        }

        $isSimpleProductRestocked = count($productUpdateVariation) <= 0 && $product['current_stock'] <= 0 && $updatedProduct['current_stock'] > 0;
        if ($isSimpleProductRestocked || $this->isVariationSetChanged(previousVariations: $productVariation, updatedVariations: $productUpdateVariation)) {
            $this->fulfilRestockRequests(
                restockRequests: RestockProduct::with(['product'])->where('product_id', $product['id'])->get(),
                type: 'update',
            );
        }
    }

    /** @return array<int, string> */
    private function getRestockedVariationTypes(array $previousVariations, array $updatedVariations): array
    {
        $previousQuantities = array_column($previousVariations, 'qty', 'type');
        $restockedTypes = [];

        foreach ($updatedVariations as $updatedVariation) {
            $type = $updatedVariation['type'] ?? null;
            if ($type === null || ! array_key_exists($type, $previousQuantities)) {
                continue;
            }

            if ((float) $previousQuantities[$type] <= 0 && (float) ($updatedVariation['qty'] ?? 0) > 0) {
                $restockedTypes[] = (string) $type;
            }
        }

        return array_values(array_unique($restockedTypes));
    }

    private function isVariationSetChanged(array $previousVariations, array $updatedVariations): bool
    {
        if ($previousVariations === [] && $updatedVariations === []) {
            return false;
        }

        $previousTypes = array_column($previousVariations, 'type');
        $updatedTypes = array_column($updatedVariations, 'type');

        if ($previousTypes === [] || $updatedTypes === []) {
            return true;
        }

        return array_diff($previousTypes, $updatedTypes) !== [] || array_diff($updatedTypes, $previousTypes) !== [];
    }

    private function fulfilRestockRequests(iterable $restockRequests, string $type): void
    {
        foreach ($restockRequests as $restockRequest) {
            RestockProductCustomer::where(['restock_product_id' => $restockRequest['id']])->delete();
            RestockProduct::where(['id' => $restockRequest['id']])->delete();
            $this->sendRestockProductNotification(restockRequest: $restockRequest, type: $type);
        }
    }

    public function sendRestockProductNotification(object|array $restockRequest, ?string $type = null): void
    {
        $product = $restockRequest?->product;

        event(new RestockProductNotificationEvent(data: [
            'topic' => getRestockProductFCMTopic(restockRequest: $restockRequest),
            'title' => $product?->name,
            'product_id' => $product?->id,
            'slug' => $product?->slug,
            'description' => $type === 'restocked'
                ? translate('This product has restocked')
                : translate('Your requested restock product has been updated'),
            'image' => getStorageImages(path: $product?->thumbnail_full_url ?? '', type: 'product'),
            'route' => route('product', $product?->slug),
            'type' => 'product_restock_update',
            'status' => $type === 'restocked' ? 'product_restocked' : 'product_update',
        ]));
    }

    public function activate(mixed $id, bool $status): bool
    {
        $product = $this->query()->find($id);

        if ($product === null) {
            return false;
        }

        if ($status && $product->added_by === self::ADDED_BY_SELLER && in_array($product->request_status, [0, 2])) {
            return false;
        }

        return (bool) $product->update(['status' => $status]);
    }

    public function deny(mixed $id, ?string $deniedNote = null): ?Model
    {
        $product = $this->findUnscoped($id);

        if ($product === null) {
            return null;
        }

        return DB::transaction(function () use ($product, $deniedNote): Model {
            $product->update([
                'request_status' => self::REQUEST_STATUS_DENIED,
                'status' => 0,
                'denied_note' => $deniedNote,
            ]);

            return $product;
        });
    }

    public function getRequestStatusCounts(array $filters = []): array
    {
        $query = $this->query()->forceIndex(self::PORTFOLIO_SHIPPING_INDEX);

        $this->applyOwnershipFilters($query, array_diff_key($filters, ['request_status' => null]));

        $counts = $query
            ->selectRaw('
                COUNT(*) AS all_count,
                SUM(CASE WHEN request_status = ? THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN is_shipping_cost_updated = 0 THEN 1 ELSE 0 END) AS shipping_update_count,
                SUM(CASE WHEN request_status = ? THEN 1 ELSE 0 END) AS approved_count,
                SUM(CASE WHEN request_status = ? THEN 1 ELSE 0 END) AS denied_count
            ', [self::REQUEST_STATUS_PENDING, self::REQUEST_STATUS_APPROVED, self::REQUEST_STATUS_DENIED])
            ->first();

        return [
            self::REQUEST_STATE_ALL => (int) $counts->all_count,
            self::REQUEST_STATE_NEW => (int) $counts->pending_count,
            self::REQUEST_STATE_SHIPPING_UPDATE => (int) $counts->shipping_update_count,
            self::REQUEST_STATE_APPROVED => (int) $counts->approved_count,
            self::REQUEST_STATE_DENIED => (int) $counts->denied_count,
        ];
    }

    public function getCachedPanelBadgeCounts(?int $sellerId = null): array
    {
        return AppCache::remember(
            group: CacheGroup::PANEL,
            key: self::PANEL_BADGE_COUNTS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'seller_id' => $sellerId],
            build: fn (): array => $sellerId === null
                ? $this->getRequestStatusCounts(['added_by' => self::ADDED_BY_SELLER]) + ['in_house' => $this->count(['added_by' => self::ADDED_BY_ADMIN])]
                : $this->getRequestStatusCounts(['added_by' => self::ADDED_BY_SELLER, 'seller_id' => $sellerId]),
        );
    }

    public function updateRequestStatus(mixed $id, int $requestStatus): ?Model
    {
        $product = $this->find($id);

        if ($product === null) {
            return null;
        }

        $product->update(['request_status' => $requestStatus]);

        return $product;
    }

    public function resolveShippingCostUpdate(mixed $id, bool $approved): bool
    {
        $product = $this->query()->find($id);

        if ($product === null) {
            return false;
        }

        $attributes = ['is_shipping_cost_updated' => $approved];

        if ($approved) {
            $attributes['shipping_cost'] = $product->temp_shipping_cost;
        }

        return (bool) $product->update($attributes);
    }

    public function buildStockVariations(array $data): array
    {
        $variations = [];

        foreach ($data['type'] ?? [] as $type) {
            $key = str_replace('.', '_', $type);

            $variations[] = [
                'type' => $type,
                'price' => currencyConverter(amount: abs($data['price_'.$key] ?? 0)),
                'sku' => $data['sku_'.$key] ?? null,
                'qty' => abs($data['qty_'.$key] ?? 0),
            ];
        }

        return $variations;
    }

    public function getActiveList(
        array $filters = [],
        array $excludeIds = [],
        array $relations = [],
        array $withCount = [],
        array $withSum = [],
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()->active()->with($relations)->withCount($this->withReviewCountForSort($withCount, $sortBy));

        foreach ($withSum as $sum) {
            isset($sum['whereColumn'])
                ? $query->withSum(
                    [$sum['relation'].' as '.Str::snake($sum['relation']).'_sum_'.$sum['column'] => fn ($builder) => $builder->where($sum['whereColumn'], $sum['whereValue'])],
                    $sum['column'],
                )
                : $query->withSum($sum['relation'], $sum['column']);
        }

        $this->applyOwnershipFilters($query, $filters);
        $this->applyColumnFilters($query, $filters);

        if ($excludeIds !== []) {
            $query->whereNotIn('id', $excludeIds);
        }

        $this->applySort($query, $sortBy);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function findSellerProductBy(int $sellerId, array $filters, array $relations = [], array $withCount = []): ?Model
    {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->where('added_by', self::ADDED_BY_SELLER)
            ->where('user_id', $sellerId);

        $this->applyFilters($query, $filters);

        return $query->first();
    }

    public static function activeClearanceSaleRelation(string $relationPath = self::CLEARANCE_SALE_RELATION): array
    {
        return [$relationPath => fn (Relation $relation) => $relation->active()->with(self::CLEARANCE_SALE_SETUP_RELATION)];
    }

    public function loadActiveClearanceSales(iterable $products): void
    {
        $products = (new Collection(is_array($products) ? $products : iterator_to_array($products)))
            ->filter(fn (Model $product): bool => ! $product->relationLoaded(self::CLEARANCE_SALE_RELATION));

        if ($products->isNotEmpty()) {
            $products->load(self::activeClearanceSaleRelation());
        }
    }

    public function getSellerTopSellingList(?int $sellerId, int $dataLimit = DEFAULT_DATA_LIMIT, int $page = 1, string $addedBy = self::ADDED_BY_SELLER, array $relations = []): LengthAwarePaginator
    {
        $rankedRows = collect($this->getCachedSellerTopSellingRanking(sellerId: $sellerId, addedBy: $addedBy));
        $pageRows = $rankedRows->forPage($page, $dataLimit)->map(fn (array $row): object => (object) $row)->values();

        return $this->newCappedTotalPaginator(
            items: $this->topSellingProducts(soldRows: $pageRows, relations: $relations),
            total: $rankedRows->count(),
            perPage: $dataLimit,
            page: $page,
        );
    }

    private function getCachedSellerTopSellingRanking(?int $sellerId, string $addedBy): array
    {
        return AppCache::rememberStale(
            group: CacheGroup::reportsFor(vendorId: $sellerId),
            key: self::SELLER_TOP_SELLING_RANKING_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'seller_id' => $sellerId, 'added_by' => $addedBy],
            build: fn (): array => $this->topSellingQuery(sellerId: $sellerId, addedBy: $addedBy)
                ->get()
                ->map(fn (object $row): array => (array) $row)
                ->all(),
        );
    }

    public function getSellerTopSellingRanks(?int $sellerId, int $limit, string $addedBy = self::ADDED_BY_SELLER): array
    {
        return $this->topSellingQuery(sellerId: $sellerId, addedBy: $addedBy)
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    public function getSellerMostPopularList(?int $sellerId, int $dataLimit = DEFAULT_DATA_LIMIT, int $page = 1, string $addedBy = self::ADDED_BY_SELLER, array $relations = []): LengthAwarePaginator
    {
        $reviewRows = $this->mostPopularQuery(sellerId: $sellerId, addedBy: $addedBy)->paginate(perPage: $dataLimit, page: $page);

        return $reviewRows->setCollection($this->mostPopularProducts(reviewRows: $reviewRows->getCollection(), relations: $relations));
    }

    public function getSellerMostPopularRanks(?int $sellerId, int $limit, string $addedBy = self::ADDED_BY_SELLER): array
    {
        return $this->mostPopularQuery(sellerId: $sellerId, addedBy: $addedBy)
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    public function getRankedDisplayProducts(array $rankedRows): Collection
    {
        if ($rankedRows === []) {
            return new Collection;
        }

        return $this->productsInRankOrder(
            rankedRows: collect($rankedRows)->map(fn (array $row): object => (object) $row),
            query: $this->query()
                ->withoutGlobalScope('translate')
                ->with(['translations' => fn (Relation $translations) => $translations->whereIn('locale', getDisplayTranslationLocales())]),
            attributes: array_values(array_diff(array_keys($rankedRows[0]), [self::RANK_PRODUCT_ID])),
        );
    }

    public function getCachedSellerDashboardTopProducts(int $sellerId): array
    {
        $rankedRows = AppCache::rememberStale(
            group: CacheGroup::vendorReports(vendorId: $sellerId),
            key: self::SELLER_DASHBOARD_TOP_PRODUCTS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'vendor_id' => $sellerId],
            build: fn (): array => [
                'topSell' => $this->getSellerTopSellingRanks(sellerId: $sellerId, limit: DASHBOARD_TOP_SELL_DATA_LIMIT),
                'topRatedProducts' => $this->getSellerMostPopularRanks(sellerId: $sellerId, limit: DASHBOARD_DATA_LIMIT),
            ],
        );

        return array_map(fn (array $rows): Collection => $this->getRankedDisplayProducts(rankedRows: $rows), $rankedRows);
    }

    private function topSellingQuery(?int $sellerId, string $addedBy): QueryBuilder
    {
        if ($sellerId === null) {
            return $this->everyOwnerTopSellingQuery(addedBy: $addedBy);
        }

        $orderDetail = $this->model->orderDetails()->getRelated();

        $unrefundedSoldProductIds = $orderDetail->newQuery()
            ->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->whereDoesntHave('refundStatus', fn (Builder $refund) => $refund->where('status', self::REFUND_STATUS_APPROVED))
            ->select('product_id');

        return $orderDetail->newQuery()
            ->toBase()
            ->selectRaw('product_id, SUM(qty) AS total_qty_sold, SUM(price * qty) - SUM(discount) AS totalSoldAmount')
            ->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->whereIn('product_id', $this->ownedProductIdQuery(sellerId: $sellerId, addedBy: $addedBy))
            ->whereIn('product_id', $unrefundedSoldProductIds)
            ->groupBy('product_id')
            ->orderByDesc('total_qty_sold')
            ->orderBy('product_id');
    }

    private function everyOwnerTopSellingQuery(string $addedBy): QueryBuilder
    {
        $orderDetail = $this->model->orderDetails()->getRelated();
        $lines = $orderDetail->getTable();
        $refundStatuses = $orderDetail->refundStatus()->getRelated()->getTable();

        $soldTotals = $orderDetail->newQuery()
            ->toBase()
            ->leftJoin($refundStatuses, fn (JoinClause $approvedRefund) => $approvedRefund
                ->on("{$refundStatuses}.id", '=', "{$lines}.refund_request")
                ->where("{$refundStatuses}.status", '=', self::REFUND_STATUS_APPROVED))
            ->selectRaw("{$lines}.product_id, SUM({$lines}.qty) AS total_qty_sold, SUM({$lines}.price * {$lines}.qty) - SUM({$lines}.discount) AS totalSoldAmount, SUM({$refundStatuses}.id IS NULL) AS unrefunded_line_count")
            ->where("{$lines}.delivery_status", self::DELIVERY_STATUS_DELIVERED)
            ->groupBy("{$lines}.product_id");

        return DB::query()
            ->fromSub($soldTotals, 'sold_totals')
            ->select(['product_id', 'total_qty_sold', 'totalSoldAmount'])
            ->where('unrefunded_line_count', '>', 0)
            ->whereIn('product_id', $this->ownedProductIdQuery(sellerId: null, addedBy: $addedBy))
            ->orderByDesc('total_qty_sold')
            ->orderBy('product_id');
    }

    private function topSellingProducts(SupportCollection $soldRows, array $relations): Collection
    {
        return $this->productsInRankOrder(
            rankedRows: $soldRows,
            query: $this->query()->with(['rating', ...$relations])->withCount('reviews'),
            attributes: ['total_qty_sold', 'totalSoldAmount'],
        );
    }

    private function mostPopularQuery(?int $sellerId, string $addedBy): QueryBuilder
    {
        return $this->model->reviews()->getRelated()->newQuery()
            ->toBase()
            ->selectRaw('product_id, COUNT(*) AS reviews_count, AVG(rating) AS ratings_average')
            ->whereNull('delivery_man_id')
            ->whereIn('product_id', $this->ownedProductIdQuery(sellerId: $sellerId, addedBy: $addedBy))
            ->groupBy('product_id')
            ->orderByDesc('reviews_count')
            ->orderBy('product_id');
    }

    private function mostPopularProducts(SupportCollection $reviewRows, array $relations): Collection
    {
        return $this->productsInRankOrder(
            rankedRows: $reviewRows,
            query: $this->query()->with([
                'rating',
                'tags',
                ...self::activeClearanceSaleRelation(),
                ...$relations,
            ]),
            attributes: ['reviews_count', 'ratings_average'],
        );
    }

    private function ownedProductIdQuery(?int $sellerId, string $addedBy): Builder
    {
        $query = $this->query()->select('id');

        $this->applyOwnershipFilters($query, $this->getAuthorFilters(addedBy: $addedBy, sellerId: $sellerId));

        return $query;
    }

    private function productsInRankOrder(SupportCollection $rankedRows, Builder $query, array $attributes): Collection
    {
        $products = $rankedRows->isEmpty()
            ? new Collection
            : $query->whereIn('id', $rankedRows->pluck('product_id')->all())->get()->keyBy('id');

        return new Collection($rankedRows
            ->filter(fn (object $row): bool => $products->has($row->product_id))
            ->map(function (object $row) use ($products, $attributes): Model {
                $product = $products->get($row->product_id);

                foreach ($attributes as $attribute) {
                    $product->setAttribute($attribute, $row->{$attribute});
                }

                return $product;
            })
            ->values()
            ->all());
    }

    private function getAuthorFilters(string $addedBy, ?int $sellerId): array
    {
        return [
            'added_by' => $addedBy,
            'request_status' => $addedBy === self::ADDED_BY_IN_HOUSE ? null : self::REQUEST_STATUS_APPROVED,
            'seller_id' => $sellerId,
        ];
    }

    public function getPosDiscountAmount(object|array $product, int|float $price): mixed
    {
        return $product['discount_type'] == self::DISCOUNT_TYPE_PERCENT
            ? ($price / 100) * $product['discount']
            : $product['discount'];
    }

    public function hasDigitalProduct(array $productIds): bool
    {
        return $productIds !== [] && $this->query()
            ->whereIn('id', $productIds)
            ->where('product_type', self::PRODUCT_TYPE_DIGITAL)
            ->exists();
    }

    public function getBrandIds(array $productIds): array
    {
        return $this->query()
            ->whereIn('id', $productIds)
            ->pluck('brand_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function storeImage(UploadedFile $image, string $type): string
    {
        $directory = $type === self::IMAGE_TYPE_PRODUCT ? self::IMAGE_DIRECTORY : self::IMAGE_DIRECTORY.$type.'/';

        return $this->upload(dir: $directory, format: 'webp', image: $image);
    }

    public function applyOwnerFlags(iterable $products, array $wishlistProductIds = [], array $compareProductIds = []): void
    {
        foreach ($products as $product) {
            $product->setAttribute('wish_list_count', in_array($product->id, $wishlistProductIds) ? 1 : 0);
            $product->setAttribute('is_in_compare_list', in_array($product->id, $compareProductIds) ? 1 : 0);
        }
    }

    private function withReviewCountForSort(array $withCount, ?string $sortBy): array
    {
        if ($sortBy !== self::SORT_MOST_REVIEWED || in_array('reviews', $withCount, true) || array_key_exists('reviews', $withCount)) {
            return $withCount;
        }

        return [...$withCount, 'reviews'];
    }

    protected function assistantUnitPrice(Model $product): float
    {
        return (float) ($product->unit_price ?? 0);
    }

    private function assistantListingQuery(): Builder
    {
        return $this->query()
            ->active()
            ->with(['rating', 'tags'])
            ->withCount(['orderDetails', 'reviews'])
            ->withAvg('reviews', 'rating');
    }

    private function assistantCategoryClause(Builder $query, int $categoryId): Builder
    {
        return $query->where(function (Builder $inner) use ($categoryId) {
            $inner->where('category_id', $categoryId)
                ->orWhere('sub_category_id', $categoryId)
                ->orWhere('sub_sub_category_id', $categoryId);
        });
    }

    public function getAssistantKeywordMatches(
        string $keyword,
        ?int $categoryId,
        int $limit,
        array $authorProductIds = [],
        array $publishingHouseProductIds = [],
    ): array {
        return $this->assistantListingQuery()
            ->where(function (Builder $q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhereHas('tags', fn (Builder $t) => $t->where('tag', 'like', "%{$keyword}%"));
            })
            ->when($categoryId !== null, fn (Builder $q) => $this->assistantCategoryClause($q, $categoryId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function getAssistantLocaleMatches(string $keyword, ?int $categoryId, string $locale, int $limit): array
    {
        $productIds = Translation::where('translationable_type', $this->model::class)
            ->where('locale', $locale)
            ->where('key', 'name')
            ->where('value', 'like', "%{$keyword}%")
            ->pluck('translationable_id')
            ->unique()
            ->values()
            ->all();

        if ($productIds === []) {
            $productIds = $this->assistantLocaleTokenMatchIds($keyword, $locale, $limit);
        }

        if ($productIds === []) {
            return [];
        }

        $products = $this->query()
            ->active()
            ->with(['rating'])
            ->whereIn('id', $productIds)
            ->when($categoryId !== null, fn (Builder $q) => $this->assistantCategoryClause($q, $categoryId))
            ->get()
            ->all();

        $rank = array_flip(array_values($productIds));
        usort($products, fn ($a, $b) => ($rank[$a->id] ?? PHP_INT_MAX) <=> ($rank[$b->id] ?? PHP_INT_MAX));

        return array_slice($products, 0, $limit);
    }

    private function assistantLocaleTokenMatchIds(string $keyword, string $locale, int $limit): array
    {
        $tokens = $this->assistantSignificantTokens($keyword);
        if ($tokens === []) {
            return [];
        }

        $scores = [];
        foreach ($tokens as $token) {
            $ids = Translation::where('translationable_type', $this->model::class)
                ->where('locale', $locale)
                ->where('key', 'name')
                ->where('value', 'like', "%{$token}%")
                ->limit($limit * 4)
                ->pluck('translationable_id');

            foreach ($ids as $id) {
                $scores[$id] = ($scores[$id] ?? 0) + 1;
            }
        }

        arsort($scores);

        return array_keys($scores);
    }

    public function getAssistantFilteredList(string $keyword, ?int $categoryId, ?int $brandId, ?int $sellerId, int $limit): array
    {
        return $this->assistantListingQuery()
            ->when($keyword !== '', fn (Builder $q) => $q->where(function (Builder $inner) use ($keyword) {
                $inner->where('name', 'like', "%{$keyword}%")
                    ->orWhereHas('tags', fn (Builder $t) => $t->where('tag', 'like', "%{$keyword}%"));
            }))
            ->when($categoryId !== null, fn (Builder $q) => $this->assistantCategoryClause($q, $categoryId))
            ->when($brandId !== null, fn (Builder $q) => $q->where('brand_id', $brandId))
            ->when($sellerId !== null, fn (Builder $q) => $q->where('added_by', self::ADDED_BY_SELLER)->where('user_id', $sellerId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function getAssistantPopularList(int $limit): array
    {
        return $this->assistantListingQuery()
            ->orderByDesc('order_details_count')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function getAssistantPriceSortedList(string $direction, int $limit): array
    {
        return $this->assistantListingQuery()
            ->orderBy('unit_price', $direction === 'price_high' ? 'desc' : 'asc')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function getAssistantCategoryList(int $categoryId, int $limit): array
    {
        $query = $this->assistantListingQuery();
        $this->assistantCategoryClause($query, $categoryId);

        return $query->orderByDesc('id')->limit($limit)->get()->all();
    }

    public function getAssistantBrandList(int $brandId, int $limit): array
    {
        return $this->query()
            ->active()
            ->with(['rating'])
            ->where('brand_id', $brandId)
            ->limit($limit)
            ->get()
            ->all();
    }

    public function getAssistantSuggestions(
        string $query,
        ?int $categoryId,
        ?int $brandId,
        ?int $sellerId,
        int $limit,
        ?float $maxPriceUsd,
        ?bool $hasVariation,
        ?string $sort,
        array $authorProductIds = [],
        array $publishingHouseProductIds = [],
    ): array {
        $query = $this->normalizeAssistantQuery($query);
        $priceSort = in_array($sort, ['price_high', 'price_low'], true) ? $sort : null;
        $locale = app()->getLocale();

        if ($query === '' && $categoryId === null && $brandId === null && $sellerId === null) {
            $products = $priceSort !== null
                ? $this->getAssistantPriceSortedList(direction: $priceSort, limit: min($limit * 3, 30))
                : $this->getAssistantPopularList(limit: min($limit * 3, 30));

            return $this->finalizeAssistantList($products, $maxPriceUsd, $hasVariation, $priceSort, rerankByPopularity: $priceSort === null, limit: $limit);
        }

        if ($brandId !== null || $sellerId !== null) {
            $products = $this->getAssistantFilteredList(
                keyword: $query,
                categoryId: $categoryId,
                brandId: $brandId,
                sellerId: $sellerId,
                limit: min($limit * 3, 30),
            );

            return $this->finalizeAssistantList($products, $maxPriceUsd, $hasVariation, $priceSort, rerankByPopularity: $priceSort === null, limit: $limit);
        }

        $rerank = $sort === 'popularity';
        $fetchLimit = ($maxPriceUsd !== null || $hasVariation !== null || $rerank || $priceSort !== null) ? min($limit * 3, 30) : $limit;

        $products = [];
        $baseLocale = config('app.fallback_locale', 'en');
        if ($query !== '' && $locale !== $baseLocale) {
            $products = $this->getAssistantLocaleMatches(keyword: $query, categoryId: $categoryId, locale: $locale, limit: $fetchLimit);

            if ($products === [] && $categoryId) {
                $products = $this->getAssistantLocaleMatches(keyword: $query, categoryId: null, locale: $locale, limit: $fetchLimit);
            }
        }

        if ($products === [] && $query !== '') {
            $products = $this->getAssistantKeywordMatches(
                keyword: $query,
                categoryId: $categoryId,
                limit: $fetchLimit,
                authorProductIds: $authorProductIds,
                publishingHouseProductIds: $publishingHouseProductIds,
            );
        }

        if ($products === [] && $query !== '' && $categoryId) {
            $products = $this->getAssistantKeywordMatches(
                keyword: $query,
                categoryId: null,
                limit: $fetchLimit,
                authorProductIds: $authorProductIds,
                publishingHouseProductIds: $publishingHouseProductIds,
            );
        }

        if ($products === [] && $query !== '') {
            $products = $this->assistantTranslatedMatches(keyword: $query, categoryId: $categoryId, limit: $fetchLimit);
        }

        if ($products === [] && $query !== '' && $categoryId) {
            $products = $this->assistantTranslatedMatches(keyword: $query, categoryId: null, limit: $fetchLimit);
        }

        if ($products === [] && $query !== '') {
            $products = $this->assistantTokenizedSearch(keyword: $query, categoryId: $categoryId, limit: $fetchLimit);
        }

        if ($products === [] && $categoryId) {
            $products = $this->getAssistantCategoryList(categoryId: $categoryId, limit: $fetchLimit);
        }

        return $this->finalizeAssistantList($products, $maxPriceUsd, $hasVariation, $priceSort, rerankByPopularity: $rerank, limit: $limit);
    }

    private function assistantTranslatedMatches(string $keyword, ?int $categoryId, int $limit): array
    {
        $productIds = $this->translatedIds(searchValue: $keyword);
        if ($productIds === []) {
            return [];
        }

        return $this->query()
            ->active()
            ->with(['rating'])
            ->whereIn('id', $productIds)
            ->when($categoryId !== null, fn (Builder $q) => $this->assistantCategoryClause($q, $categoryId))
            ->limit($limit)
            ->get()
            ->all();
    }

    private function assistantTokenizedSearch(string $keyword, ?int $categoryId, int $limit): array
    {
        $tokens = $this->assistantSignificantTokens($keyword);
        if ($tokens === []) {
            return [];
        }

        $scored = [];
        foreach ($tokens as $token) {
            foreach ($this->getAssistantKeywordMatches(keyword: $token, categoryId: $categoryId, limit: $limit * 2) as $product) {
                $id = $product->id;
                if (! isset($scored[$id])) {
                    $scored[$id] = ['product' => $product, 'score' => 0];
                }
                $scored[$id]['score']++;
            }
        }

        if ($scored === [] && $categoryId) {
            return $this->assistantTokenizedSearch(keyword: $keyword, categoryId: null, limit: $limit);
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(fn ($entry) => $entry['product'], array_slice($scored, 0, $limit));
    }

    private function assistantSignificantTokens(string $keyword): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', strtolower($keyword), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $kept = array_filter(
            $tokens,
            fn ($token) => mb_strlen($token) >= 2 && ! in_array($token, self::ASSISTANT_STOP_WORDS, true),
        );

        return array_values(array_unique($kept));
    }

    private function normalizeAssistantQuery(string $query): string
    {
        $query = trim($query);
        if ($query === '') {
            return '';
        }

        $tokens = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = array_filter(
            $tokens,
            fn ($token) => ! in_array(strtolower($token), self::ASSISTANT_GENERIC_QUERY_TERMS, true),
        );

        return trim(implode(' ', $kept));
    }

    protected function finalizeAssistantList(array $products, ?float $maxPriceUsd, ?bool $hasVariation, ?string $priceSort, bool $rerankByPopularity, int $limit): array
    {
        $products = $this->applyAssistantPostFilters($products, $maxPriceUsd, $hasVariation);

        if ($priceSort !== null) {
            $products = $this->sortAssistantByPrice($products, $priceSort);
        } elseif ($rerankByPopularity) {
            $products = $this->sortAssistantByPopularity($products);
        }

        return array_slice($products, 0, $limit);
    }

    private function applyAssistantPostFilters(array $products, ?float $maxPriceUsd, ?bool $hasVariation): array
    {
        if ($maxPriceUsd !== null) {
            $products = array_values(array_filter($products, function (Model $product) use ($maxPriceUsd) {
                $unitPrice = $this->assistantUnitPrice($product);
                $effective = max(0.0, $unitPrice - Helpers::getProductDiscount(product: $product, price: $unitPrice));

                return $effective <= $maxPriceUsd;
            }));
        }

        if ($hasVariation !== null) {
            $this->loadDigitalVariationsIfNeeded($products);
            $products = array_values(array_filter($products, fn (Model $product) => $this->assistantProductHasVariation($product) === $hasVariation));
        }

        return $products;
    }

    private function loadDigitalVariationsIfNeeded(array $products): void
    {
        $needsDigital = array_values(array_filter(
            $products,
            fn (Model $product) => ($product->product_type ?? self::PRODUCT_TYPE_PHYSICAL) === self::PRODUCT_TYPE_DIGITAL
                && ! $product->relationLoaded('digitalVariation'),
        ));

        if ($needsDigital !== []) {
            (new Collection($needsDigital))->load('digitalVariation');
        }
    }

    private function assistantProductHasVariation(Model $product): bool
    {
        if (($product->product_type ?? self::PRODUCT_TYPE_PHYSICAL) === self::PRODUCT_TYPE_DIGITAL) {
            return $product->digitalVariation->isNotEmpty();
        }

        $choiceOptions = json_decode((string) ($product->choice_options ?? '[]'), true) ?: [];
        $variation = json_decode((string) ($product->retailDetail?->variation ?? '[]'), true) ?: [];

        return $choiceOptions !== [] || $variation !== [];
    }

    private function sortAssistantByPrice(array $products, string $direction): array
    {
        usort($products, function (Model $a, Model $b) use ($direction) {
            $priceA = $this->assistantUnitPrice($a);
            $priceB = $this->assistantUnitPrice($b);

            return $direction === 'price_high' ? $priceB <=> $priceA : $priceA <=> $priceB;
        });

        return $products;
    }

    private function sortAssistantByPopularity(array $products): array
    {
        $scored = [];
        foreach ($products as $index => $product) {
            $scored[] = ['product' => $product, 'index' => $index, 'score' => $this->assistantPopularityScore($product)];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['index'] <=> $b['index']);

        return array_map(fn ($entry) => $entry['product'], $scored);
    }

    private function assistantPopularityScore(Model $product): float
    {
        $ratings = collect($product->rating ?? []);
        $avgRating = $product->reviews_avg_rating ?? ($ratings->isNotEmpty() ? (float) $ratings->avg('rating') : 0.0);
        $reviews = $product->reviews_count ?? $ratings->count();
        $orders = $product->order_details_count ?? 0;

        return ((float) $avgRating * 1000) + min((int) $reviews, 999) + (min((int) $orders, 999) / 1000);
    }

    public function getAssistantSimilarList(int $productId, int $limit): array
    {
        $product = $this->query()->active()->with(['rating', 'digitalVariation'])->where('id', $productId)->first();

        if ($product === null) {
            return [];
        }

        $collected = [];
        $seen = [$productId => true];

        $push = function (array $candidates) use (&$collected, &$seen): void {
            foreach ($candidates as $candidate) {
                $id = $candidate->id ?? null;
                if ($id === null || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $collected[] = $candidate;
            }
        };

        foreach ([$product->category_id, $product->sub_category_id, $product->sub_sub_category_id] as $categoryId) {
            if (count($collected) >= $limit) {
                break;
            }
            if ($categoryId) {
                $push($this->getAssistantCategoryList(categoryId: (int) $categoryId, limit: $limit * 3));
            }
        }

        if (count($collected) < $limit && ! empty($product->brand_id)) {
            $push($this->getAssistantBrandList(brandId: (int) $product->brand_id, limit: $limit * 2));
        }

        if (count($collected) < $limit) {
            $push($this->assistantTokenizedSearch(keyword: (string) $product->name, categoryId: null, limit: $limit * 2));
        }

        return array_slice($collected, 0, $limit);
    }
}
