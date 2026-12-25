<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Events\DigitalProductFileReleasedEvent;
use App\Exceptions\DigitalFileNotStoredException;
use App\Library\CappedTotalPaginator;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Services\Cache\AppCache;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Utils\ClearanceSaleVisibility;
use App\Utils\Convert;
use App\Utils\DigitalFileStorage;
use App\Utils\FileExistenceCache;
use App\Utils\FileManagerLogic;
use App\Utils\RichText;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Modules\TaxModule\app\Traits\VatTaxManagement;
use Rap2hpoutre\FastExcel\FastExcel;

class ProductRetailService extends ProductService
{
    use VatTaxManagement;

    public const CATEGORY_ALL = 'all';

    public const DIGITAL_STOCK_DISPLAY = 999;

    public const FILTER_CATEGORY_IDS_JSON = 'category_ids_json';

    public const LIST_BRAND = 'brand';

    public const LIST_CATEGORY = 'category';

    public const LIST_FEATURED = 'featured';

    public const LIST_LATEST = 'latest';

    public const LIST_BEST_SELLING = 'best-selling';

    public const LIST_TOP_RATED = 'top-rated';

    public const LIST_MOST_FAVORITE = 'most-favorite';

    public const LIST_SEARCH = 'search';

    public const LIST_PUBLISHING_HOUSE = 'publishing_house';

    public const OFFER_DISCOUNTED = 'discounted';

    public const OFFER_CLEARANCE_SALE = 'clearance_sale';

    public const OFFER_FEATURED_DEAL = 'featured_deal';

    public const OFFER_FLASH_DEALS = 'flash-deals';

    public const SORT_PRICE_LOW_HIGH = 'low-high';

    public const SORT_PRICE_HIGH_LOW = 'high-low';

    public const SORT_NAME_A_TO_Z = 'a-z';

    public const SORT_NAME_Z_TO_A = 'z-a';

    public const SORT_RATING_LOW_HIGH = 'rating-low-high';

    public const SORT_RATING_HIGH_LOW = 'rating-high-low';

    public const BUILDER_SORT_PRICE_LOW_HIGH = 'low_to_high';

    public const BUILDER_SORT_PRICE_HIGH_LOW = 'high_to_low';

    public const BUILDER_SORT_NAME_A_TO_Z = 'a_to_z';

    public const BUILDER_SORT_NAME_Z_TO_A = 'z_to_a';

    public const BUILDER_SORT_RATING = 'rating';

    public const BUILDER_SORT_NEWEST = 'newest';

    public const BUILDER_SORT_RANDOM = 'random';

    public const STOREFRONT_OFFER_TYPES = [
        self::OFFER_DISCOUNTED,
        self::OFFER_CLEARANCE_SALE,
        self::OFFER_FEATURED_DEAL,
        self::OFFER_FLASH_DEALS,
    ];

    public const STOREFRONT_SORTS = [
        self::SORT_LATEST,
        self::SORT_PRICE_LOW_HIGH,
        self::SORT_PRICE_HIGH_LOW,
        self::SORT_NAME_A_TO_Z,
        self::SORT_NAME_Z_TO_A,
        self::SORT_RATING_LOW_HIGH,
        self::SORT_RATING_HIGH_LOW,
    ];

    private const RANKED_LISTS = [
        self::LIST_TOP_RATED,
        self::LIST_BEST_SELLING,
        self::LIST_MOST_FAVORITE,
    ];

    public const FILTER_DATA_FROM = 'data_from';

    public const FILTER_OFFER_TYPE = 'offer_type';

    public const FILTER_BRAND_ID = 'brand_id';

    public const FILTER_BRAND_IDS = 'brand_ids';

    public const FILTER_CATEGORY_ID = 'category_id';

    public const FILTER_SUB_CATEGORY_ID = 'sub_category_id';

    public const FILTER_SUB_SUB_CATEGORY_ID = 'sub_sub_category_id';

    public const FILTER_CATEGORY_IDS = 'category_ids';

    public const FILTER_SUB_CATEGORY_IDS = 'sub_category_ids';

    public const FILTER_SUB_SUB_CATEGORY_IDS = 'sub_sub_category_ids';

    public const FILTER_SEARCH_CATEGORY_VALUE = 'search_category_value';

    public const FILTER_PRODUCT_TYPE = 'product_type';

    public const FILTER_PUBLISHING_HOUSE_ID = 'publishing_house_id';

    public const FILTER_PUBLISHING_HOUSE_IDS = 'publishing_house_ids';

    public const FILTER_AUTHOR_ID = 'author_id';

    public const FILTER_AUTHOR_IDS = 'author_ids';

    public const FILTER_COLOR_IDS = 'color_ids';

    public const FILTER_MIN_PRICE = 'min_price';

    public const FILTER_MAX_PRICE = 'max_price';

    public const FILTER_RATING = 'rating';

    public const FILTER_RATINGS = 'ratings';

    public const FILTER_NAME = 'name';

    public const FILTER_PRODUCT_NAME = 'product_name';

    public const FILTER_SEARCH = 'search';

    public const FILTER_FLASH_DEALS_ID = 'flash_deals_id';

    public const FILTER_CLEARANCE_PRODUCT_IDS = 'clearance_product_ids';

    public const FILTER_FLASH_DEAL_PRODUCT_IDS = 'flash_deal_product_ids';

    public const FILTER_FEATURED_DEAL_PRODUCT_IDS = 'featured_deal_product_ids';

    public const FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS = 'attached_publisher_product_ids';

    public const FILTER_ATTACHED_AUTHOR_PRODUCT_IDS = 'attached_author_product_ids';

    public const FILTER_SELECTED_PUBLISHER_PRODUCT_IDS = 'selected_publisher_product_ids';

    public const FILTER_SELECTED_AUTHOR_PRODUCT_IDS = 'selected_author_product_ids';

    public const FILTER_KEYWORD_AUTHOR_PRODUCT_IDS = 'keyword_author_product_ids';

    public const FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS = 'keyword_publisher_product_ids';

    public const FILTER_TREE_CATEGORY_IDS = 'tree_category_ids';

    public const FILTER_TREE_SUB_CATEGORY_IDS = 'tree_sub_category_ids';

    public const FILTER_TREE_SUB_SUB_CATEGORY_IDS = 'tree_sub_sub_category_ids';

    /** @var array<int, string> */
    public const STOREFRONT_FILTER_KEYS = [
        self::FILTER_DATA_FROM,
        self::FILTER_OFFER_TYPE,
        self::FILTER_BRAND_ID,
        self::FILTER_BRAND_IDS,
        self::FILTER_CATEGORY_ID,
        self::FILTER_SUB_CATEGORY_ID,
        self::FILTER_SUB_SUB_CATEGORY_ID,
        self::FILTER_CATEGORY_IDS,
        self::FILTER_SUB_CATEGORY_IDS,
        self::FILTER_SUB_SUB_CATEGORY_IDS,
        self::FILTER_SEARCH_CATEGORY_VALUE,
        self::FILTER_PRODUCT_TYPE,
        self::FILTER_PUBLISHING_HOUSE_ID,
        self::FILTER_PUBLISHING_HOUSE_IDS,
        self::FILTER_AUTHOR_ID,
        self::FILTER_AUTHOR_IDS,
        self::FILTER_COLOR_IDS,
        self::FILTER_MIN_PRICE,
        self::FILTER_MAX_PRICE,
        self::FILTER_RATING,
        self::FILTER_RATINGS,
        self::FILTER_NAME,
        self::FILTER_PRODUCT_NAME,
        self::FILTER_SEARCH,
        self::FILTER_FLASH_DEALS_ID,
    ];

    private const FEATURED_PRIORITY_SETTING = 'featured_product_priority';

    private const TOP_RATED_PRIORITY_SETTING = 'top_rated_product_list_priority';

    private const BEST_SELLING_PRIORITY_SETTING = 'best_selling_product_list_priority';

    private const FEATURED_DEAL_PRIORITY_SETTING = 'feature_deal_priority';

    private const FLASH_DEAL_PRIORITY_SETTING = 'flash_deal_priority';

    private const CLEARANCE_PRIORITY_SETTING = 'stock_clearance_product_list_priority';

    private const CLEARANCE_VENDOR_PRIORITY_SETTING = 'stock_clearance_vendor_priority';

    private const VENDOR_LIST_PRIORITY_SETTING = 'vendor_product_list_priority';

    private const SEARCH_PRIORITY_SETTING = 'searched_product_list_priority';

    private const CATEGORY_PRIORITY_SETTING = 'category_wise_product_list_priority';

    public const PREVIEW_DIRECTORY = 'product/preview/';

    public const DIGITAL_DIRECTORY = 'product/digital-product/';

    private const IMPORT_COLUMNS = [
        'name', 'category_id', 'sub_category_id', 'sub_sub_category_id', 'brand_id', 'unit',
        'minimum_order_qty', 'status', 'refundable', 'youtube_video_url', 'unit_price', 'tax_ids',
        'discount', 'discount_type', 'current_stock', 'details', 'thumbnail',
    ];

    private const IMPORT_THUMBNAIL_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

    private const IMPORT_OPTIONAL_COLUMNS = [
        'sub_category_id', 'sub_sub_category_id', 'brand_id', 'youtube_video_url', 'details', 'thumbnail',
    ];

    public const PRIORITY_SORTS = [
        'flash_deal_priority',
        'feature_deal_priority',
        'stock_clearance_product_list_priority',
        'featured_product_priority',
        'top_rated_product_list_priority',
        'best_selling_product_list_priority',
        'new_arrival_product_list_priority',
    ];

    public const SECTION_LATEST = 'latest';

    public const SECTION_NEW_ARRIVAL = 'new-arrival';

    public const SECTION_FEATURED = 'featured';

    public const SECTION_TOP_RATED = 'top-rated';

    public const SECTION_BEST_SELLING = 'best-selling';

    public const SECTION_DISCOUNTED = 'discounted';

    public const SECTION_JUST_FOR_YOU = 'just-for-you';

    public const SECTION_MOST_SEARCHED = 'most-searched';

    public const SECTION_SHOP_AGAIN = 'shop-again';

    public const SECTION_RELATED = 'related';

    public const SECTION_SEARCH = 'search';

    public const SECTION_FILTER = 'filter';

    public const SECTION_CATEGORY = 'category';

    public const SECTION_BRAND = 'brand';

    public const SECTION_SHOP = 'shop';

    public const SECTION_SHOP_BEST_SELLING = 'shop-best-selling';

    public const SECTION_SHOP_FEATURED = 'shop-featured';

    public const SECTION_SHOP_RECOMMENDED = 'shop-recommended';

    public const SECTION_CLEARANCE = 'clearance';

    public const SECTION_FEATURED_DEAL = 'featured-deal';

    private const FEATURED_DEAL_LIST_CACHE_KEY = 'products.featured-deal-list';

    public const FILTER_RATING_BAND = 'rating_band';

    private const PRIORITY_HIDE = 'hide';

    private const PRIORITY_DESC = 'desc';

    private const TRANSLATED_NAME_KEY = 'name';

    private const MINIMUM_RATING_POINTS = ['4', '3.5', '3', '2'];

    private const PRIORITY_COUNTED_RELATIONS = ['orderDetails', 'reviews', 'wishList'];

    private const FLASH_DEAL_COUNTED_RELATIONS = ['orderDetails', 'reviews'];

    private const REVIEW_AVERAGE_ALIAS = 'reviews_avg_rating';

    private const CLEARANCE_SHOP_ALIAS = 'priority_clearance_shop_id';

    private const CLEARANCE_SHOP_ALIAS_RELATION = 'clearanceSale as '.self::CLEARANCE_SHOP_ALIAS;

    private const CLEARANCE_END_DATE_ALIAS = 'priority_clearance_end_date';

    private const CLEARANCE_END_DATE_ALIAS_RELATION = 'clearanceSale as '.self::CLEARANCE_END_DATE_ALIAS;

    private const STOREFRONT_RATING_COUNTS_CACHE_KEY = 'products.storefront-rating-counts';

    private const STOREFRONT_RATING_COUNTS_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::PROMOTIONS, CacheGroup::SETTINGS];

    private const RATING_BUCKET_EXPRESSION = 'CASE
        WHEN :rating > 0 AND :rating < 2 THEN 1
        WHEN :rating >= 2 AND :rating < 3 THEN 2
        WHEN :rating >= 3 AND :rating < 4 THEN 3
        WHEN :rating >= 4 AND :rating < 5 THEN 4
        WHEN :rating = 5 THEN 5
    END';

    private const RATING_BUCKETS = [1, 2, 3, 4, 5];

    public const FILTER_ADDED_BY = 'added_by';

    public const FILTER_SELLER_ID = 'seller_id';

    public const FILTER_PRODUCT_IDS = 'product_ids';

    public const FILTER_EXACT_CATEGORY_IDS = 'exact_category_ids';

    public const FILTER_PREFERRED_CATEGORY_IDS = 'preferred_category_ids';

    public const FILTER_SEARCH_PRODUCT_IDS = 'search_product_ids';

    public const FILTER_SEARCH_TRANSLATED_ONLY = 'search_translated_only';

    public const FILTER_SORT_BY = 'sort_by';

    public const FILTER_PRICE_MIN = 'price_min';

    public const FILTER_PRICE_MAX = 'price_max';

    public const FILTER_PRODUCT_TYPES = 'product_types';

    public const FILTER_STATUS = 'status';

    public const FILTER_STATUSES = 'statuses';

    public const FILTER_REQUEST_STATUS = 'request_status';

    public const FILTER_START_DATE = 'start_date';

    public const FILTER_END_DATE = 'end_date';

    public const FILTER_CURRENCY_CODE = 'currency_code';

    public const FILTER_CATALOGUE_SORT = 'filter_sort_by';

    public const SHOP_AGAIN_LIMIT = 12;

    public const RELATED_LIMIT = 10;

    private const NEW_ARRIVAL_PRIORITY_SETTING = 'new_arrival_product_list_priority';

    private const CATALOGUE_DATE_FORMAT = 'm/d/Y h:i:s A';

    public const SECTION_CANDIDATE_POOL_SIZE = 60;

    public const FILTER_POSITIVE_DISCOUNT = 'positive_discount';

    private const RANDOM_PRODUCT_ID_PIVOT_SQL = '(select floor(bounds.first_id + rand() * (bounds.last_id - bounds.first_id + 1)) from (select min(id) as first_id, max(id) as last_id from products) as bounds)';

    private const SECTION_IDS_CACHE_KEY = 'products.section-ids';

    private const PRIORITY_SECTION_IDS_CACHE_KEY = 'products.priority-section-ids';

    private const DISCOUNTED_CANDIDATE_IDS_CACHE_KEY = 'products.discounted-candidate-ids';

    private const DISCOUNTED_COUNT_CACHE_KEY = 'products.discounted-count';

    private const FLASH_DEAL_PAGE_IDS_CACHE_KEY = 'products.flash-deal-page-ids';

    private const SECTION_TOTAL_CACHE_KEY = 'products.section-total';

    private const SECTION_TOTAL_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::PROMOTIONS, CacheGroup::SETTINGS];

    private const ORDER_DETAILS_RELATION = 'orderDetails';

    private const REVIEWS_RELATION = 'reviews';

    private const FIRST_MATCH_SEMIJOIN_HINT = '/*+ SEMIJOIN(FIRSTMATCH) */';

    private const WISHLIST_RELATION = 'wishList';

    private const WISHLIST_COUNT_COLUMN = 'wishlist_count';

    private const WISHLIST_COUNT_ATTRIBUTE = 'wish_list_count';

    private const FEATURED_COLUMN = 'featured';

    private const SEARCH_RANKING_CACHE_KEY = 'products.search-ranking';

    private const BOUNDED_NAME_OR_TAG_MATCH_CACHE_KEY = 'products.bounded-name-or-tag-match-ids';

    private const SEARCH_SLICE_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS, CacheGroup::SETTINGS];

    private const PRICE_BOUNDS_CACHE_KEY = 'products.price-bounds';

    private const ACTIVE_PRODUCT_CACHE_GROUPS = [CacheGroup::PRODUCTS, ...CacheGroup::CATALOG_GROUPS, CacheGroup::SHOPS];

    private const CACHEABLE_SECTIONS = [
        self::SECTION_LATEST,
        self::SECTION_NEW_ARRIVAL,
        self::SECTION_FEATURED,
        self::SECTION_TOP_RATED,
        self::SECTION_BEST_SELLING,
        self::SECTION_MOST_SEARCHED,
        self::SECTION_CATEGORY,
    ];

    private const CACHEABLE_PRIORITY_SECTIONS = [
        self::SECTION_FEATURED,
        self::SECTION_TOP_RATED,
        self::SECTION_BEST_SELLING,
        self::SECTION_NEW_ARRIVAL,
        self::SECTION_CLEARANCE,
    ];

    private const RANKED_SECTIONS = [
        self::SECTION_TOP_RATED,
        self::SECTION_BEST_SELLING,
        self::SECTION_MOST_SEARCHED,
    ];

    /** @var array<string, array<int, int>|null> */
    private array $nameOrTagMatchedIds = [];

    /** @var array<string, bool> */
    private array $tagMatches = [];

    private array $visibleNameOrTagMatches = [];

    private array $listedRatingCounts = [];

    protected function applyColumnFilters(Builder $query, array $filters): void
    {
        parent::applyColumnFilters($query, $filters);

        if (isset($filters['featured']) && $filters['featured'] !== '') {
            $query->whereHas('retailDetail', fn (Builder $builder) => $builder->where('featured', $filters['featured']));
        }

        if (isset($filters[self::FILTER_CATEGORY_IDS_JSON])) {
            $this->applyAnyCategoryLevelMatch(query: $query, categoryId: $filters[self::FILTER_CATEGORY_IDS_JSON]);
        }

        if (! empty($filters[self::FILTER_POSITIVE_DISCOUNT])) {
            $query->where('discount', '>', 0);
        }

        if (! empty($filters[self::FILTER_PREFERRED_CATEGORY_IDS])) {
            $categoryIds = (array) $filters[self::FILTER_PREFERRED_CATEGORY_IDS];

            $query->where(fn (Builder $inner) => $inner
                ->whereIn('category_id', $categoryIds)
                ->orWhereIn('sub_category_id', $categoryIds));
        }
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    public function getCachedPriceBounds(): array
    {
        return AppCache::remember(
            group: self::ACTIVE_PRODUCT_CACHE_GROUPS,
            key: self::PRICE_BOUNDS_CACHE_KEY,
            params: ['module' => $this->businessModule()],
            build: fn (): array => [
                'min' => (float) $this->query()->withoutGlobalScope('translate')->active()->orderBy(self::DISCOUNTED_UNIT_PRICE_COLUMN)->value(self::DISCOUNTED_UNIT_PRICE_COLUMN),
                'max' => (float) $this->query()->withoutGlobalScope('translate')->active()->orderByDesc(self::DISCOUNTED_UNIT_PRICE_COLUMN)->value(self::DISCOUNTED_UNIT_PRICE_COLUMN),
            ],
        );
    }

    public function getNameOptions(?string $searchValue = null, int $dataLimit = DEFAULT_DATA_LIMIT): Collection
    {
        $pattern = '%'.addcslashes((string) $searchValue, '\\%_').'%';

        return $this->query()
            ->active()
            ->when($searchValue, fn (Builder $builder) => $builder->where('name', 'like', $pattern))
            ->orderBy('name')
            ->orderBy('id')
            ->limit($dataLimit)
            ->get(['id', 'name']);
    }

    public function getActiveOptionsMatchingName(?string $searchValue, int $dataLimit): Collection
    {
        return $this->query()
            ->active()
            ->when($searchValue, fn (Builder $builder) => $builder->where(fn (Builder $inner) => $this->applyNameSearch($inner, $searchValue)))
            ->limit($dataLimit)
            ->get(['id', 'name']);
    }

    public function getAssistantKeywordMatches(
        string $keyword,
        ?int $categoryId,
        int $limit,
        array $authorProductIds = [],
        array $publishingHouseProductIds = [],
    ): array {
        return $this->searchForStorefront(
            keyword: $keyword,
            categoryId: $categoryId ?? self::CATEGORY_ALL,
            authorProductIds: $authorProductIds,
            publishingHouseProductIds: $publishingHouseProductIds,
            limit: $limit,
            page: 1,
        );
    }

    public function getAssistantDiscountedList(?string $keyword, int $limit, ?float $maxPriceUsd = null): array
    {
        $fetchLimit = $maxPriceUsd !== null ? min($limit * 3, 30) : $limit;

        $products = $this->query()
            ->active()
            ->with(['rating', 'tags', ...self::activeClearanceSaleRelation()])
            ->withCount(['orderDetails', 'reviews'])
            ->withAvg('reviews', 'rating')
            ->where(function (Builder $q) {
                $q->where('discount', '>', 0)
                    ->orWhereHas('clearanceSale', fn (Builder $c) => $c->active());
            })
            ->when($keyword, function (Builder $q) use ($keyword) {
                $q->where(function (Builder $inner) use ($keyword) {
                    $inner->where('name', 'like', "%{$keyword}%")
                        ->orWhereHas('tags', fn (Builder $t) => $t->where('tag', 'like', "%{$keyword}%"));
                });
            })
            ->orderByDesc('discount')
            ->limit($fetchLimit)
            ->get()
            ->all();

        return $this->finalizeAssistantList($products, $maxPriceUsd, null, null, rerankByPopularity: true, limit: $limit);
    }

    public function getAssistantDealList(int $dealId, ?string $keyword, int $limit, ?float $maxPriceUsd = null): array
    {
        $fetchLimit = $maxPriceUsd !== null ? min($limit * 3, 30) : $limit;

        $products = $this->query()
            ->active()
            ->flashDeal($dealId)
            ->with(['rating', 'tags', ...self::activeClearanceSaleRelation()])
            ->withCount(['orderDetails', 'reviews'])
            ->withAvg('reviews', 'rating')
            ->when($keyword, function (Builder $q) use ($keyword) {
                $q->where(function (Builder $inner) use ($keyword) {
                    $inner->where('name', 'like', "%{$keyword}%")
                        ->orWhereHas('tags', fn (Builder $t) => $t->where('tag', 'like', "%{$keyword}%"));
                });
            })
            ->limit($fetchLimit)
            ->get()
            ->all();

        return $this->finalizeAssistantList($products, $maxPriceUsd, null, null, rerankByPopularity: true, limit: $limit);
    }

    public function create(
        array $data,
        array $files = [],
        string $addedBy = self::ADDED_BY_ADMIN,
        ?int $userId = null,
        int|string $shopId = 0,
        array $colorNames = [],
        ?array $images = null,
        array $authorIds = [],
        array $publishingHouseIds = [],
        array $taxIds = [],
    ): ?Model {
        $data = $this->sanitizeProductDescriptions($data);
        $images ??= $this->processImages($data, $files);

        return DB::transaction(function () use ($data, $files, $addedBy, $userId, $shopId, $colorNames, $images, $authorIds, $publishingHouseIds, $taxIds): Model {
            $product = parent::create(
                data: $data,
                files: $files,
                addedBy: $addedBy,
                userId: $userId,
                shopId: $shopId,
                colorNames: $colorNames,
                images: $images,
            );

            $this->writeRetailDetail($product->id, $this->buildRetailDetailAttributes($data, $files, $images, $colorNames));
            $this->syncTags(product: $product, tags: $data['tags'] ?? null);
            $this->syncTranslations(id: $product->id, data: $data, fields: ['name', 'description', 'title']);
            $this->syncSeoData(product: $product, data: $data, files: $files, action: 'add');
            $this->syncDigitalRelations(product: $product, data: $data, authorIds: $authorIds, publishingHouseIds: $publishingHouseIds);

            foreach ($this->getDigitalVariationFiles(data: $data, files: $files, product: $product) as $digitalFile) {
                $product->digitalVariation()->create($digitalFile);
            }

            $this->getAddTaxData(taxableType: Product::class, taxableId: $product->id, taxIds: $taxIds);

            return $product;
        });
    }

    public function update(
        mixed $id,
        array $data,
        array $files = [],
        string $updateBy = self::ADDED_BY_ADMIN,
        array $colorNames = [],
        ?array $images = null,
        array $authorIds = [],
        array $publishingHouseIds = [],
        array $taxIds = [],
    ): ?Model {
        $product = $this->findUnscoped($id, ['retailDetail']);

        if ($product === null) {
            return null;
        }

        $data = $this->sanitizeProductDescriptions($data);
        $images ??= $this->processUpdateImages($data, $files, $product);
        $discardedImageNames = $this->getDiscardedImageNames($product, $images);

        $updatedProduct = DB::transaction(function () use ($id, $data, $files, $updateBy, $colorNames, $images, $product, $authorIds, $publishingHouseIds, $taxIds): ?Model {
            $updated = parent::update(
                id: $id,
                data: $data,
                files: $files,
                updateBy: $updateBy,
                colorNames: $colorNames,
                images: $images,
            );

            $this->writeRetailDetail($id, $this->buildRetailDetailUpdateAttributes($id, $data, $files, $images, $colorNames));
            $this->syncTags(product: $product, tags: $data['tags'] ?? null);
            $this->syncTranslations(id: $id, data: $data, fields: ['name', 'description', 'title']);
            $this->syncSeoData(product: $product, data: $data, files: $files, action: 'update');
            $this->syncDigitalVariations(product: $product, data: $data, files: $files);
            $this->syncDigitalRelations(product: $product, data: $data, authorIds: $authorIds, publishingHouseIds: $publishingHouseIds);

            $this->getUpdateTaxData(
                taxableType: Product::class,
                taxableId: $product->id,
                taxIds: $taxIds,
                oldTaxIds: $product->taxVats?->pluck('tax_id')->toArray() ?? [],
            );

            return $updated;
        });

        foreach ($discardedImageNames as $imageName) {
            $this->deleteFile(filePath: self::IMAGE_DIRECTORY.$imageName);
        }

        return $updatedProduct;
    }

    public function delete(mixed $id): bool
    {
        if ($this->findUnscoped($id) === null) {
            return false;
        }

        return DB::transaction(function () use ($id): bool {
            $this->deleteRetailDetail($id);

            return parent::delete($id);
        });
    }

    public function createMany(array $products, array $codes, array $retailByCode = []): Collection
    {
        return DB::transaction(function () use ($products, $codes, $retailByCode): Collection {
            $imported = parent::createMany($products, $codes);

            foreach ($imported as $product) {
                if (isset($retailByCode[$product->code])) {
                    $this->writeRetailDetail($product->id, $retailByCode[$product->code]);
                }
            }

            return $imported;
        });
    }

    public function updateVariation(mixed $productId, array $variations): Model
    {
        return $this->writeRetailDetail($productId, ['variation' => json_encode($variations)]);
    }

    public function toggleFeatured(mixed $productId): bool
    {
        return (bool) $this->writeRetailDetail(
            $productId,
            ['featured' => empty($this->query()->find($productId)?->retailDetail?->featured) ? 1 : 0],
        );
    }

    public function updateFeatured(mixed $productId, int $featured): Model
    {
        return $this->writeRetailDetail($productId, ['featured' => $featured]);
    }

    public function deletePreviewFile(mixed $productId): bool
    {
        $previewFile = $this->query()->find($productId)?->retailDetail?->preview_file;

        if ($previewFile) {
            $this->deleteFile(filePath: self::PREVIEW_DIRECTORY.$previewFile);
        }

        return (bool) $this->writeRetailDetail($productId, ['preview_file' => null, 'preview_file_size' => null, 'preview_file_mime_type' => null]);
    }

    private function buildRetailDetailAttributes(array $data, array $files, array $images, array $colorNames): array
    {
        $digitalFile = $this->uploadDigitalFile($data, $files);
        $previewFileInfo = $this->uploadedPreviewFileInfo($data, $files);
        $previewFile = $this->uploadPreviewFile($data, $files);
        $storage = $this->storageDisk();
        $hasUploadedPreviewFile = ($files['preview_file'] ?? null) instanceof UploadedFile;
        $hasUploadedDigitalFile = ($files['digital_file_ready'] ?? null) instanceof UploadedFile;

        return [
            'digital_product_type' => $this->isPhysical($data) ? null : ($data['digital_product_type'] ?? null),
            'digital_file_ready' => $digitalFile,
            'digital_file_ready_storage_type' => match (true) {
                $digitalFile === '' => null,
                $hasUploadedDigitalFile => DigitalFileStorage::uploadType(),
                default => $data['existing_digital_file_ready_storage_type'] ?? null,
            },
            'variation' => json_encode($this->isPhysical($data) ? $this->buildVariations($data, $colorNames) : []),
            'digital_product_file_types' => $data['extensions_type'] ?? [],
            'digital_product_extensions' => $this->getDigitalVariationCombinations($data),
            'purchase_price' => 0,
            'color_image' => json_encode($images['colored_image_names']),
            'preview_file' => $previewFile,
            'preview_file_storage_type' => match (true) {
                $previewFile === '' => null,
                $hasUploadedPreviewFile => $storage,
                default => $data['existing_preview_file_storage_type'] ?? null,
            },
            'preview_file_size' => $previewFileInfo['size'],
            'preview_file_mime_type' => $previewFileInfo['mime_type'],
        ];
    }

    private function buildRetailDetailUpdateAttributes(mixed $productId, array $data, array $files, array $images, array $colorNames): array
    {
        $storage = $this->storageDisk();
        $retail = $this->query()->find($productId)?->retailDetail;

        $attributes = [
            'digital_product_type' => $this->isPhysical($data) ? null : ($data['digital_product_type'] ?? null),
            'variation' => json_encode($this->isPhysical($data) ? $this->buildVariations($data, $colorNames) : []),
            'digital_product_file_types' => $data['extensions_type'] ?? [],
            'digital_product_extensions' => $this->getDigitalVariationCombinations($data),
            'purchase_price' => 0,
            'color_image' => json_encode($images['colored_image_names']),
            'digital_file_ready' => $digitalFile = $this->resolveDigitalFile($data, $files, $retail?->digital_file_ready),
            'digital_file_ready_storage_type' => $digitalFile !== null && $digitalFile !== $retail?->digital_file_ready
                ? DigitalFileStorage::uploadType()
                : $retail?->digital_file_ready_storage_type,
        ];

        if (filled($retail?->digital_file_ready) && $digitalFile !== $retail->digital_file_ready) {
            event(new DigitalProductFileReleasedEvent(fileName: (string) $retail->digital_file_ready, productId: (int) $productId));
        }

        if (isset($files['preview_file'])) {
            $previewFileInfo = $this->uploadedPreviewFileInfo($data, $files);
            $attributes['preview_file_size'] = $previewFileInfo['size'];
            $attributes['preview_file_mime_type'] = $previewFileInfo['mime_type'];
            $attributes['preview_file'] = $this->updateFile(dir: self::PREVIEW_DIRECTORY, oldImage: $retail?->preview_file, format: $files['preview_file']->getClientOriginalExtension(), image: $files['preview_file'], fileType: 'file');
            $attributes['preview_file_storage_type'] = $storage;
        }

        if ($this->isPhysical($data) && $retail?->preview_file) {
            $this->deleteFile(filePath: self::PREVIEW_DIRECTORY.$retail->preview_file);
            $attributes['preview_file'] = null;
            $attributes['preview_file_size'] = null;
            $attributes['preview_file_mime_type'] = null;
        }

        return $attributes;
    }

    private function deleteRetailDetail(mixed $productId): bool
    {
        $retail = $this->query()->find($productId)?->retailDetail;

        if ($retail?->preview_file) {
            $previewFilePath = self::PREVIEW_DIRECTORY.$retail->preview_file;
            DB::afterCommit(fn () => $this->deleteFile(filePath: $previewFilePath));
        }

        return (bool) $this->query()->findOrFail($productId)->retailDetail()->delete();
    }

    private function writeRetailDetail(mixed $productId, array $attributes): Model
    {
        return $this->query()->findOrFail($productId)->retailDetail()->updateOrCreate(['product_id' => $productId], $attributes);
    }

    protected function storedVariations(?Model $product): array
    {
        return json_decode($product?->retailDetail?->variation ?: '[]', true) ?: [];
    }

    public function processImages(array $data, array $files): array
    {
        $storage = $this->storageDisk();
        $hasColors = $this->hasColors($data);

        $gallery = $this->applyColorUploads(gallery: [], data: $data, files: $files, acceptStoredNames: true);
        $gallery = $this->appendUploads($gallery, $files);

        foreach ($data['existing_images'] ?? [] as $image) {
            $gallery[] = ['image_name' => $image, 'storage' => $storage, 'color' => null];
        }

        $projected = $this->projectGallery($gallery, $hasColors);

        if (! $hasColors) {
            $projected['colored_image_names'] = array_map(
                static fn (string $image): array => ['color' => null, 'image_name' => $image, 'storage' => $storage],
                $data['existing_images'] ?? [],
            );
        }

        return $projected;
    }

    public function processUpdateImages(array $data, array $files, Model $product): array
    {
        $hasColors = $this->hasColors($data);

        $gallery = $this->rejectRemovedImages($this->getGalleryFromProduct($product), $data['removed_images'] ?? []);
        $gallery = $this->applyColorUploads(gallery: $gallery, data: $data, files: $files);
        $gallery = $this->untagRemovedColors($gallery, $hasColors ? array_map(static fn (string $color): string => str_replace('#', '', $color), $data['colors']) : []);
        $gallery = $this->appendUploads($gallery, $files);

        return $this->projectGallery($gallery, $hasColors);
    }

    public function processAdditionalImages(array $files, Model $product, array $removedImageNames = []): array
    {
        $stored = $this->rejectRemovedImages($this->getGalleryFromProduct($product), $removedImageNames);
        $emitColors = $this->storedColorImages($product) !== [] || ($stored !== [] && ! empty($files['images']));
        $gallery = $this->appendUploads($stored, $files);
        $colorSource = $product->product_type === self::PRODUCT_TYPE_PHYSICAL ? $gallery : $stored;

        return [
            'image_names' => $this->projectGallery($gallery, false)['image_names'],
            'colored_image_names' => $emitColors
                ? $this->projectGallery($colorSource, true)['colored_image_names']
                : [],
        ];
    }

    public function updateImages(mixed $id, array $files = [], ?array $images = null, array $removedImageNames = []): ?Model
    {
        $product = $this->findUnscoped($id);

        if ($product === null) {
            return null;
        }

        $images ??= $this->processAdditionalImages($files, $product, $removedImageNames);
        $discardedImageNames = $this->getDiscardedImageNames($product, $images);

        $attributes = ['images' => json_encode($images['image_names'])];

        if (isset($files['image'])) {
            $attributes['thumbnail'] = $this->updateFile(dir: self::THUMBNAIL_DIRECTORY, oldImage: $product->thumbnail, format: 'webp', image: $files['image'], fileType: 'image');
            $attributes['thumbnail_storage_type'] = $this->storageDisk();
        }

        $updatedProduct = DB::transaction(function () use ($product, $attributes, $images): Model {
            $product->update($attributes);

            $this->writeRetailDetail($product->id, ['color_image' => json_encode($images['colored_image_names'])]);

            return $product->refresh();
        });

        foreach ($discardedImageNames as $imageName) {
            $this->deleteFile(filePath: self::IMAGE_DIRECTORY.$imageName);
        }

        return $updatedProduct;
    }

    public function isRemovingEveryImage(Model $product, array $removedImageNames, int $uploadedImageCount): bool
    {
        $remainingImages = $this->rejectRemovedImages($this->storedGallery($product), $removedImageNames);

        return $remainingImages === [] && $uploadedImageCount === 0;
    }

    private function rejectRemovedImages(array $gallery, array $removedImageNames): array
    {
        return array_values(array_filter(
            $gallery,
            static fn (array $image): bool => ! in_array($image['image_name'], $removedImageNames, true),
        ));
    }

    private function getDiscardedImageNames(Model $product, array $images): array
    {
        $storedNames = array_column($this->getGalleryFromProduct($product), 'image_name');
        $keptNames = array_merge(
            array_column($images['image_names'], 'image_name'),
            array_column($images['colored_image_names'], 'image_name'),
        );

        return array_values(array_diff($storedNames, $keptNames));
    }

    public function deleteImage(mixed $id, string $imageName): bool
    {
        $product = $this->findUnscoped($id);

        if ($product === null) {
            return false;
        }

        $gallery = $this->getGalleryFromProduct($product);

        if (! collect($gallery)->contains('image_name', $imageName)) {
            return false;
        }

        $hasColors = (json_decode($product->getRawOriginal('colors'), true) ?: []) !== []
            && $this->storedColorImages($product) !== [];
        $gallery = $this->rejectImage($gallery, $imageName);
        $images = $this->projectGallery($gallery, $hasColors);

        return (bool) DB::transaction(function () use ($product, $images, $imageName): bool {
            $product->update(['images' => json_encode($images['image_names'])]);

            $this->writeRetailDetail($product->id, ['color_image' => json_encode($images['colored_image_names'])]);

            DB::afterCommit(fn () => $this->deleteFile(filePath: self::IMAGE_DIRECTORY.$imageName));

            return true;
        });
    }

    private function getGalleryFromProduct(Model $product): array
    {
        $storage = $this->storageDisk();
        $gallery = [];

        foreach ($this->storedGallery($product) as $image) {
            $gallery[$image['image_name']] = [
                'image_name' => $image['image_name'],
                'storage' => $image['storage'] ?? $storage,
                'color' => null,
            ];
        }

        foreach ($this->storedColorImages($product) as $image) {
            $gallery[$image['image_name']] = [
                'image_name' => $image['image_name'],
                'storage' => $image['storage'] ?? $storage,
                'color' => $image['color'] ?? null,
            ];
        }

        return array_values($gallery);
    }

    private function applyColorUploads(array $gallery, array $data, array $files, bool $acceptStoredNames = false): array
    {
        if (! $this->hasColors($data)) {
            return $gallery;
        }

        $storage = $this->storageDisk();

        foreach ($data['colors'] as $color) {
            $code = str_replace('#', '', $color);
            $uploaded = $files['color_image_'.$code] ?? null;
            $existing = $data['color_image_'.$code] ?? null;

            if ($uploaded instanceof UploadedFile) {
                $imageName = $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $uploaded);
            } elseif ($acceptStoredNames && $existing) {
                $imageName = is_array($existing) ? $existing[0] : $existing;
            } else {
                continue;
            }

            $superseded = collect($gallery)->firstWhere('color', $code);

            if ($superseded !== null && $superseded['image_name'] !== $imageName) {
                $gallery = $this->rejectImage($gallery, $superseded['image_name']);
            }

            $gallery = $this->rejectImage($gallery, $imageName);
            $gallery[] = ['image_name' => $imageName, 'storage' => $storage, 'color' => $code];
        }

        return $gallery;
    }

    private function untagRemovedColors(array $gallery, array $colorCodes): array
    {
        return array_map(
            static function (array $image) use ($colorCodes): array {
                if ($image['color'] !== null && ! in_array($image['color'], $colorCodes, true)) {
                    $image['color'] = null;
                }

                return $image;
            },
            $gallery,
        );
    }

    private function appendUploads(array $gallery, array $files): array
    {
        $storage = $this->storageDisk();

        foreach ($files['images'] ?? [] as $file) {
            $gallery[] = [
                'image_name' => $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $file),
                'storage' => $storage,
                'color' => null,
            ];
        }

        return $gallery;
    }

    private function projectGallery(array $gallery, bool $hasColors): array
    {
        $gallery = collect($gallery)->unique('image_name')->values();

        $imageNames = $gallery
            ->map(static fn (array $image): array => [
                'image_name' => $image['image_name'],
                'storage' => $image['storage'],
            ])
            ->all();

        if (! $hasColors) {
            return ['image_names' => $imageNames, 'colored_image_names' => []];
        }

        $coloredImageNames = $gallery
            ->sortByDesc(static fn (array $image): bool => $image['color'] !== null)
            ->values()
            ->all();

        return ['image_names' => $imageNames, 'colored_image_names' => $coloredImageNames];
    }

    private function storedColorImages(Model $product): array
    {
        return json_decode($product->retailDetail?->color_image ?: '[]', true) ?: [];
    }

    public function getColorWiseImageTiles(array $colors, ?Model $product = null, array $removedImageNames = []): array
    {
        $storedByColor = [];

        foreach ($product?->color_images_full_url ?? [] as $storedImage) {
            $isPendingRemoval = in_array($storedImage['image_name']['key'] ?? null, $removedImageNames, true);

            if (! empty($storedImage['color']) && ! $isPendingRemoval) {
                $storedByColor[$storedImage['color']] = (array) $storedImage['image_name'];
            }
        }

        $tiles = [];

        foreach ($colors as $color) {
            $key = str_replace('#', '', (string) $color);

            if ($key === '' || isset($tiles[$key])) {
                continue;
            }

            $tiles[$key] = [
                'key' => $key,
                'color_code' => '#'.$key,
                'input_name' => 'color_image_'.$key,
                'preview_id' => 'additional_Image_'.$key,
                'image_path' => $storedByColor[$key]['path'] ?? '',
                'stored_name' => $storedByColor[$key]['key'] ?? '',
            ];
        }

        return array_values($tiles);
    }

    public function getDigitalVariationOptions(array $data): array
    {
        $options = [];

        foreach ($data['extensions_type'] ?? [] as $type) {
            $options[$type] = array_map(
                static fn (string $option): string => str_replace('.', '_', removeSpecialCharacters($option)),
                explode(',', implode('|', $data['extensions_options_'.$type] ?? [])),
            );
        }

        return $options;
    }

    public function getDigitalVariationCombinations(array $data): array
    {
        $combinations = [];

        foreach ($this->getDigitalVariationOptions($data) as $type => $options) {
            $values = array_values(array_filter($options));

            if ($values !== []) {
                $combinations[$type] = $values;
            }
        }

        return $combinations;
    }

    public function getDigitalVariationKeys(array $data): array
    {
        $keys = [];

        foreach ($this->getDigitalVariationCombinations($data) as $type => $options) {
            foreach ($options as $option) {
                $variantKey = $this->getDigitalVariantKey(type: $type, option: $option);
                $keys[$variantKey] = $this->getDigitalVariationInputKey(variantKey: $variantKey);
            }
        }

        return $keys;
    }

    public function getDigitalVariationInputKey(string $variantKey): string
    {
        return strtolower(str_replace('-', '_', $variantKey));
    }

    private function getDigitalVariantKey(string $type, string $option): string
    {
        return $type.'-'.preg_replace('/\s+/', '-', $option);
    }

    public function generateDigitalVariationCombination(array $data, array $combinations, ?Model $product = null): array
    {
        $skuPrefix = $this->skuPrefix($this->baseLocaleValue($data, 'name'));
        $stored = collect($product?->digitalVariation ?? [])->keyBy('variant_key');

        $generated = [];

        foreach ($combinations as $type => $options) {
            foreach ($options as $option) {
                $variantKey = $this->getDigitalVariantKey(type: $type, option: $option);
                $uniqueKey = $this->getDigitalVariationInputKey(variantKey: $variantKey);
                $existing = $stored->get($variantKey);

                $generated[] = [
                    'product_id' => $product?->id ?? '',
                    'unique_key' => $uniqueKey,
                    'variant_key' => $existing['variant_key'] ?? $variantKey,
                    'sku' => $existing['sku'] ?? $skuPrefix.'-'.$type.'-'.str_replace(' ', '', $option),
                    'price' => $existing['price'] ?? currencyConverter(amount: $data['unit_price']),
                    'file' => $existing['file'] ?? '',
                ];
            }
        }

        return $generated;
    }

    private function getDigitalVariationFiles(array $data, array $files, Model $product): array
    {
        $digitalFiles = [];

        foreach ($this->getDigitalVariationKeys($data) as $uniqueKey) {
            $file = $files['digital_files'][$uniqueKey] ?? null;

            $digitalFiles[] = [
                'product_id' => $product->id,
                'variant_key' => $data['digital_product_variant_key'][$uniqueKey] ?? null,
                'sku' => $data['digital_product_sku'][$uniqueKey] ?? null,
                'price' => currencyConverter(amount: $data['digital_product_price'][$uniqueKey] ?? 0),
                'file' => $file instanceof UploadedFile
                    ? $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $file->getClientOriginalExtension(), file: $file)
                    : (string) ($data['existing_digital_files'][$uniqueKey] ?? ''),
            ];
        }

        return $digitalFiles;
    }

    private function syncDigitalRelations(Model $product, array $data, array $authorIds, array $publishingHouseIds): void
    {
        if (($data['product_type'] ?? null) !== self::PRODUCT_TYPE_DIGITAL || $authorIds === []) {
            $product->digitalProductAuthors()->delete();
        } else {
            foreach ($authorIds as $authorId) {
                $product->digitalProductAuthors()->updateOrCreate(['author_id' => $authorId], ['author_id' => $authorId]);
            }

            $product->digitalProductAuthors()->whereNotIn('author_id', $authorIds)->delete();
        }

        if (($data['product_type'] ?? null) !== self::PRODUCT_TYPE_DIGITAL || $publishingHouseIds === []) {
            $product->digitalProductPublishingHouse()->delete();

            return;
        }

        foreach ($publishingHouseIds as $houseId) {
            $product->digitalProductPublishingHouse()->updateOrCreate(['publishing_house_id' => $houseId], ['publishing_house_id' => $houseId]);
        }

        $product->digitalProductPublishingHouse()->whereNotIn('publishing_house_id', $publishingHouseIds)->delete();
    }

    private function syncDigitalVariations(Model $product, array $data, array $files): void
    {
        $readyFile = $files['digital_file_ready'] ?? null;

        if (! array_key_exists('digital_product_variant_key', $data) || ($readyFile instanceof UploadedFile && $readyFile->getPath() !== '')) {
            $product->digitalVariation()->delete();

            return;
        }

        $storedVariations = $product->digitalVariation()->get();
        $storedVariationKeys = $storedVariations->pluck('variant_key')->toArray();
        $requestedVariationKeys = $data['digital_product_variant_key'] ?? [];
        $missingFromRequest = array_diff($storedVariationKeys, $requestedVariationKeys);
        $missingFromStore = array_diff($requestedVariationKeys, $storedVariationKeys);
        $newCombinations = array_merge($missingFromRequest, $missingFromStore);

        foreach ($newCombinations as $newCombination) {
            if (in_array($newCombination, $requestedVariationKeys)) {
                $uniqueKey = $this->getDigitalVariationInputKey(variantKey: $newCombination);

                $fileItem = ($data['digital_product_type'] ?? null) === 'ready_product'
                    ? ($files['digital_files'][$uniqueKey] ?? null)
                    : null;

                $uploadedFile = $fileItem instanceof UploadedFile
                    ? $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $fileItem->getClientOriginalExtension(), file: $fileItem)
                    : '';

                $product->digitalVariation()->create([
                    'variant_key' => $data['digital_product_variant_key'][$uniqueKey] ?? null,
                    'sku' => $data['digital_product_sku'][$uniqueKey] ?? null,
                    'price' => currencyConverter(amount: $data['digital_product_price'][$uniqueKey] ?? null),
                    'file' => $uploadedFile,
                ]);
            }
        }

        foreach ($missingFromRequest as $variantKey) {
            $variation = $product->digitalVariation()->where('variant_key', $variantKey)->first();

            if ($variation) {
                $variation->delete();
            }
        }

        foreach ($storedVariations as $variation) {
            $storedVariantKey = $variation['variant_key'];

            if (in_array($storedVariantKey, $requestedVariationKeys)) {
                $uniqueKey = $this->getDigitalVariationInputKey(variantKey: $storedVariantKey);

                $fileItem = ($data['digital_product_type'] ?? null) === 'ready_product'
                    ? ($files['digital_files'][$uniqueKey] ?? null)
                    : null;

                $uploadedFile = $variation['file'] ?? '';

                if ($fileItem instanceof UploadedFile) {
                    $uploadedFile = $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $fileItem->getClientOriginalExtension(), file: $fileItem);
                }

                $product->digitalVariation()->where('variant_key', $storedVariantKey)->update([
                    'variant_key' => $data['digital_product_variant_key'][$uniqueKey] ?? null,
                    'sku' => $data['digital_product_sku'][$uniqueKey] ?? null,
                    'price' => currencyConverter(amount: $data['digital_product_price'][$uniqueKey] ?? null),
                    'file' => $uploadedFile,
                ]);
            }

            if (($data['product_type'] ?? null) === self::PRODUCT_TYPE_PHYSICAL || ($data['digital_product_type'] ?? null) === 'ready_after_sell') {
                $variation = $product->digitalVariation()->where('variant_key', $storedVariantKey)->first();

                if ($variation && $variation['file']) {
                    $product->digitalVariation()->where('id', $variation['id'])->update(['file' => '']);
                }

                if (($data['product_type'] ?? null) === self::PRODUCT_TYPE_PHYSICAL) {
                    $variation->delete();
                }
            }
        }
    }

    public function getAuthorsInfo(object|array $product): array
    {
        $authors = collect($product?->digitalProductAuthors ?? []);

        return [
            'ids' => $authors->pluck('author_id')->all(),
            'names' => $authors->pluck('author.name')->filter()->values()->all(),
            'data' => $authors->pluck('author')->all(),
        ];
    }

    public function getPublishingHouseInfo(object|array $product): array
    {
        $houses = collect($product?->digitalProductPublishingHouse ?? []);

        return [
            'ids' => $houses->pluck('publishing_house_id')->all(),
            'names' => $houses->pluck('publishingHouse.name')->filter()->values()->all(),
            'data' => $houses->pluck('publishingHouse')->all(),
        ];
    }

    public function getBulkImportData(UploadedFile $file, string $addedBy, ?int $userId, int|string $shopId): array
    {
        try {
            $rows = (new FastExcel)->import($file);
        } catch (\Exception) {
            return $this->bulkImportFailure(self::REASON_INVALID_FILE);
        }

        if (count($rows) <= 0) {
            return $this->bulkImportFailure(self::REASON_EMPTY_FILE);
        }

        $products = [];
        $productsTax = [];
        $productsRetail = [];

        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if ($column === '') {
                    continue;
                }

                if (! in_array($column, self::IMPORT_COLUMNS, true)) {
                    return $this->bulkImportFailure(self::REASON_UNKNOWN_COLUMN, $column);
                }
            }

            $row = $this->normalizeImportRow($row);

            foreach (self::IMPORT_COLUMNS as $column) {
                if ($row[$column] === null && ! in_array($column, self::IMPORT_OPTIONAL_COLUMNS, true)) {
                    return $this->bulkImportFailure(self::REASON_MISSING_VALUE, $column);
                }
            }

            $code = $this->getUniqueCode();

            $productsTax[$code] = $row['tax_ids'];

            $products[] = [
                'name' => $row['name'],
                'shop_id' => $shopId,
                'slug' => $this->uniqueRandomSuffixSlug(text: $row['name'], fallback: 'product', query: $this->model->newQuery()),
                'category_ids' => json_encode($this->getCategoriesArray($row)),
                'category_id' => $row['category_id'],
                'sub_category_id' => $row['sub_category_id'],
                'sub_sub_category_id' => $row['sub_sub_category_id'],
                'brand_id' => $row['brand_id'],
                'unit' => $row['unit'],
                'minimum_order_qty' => $row['minimum_order_qty'],
                'unit_price' => currencyConverter(amount: $row['unit_price']),
                ...$this->buildDiscountAttributes($row),
                'shipping_cost' => 0,
                'current_stock' => $row['current_stock'],
                'details' => RichText::clean($row['details']),
                'video_provider' => 'youtube',
                'video_url' => $row['youtube_video_url'],
                'images' => json_encode(['def.png']),
                'thumbnail' => $this->importedThumbnailPath($row['thumbnail']),
                'thumbnail_storage_type' => $this->storageDisk(),
                'status' => $addedBy === self::ADDED_BY_ADMIN && $row['status'] == 1 ? 1 : 0,
                'request_status' => $this->resolveRequestStatus($addedBy),
                'colors' => json_encode([]),
                'attributes' => json_encode([]),
                'choice_options' => json_encode([]),
                'featured_status' => 0,
                'added_by' => $addedBy,
                'user_id' => $userId,
                'code' => $code,
                'created_at' => now(),
            ];

            $productsRetail[$code] = [
                'variation' => json_encode([]),
                'color_image' => json_encode([]),
                'purchase_price' => 0,
            ];
        }

        $importedThumbnails = [];

        foreach ($products as $index => $product) {
            $importedThumbnails[$product['thumbnail']] ??= $this->importThumbnail(path: $product['thumbnail']);
            $products[$index]['thumbnail'] = $importedThumbnails[$product['thumbnail']];
        }

        return [
            'status' => true,
            'reason' => null,
            'field' => null,
            'products' => $products,
            'productsTax' => $productsTax,
            'productsRetail' => $productsRetail,
        ];
    }

    private function importedThumbnailPath(mixed $thumbnail): string
    {
        $value = trim((string) $thumbnail);
        $path = parse_url($value, PHP_URL_PATH);

        if (! is_string($path)) {
            return '';
        }

        $path = trim(str_replace('\\', '/', rawurldecode($path)), '/');

        if (parse_url($value, PHP_URL_HOST) !== null) {
            $path = preg_replace('#^(.*/)?storage/(app/public/)?#', '', $path);
        }

        return in_array('..', explode('/', $path), true) ? basename($path) : $path;
    }

    private function importThumbnail(string $path): string
    {
        if ($path === '') {
            return 'def.png';
        }

        $sourcePath = $this->locateImportedThumbnail(path: $path);

        if ($sourcePath === null) {
            return basename($path);
        }

        if (dirname($sourcePath).'/' === self::THUMBNAIL_DIRECTORY) {
            return basename($sourcePath);
        }

        $disk = $this->storageDisk();
        $thumbnailName = Carbon::now()->toDateString().'-'.uniqid().'.'.strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));

        if (! Storage::disk($disk)->copy($sourcePath, self::THUMBNAIL_DIRECTORY.$thumbnailName)) {
            return basename($path);
        }

        if ($disk === 'public') {
            FileExistenceCache::remember(disk: $disk, path: self::THUMBNAIL_DIRECTORY.$thumbnailName);
        }

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $thumbnailName;
    }

    private function locateImportedThumbnail(string $path): ?string
    {
        if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMPORT_THUMBNAIL_EXTENSIONS, true)) {
            return null;
        }

        $disk = $this->storageDisk();
        $rootDirectories = once(fn (): array => Storage::disk($disk)->directories());

        $candidates = [
            $path,
            ...array_map(fn (string $directory): string => $directory.'/'.$path, $rootDirectories),
            self::THUMBNAIL_DIRECTORY.basename($path),
        ];

        foreach (array_unique($candidates) as $candidate) {
            if (Storage::disk($disk)->fileExists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function normalizeImportRow(array $row): array
    {
        $normalized = [];

        foreach (self::IMPORT_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $normalized[$column] = $value === '' ? null : $value;
        }

        return $normalized;
    }

    private function bulkImportFailure(string $reason, ?string $field = null): array
    {
        return [
            'status' => false,
            'reason' => $reason,
            'field' => $field,
            'products' => [],
            'productsTax' => [],
            'productsRetail' => [],
        ];
    }

    private function resolveDigitalFile(array $data, array $files, ?string $storedFile): ?string
    {
        if (isset($data['extensions_type'], $data['digital_product_variant_key'])) {
            return null;
        }

        if ($this->isPhysical($data)) {
            return null;
        }

        if (($data['digital_product_type'] ?? null) === 'ready_product' && ($files['digital_file_ready'] ?? null) instanceof UploadedFile) {
            return $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $files['digital_file_ready']->getClientOriginalExtension(), file: $files['digital_file_ready']);
        }

        if (($data['digital_product_type'] ?? null) === 'ready_product' && filled($data['existing_digital_file_ready'] ?? null)) {
            return (string) $data['existing_digital_file_ready'];
        }

        if (($data['digital_product_type'] ?? null) === 'ready_after_sell') {
            return null;
        }

        return $storedFile;
    }

    private function uploadDigitalFile(array $data, array $files): string
    {
        if ($this->isPhysical($data) || ($data['digital_product_type'] ?? null) !== 'ready_product') {
            return '';
        }

        $file = $files['digital_file_ready'] ?? null;

        if ($file instanceof UploadedFile) {
            return $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $file->getClientOriginalExtension(), file: $file);
        }

        return (string) ($data['existing_digital_file_ready'] ?? '');
    }

    public function getPreviewFileInfo(Model $product): array
    {
        $retail = $product->retailDetail;
        $previewFile = $retail?->preview_file;

        if (! $previewFile) {
            return $this->previewFileInfo(extension: '', mimeType: '', size: 0);
        }

        $size = $retail->preview_file_size;
        $mimeType = $retail->preview_file_mime_type;

        if ($size === null || $mimeType === null) {
            $disk = Storage::disk($retail->preview_file_storage_type === 's3' && config('filesystems.storage_default') === 's3' ? 's3' : 'public');
            $path = self::PREVIEW_DIRECTORY.$previewFile;

            try {
                if (! $disk->exists($path)) {
                    return $this->previewFileInfo(extension: '', mimeType: '', size: 0);
                }

                $size ??= (int) $disk->size($path);
                $mimeType ??= (string) $disk->mimeType($path);
            } catch (FilesystemException) {
                return $this->previewFileInfo(extension: '', mimeType: '', size: 0);
            }
        }

        return $this->previewFileInfo(extension: pathinfo($previewFile, PATHINFO_EXTENSION), mimeType: $mimeType, size: (int) $size);
    }

    public function chunkWithoutPreviewFileInfo(int $chunk, callable $callback): bool
    {
        return ProductRetail::query()
            ->whereNotNull('preview_file')
            ->where('preview_file', '!=', '')
            ->where(fn (Builder $query) => $query->whereNull('preview_file_size')->orWhereNull('preview_file_mime_type'))
            ->chunkById($chunk, $callback);
    }

    public function markDigitalFilesPrivate(string $publicType, string $privateType): int
    {
        return ProductRetail::query()
            ->where('digital_file_ready_storage_type', $publicType)
            ->update(['digital_file_ready_storage_type' => $privateType]);
    }

    public function refreshLowestVariationStocks(array $productIds): int
    {
        $changedCount = 0;
        $retailDetails = ProductRetail::query()
            ->whereIntegerInRaw('product_id', array_map('intval', $productIds))
            ->toBase()
            ->get(['id', 'variation', 'lowest_variation_stock']);

        foreach ($retailDetails as $retailDetail) {
            $lowestStock = ProductRetail::getLowestVariationStock(variation: $retailDetail->variation);

            if ($lowestStock !== ($retailDetail->lowest_variation_stock === null ? null : (int) $retailDetail->lowest_variation_stock)) {
                $changedCount += ProductRetail::query()->whereKey($retailDetail->id)->toBase()->update(['lowest_variation_stock' => $lowestStock]);
            }
        }

        return $changedCount;
    }

    public function updatePreviewFileInfo(int $id, int $size, string $mimeType): int
    {
        return ProductRetail::query()->whereKey($id)->update(['preview_file_size' => $size, 'preview_file_mime_type' => $mimeType]);
    }

    private function previewFileInfo(string $extension, string $mimeType, int $size): array
    {
        return [
            'extension' => $extension,
            'mime_type' => $mimeType,
            'mime_category' => $mimeType === '' ? '' : getCategorizeFileMimeType($mimeType),
            'size' => $size,
            'sizeReadable' => FileManagerLogic::formatBytes($size),
        ];
    }

    private function uploadedPreviewFileInfo(array $data, array $files): array
    {
        $file = $files['preview_file'] ?? null;

        if ($this->isPhysical($data) || ! $file instanceof UploadedFile) {
            return ['size' => null, 'mime_type' => null];
        }

        return ['size' => $file->getSize(), 'mime_type' => $file->getMimeType()];
    }

    private function uploadPreviewFile(array $data, array $files): string
    {
        if ($this->isPhysical($data)) {
            return '';
        }

        $file = $files['preview_file'] ?? null;

        if ($file instanceof UploadedFile) {
            return $this->fileUpload(dir: self::PREVIEW_DIRECTORY, format: $file->getClientOriginalExtension(), file: $file);
        }

        return (string) ($data['existing_preview_file'] ?? '');
    }

    public function searchForStorefront(
        string $keyword,
        int|string $categoryId = self::CATEGORY_ALL,
        array $authorProductIds = [],
        array $publishingHouseProductIds = [],
        int $limit = 10,
        int $page = 1,
    ): array {
        $matched = $this->getStorefrontNameMatches(
            keyword: $keyword,
            categoryId: $categoryId,
            authorProductIds: $authorProductIds,
            publishingHouseProductIds: $publishingHouseProductIds,
            limit: $limit,
            page: $page,
        );

        return $matched === []
            ? $this->getStorefrontTranslatedMatches(keyword: $keyword, categoryId: $categoryId, limit: $limit, page: $page)
            : $matched;
    }

    public function getShopMatchedProducts(array $productIds, string $keyword): Collection
    {
        return $this->query()
            ->active()
            ->withCount('reviews')
            ->whereIn('id', $productIds)
            ->orderByRaw('LOCATE(?, name), name', [$keyword])
            ->get();
    }

    public function getFirstVariationQuantity(Model $product): int
    {
        if ($product->product_type !== self::PRODUCT_TYPE_PHYSICAL) {
            return self::DIGITAL_STOCK_DISPLAY;
        }

        $variations = $this->storedVariations($product);

        return (int) ($variations === [] ? $product->current_stock : ($variations[0]['qty'] ?? $product->current_stock));
    }

    public function getInitialVariant(Model $product, Collection $cartItems, array $colorNames): ?string
    {
        return $this->resolveInitialVariant($product, $cartItems, $colorNames)['variant'];
    }

    public function getInitialConfig(
        Model $product,
        Collection $cartItems,
        array $colorNames,
        int $restockRequestStatus = 0,
    ): array {
        $initialVariant = $this->resolveInitialVariant($product, $cartItems, $colorNames);
        $variant = $initialVariant['variant'];
        $firstVariantInCart = $initialVariant['in_cart'];

        $price = $product['unit_price'];
        $discount = getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $product['unit_price']);

        if ($initialVariant['priced_from'] !== null) {
            $discount = getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $initialVariant['priced_from']);
            $price = $initialVariant['priced_from'] - $discount;
        }

        $cartRow = $cartItems->where('product_id', $product['id'])->where('variant', $variant)->first();
        $quantity = $cartRow['quantity'] ?? $product['minimum_order_qty'];
        $discountType = getProductPriceByType(product: $product, type: 'discount_type', result: 'string');

        return [
            'first_variant_in_cart' => $firstVariantInCart,
            'quantity' => $quantity,
            'price' => $price,
            'discount' => $discountType == self::DISCOUNT_TYPE_FLAT
                ? webCurrencyConverter($discount)
                : getProductPriceByType(product: $product, type: 'discount', result: 'value').'%',
            'discount_type' => $discountType,
            'total_quantity_price' => $price * $quantity,
            'variant' => $variant,
            'restock_request_status' => $restockRequestStatus,
        ];
    }

    private function resolveInitialVariant(Model $product, Collection $cartItems, array $colorNames): array
    {
        if ($product['product_type'] == self::PRODUCT_TYPE_DIGITAL) {
            $digitalVariation = $product['digitalVariation']?->first();

            if ($digitalVariation === null) {
                return ['variant' => '', 'in_cart' => false, 'priced_from' => null];
            }

            $variant = '';
            $inCart = false;

            foreach ($cartItems as $cartItem) {
                if ($cartItem['product_id'] == $product['id'] && $cartItem['variant'] == $digitalVariation['variant_key']) {
                    $variant = $cartItem['variant'];
                    $inCart = true;
                }
            }

            return ['variant' => $variant, 'in_cart' => $inCart, 'priced_from' => $digitalVariation['price']];
        }

        $variant = $this->getPossibleVariants($product, $colorNames)[0] ?? '';
        $storedVariant = collect($this->storedVariations($product))->where('type', $variant)->first();

        return [
            'variant' => $variant,
            'in_cart' => $storedVariant !== null,
            'priced_from' => $storedVariant === null ? null : $storedVariant['price'],
        ];
    }

    private function getPossibleVariants(Model $product, array $colorNames): array
    {
        $combinations = $this->getCombinations(array_map(
            static fn ($choice): array => (array) ($choice['options'] ?? []),
            json_decode($product['choice_options'], true) ?? [],
        ));

        $variants = [];

        foreach (json_decode($product['colors'], true) ?? [] as $color) {
            foreach ($combinations as $combination) {
                $variants[] = ($colorNames[$color] ?? null).'-'.implode('-', $combination);
            }
        }

        return $variants;
    }

    public function getShopProductList(
        array $requestData,
        ?int $sellerId,
        ?string $addedBy,
        ?string $currencyCode = null,
        int $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
    ): LengthAwarePaginatorContract {
        return $this->getStorefrontList(
            filters: [...$requestData, ...$this->getShopOfferProductIdFilters($requestData[self::FILTER_OFFER_TYPE] ?? null)],
            sortBy: $requestData[self::FILTER_SORT_BY] ?? null,
            sellerId: $sellerId,
            addedBy: $addedBy,
            currencyCode: $currencyCode,
            dataLimit: $dataLimit,
            page: $page,
        );
    }

    public function getShopFacets(?int $sellerId, ?string $addedBy, ?array $clearanceProductIds = null): array
    {
        $shopProducts = $this->query()
            ->active()
            ->when($addedBy === self::ADDED_BY_ADMIN, fn (Builder $builder) => $builder->where('added_by', $addedBy))
            ->when($sellerId && $addedBy === self::ADDED_BY_SELLER, fn (Builder $builder) => $builder->where(['added_by' => $addedBy, 'user_id' => $sellerId]))
            ->when($clearanceProductIds !== null, fn (Builder $builder) => $builder->whereIn('id', $clearanceProductIds));

        return [
            'category_ids' => $this->getDistinctCategoryIds(clone $shopProducts),
            'brand_ids' => (clone $shopProducts)->distinct()->pluck('brand_id')->all(),
            'rating_counts' => $this->getAverageRatingFloorCounts(clone $shopProducts),
        ];
    }

    private function getShopOfferProductIdFilters(?string $offerType): array
    {
        return match ($offerType) {
            self::OFFER_CLEARANCE_SALE, self::OFFER_DISCOUNTED => [
                self::FILTER_CLEARANCE_PRODUCT_IDS => $this->query()
                    ->whereHas('clearanceSale', fn (Builder $clearance) => $clearance->active())
                    ->pluck('id')
                    ->all(),
            ],
            self::OFFER_FEATURED_DEAL => [
                self::FILTER_FEATURED_DEAL_PRODUCT_IDS => $this->query()
                    ->whereHas('flashDealProducts.featureDeal', fn (Builder $deal) => $deal
                        ->whereDate('start_date', '<=', date('Y-m-d'))
                        ->whereDate('end_date', '>=', date('Y-m-d')))
                    ->pluck('id')
                    ->all(),
            ],
            default => [],
        };
    }

    private function getDistinctCategoryIds(Builder $query): array
    {
        $categoryIds = [];

        foreach ($query->distinct()->pluck('category_ids') as $encoded) {
            foreach (json_decode((string) $encoded, true) ?: [] as $category) {
                $categoryIds[] = $category['id'];
            }
        }

        return $categoryIds;
    }

    private function getAverageRatingFloorCounts(Builder $query): array
    {
        $ratingAverage = $this->ratingAverageSql();

        $productCounts = $query->toBase()
            ->selectRaw('FLOOR('.$ratingAverage.') as rating_floor, COUNT(*) as product_count')
            ->whereRaw($ratingAverage.' > 0')
            ->groupBy('rating_floor')
            ->pluck('product_count', 'rating_floor');

        $counts = [];

        foreach (range(1, 5) as $rating) {
            $counts['rating_'.$rating] = (int) ($productCounts[$rating] ?? 0);
        }

        return $counts;
    }

    public function getStorefrontFilters(array $input): array
    {
        $filters = [];

        foreach (self::STOREFRONT_FILTER_KEYS as $key) {
            $filters[$key] = $input[$key] ?? null;
        }

        if (! array_key_exists(self::FILTER_CATEGORY_IDS, $input)) {
            $filters[self::FILTER_SEARCH_CATEGORY_VALUE] = null;

            return $filters;
        }

        $filters[self::FILTER_CATEGORY_IDS] = array_filter(
            (array) $input[self::FILTER_CATEGORY_IDS],
            static fn ($value): bool => ! is_null($value) && $value != self::CATEGORY_ALL,
        );

        return $filters;
    }

    public function getStorefrontSearchKeyword(array $filters): ?string
    {
        $search = $filters[self::FILTER_SEARCH] ?? null;
        $name = $filters[self::FILTER_NAME] ?? null;
        $productName = $filters[self::FILTER_PRODUCT_NAME] ?? null;
        $dataFrom = $filters[self::FILTER_DATA_FROM] ?? null;

        if (! (($dataFrom === self::LIST_SEARCH && ! empty($search)) || ! empty($name) || ! empty($productName))) {
            return null;
        }

        return (string) ($search ?: ($productName ?? $name));
    }

    public function getStorefrontList(
        array $filters = [],
        ?string $sortBy = null,
        ?int $sellerId = null,
        ?string $addedBy = null,
        ?string $currencyCode = null,
        ?string $type = null,
        int $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
        bool $isRatingCounted = false,
    ): LengthAwarePaginatorContract {
        $isKeywordList = $this->getStorefrontSearchKeyword($filters) !== null;

        $products = $this->paginateListQuery(
            query: $this->getStorefrontListQuery($filters, $sortBy, $sellerId, $addedBy, $currencyCode, $type),
            dataLimit: $dataLimit,
            page: $page,
            isKeywordList: $isKeywordList,
            knownTotals: $this->getStorefrontKnownTotals(filters: $filters),
            matchFigures: $isKeywordList && $isRatingCounted ? $this->ratingBucketFigures() : [],
        );

        if ($products instanceof CappedTotalPaginator && $products->getMatchFigures() !== []) {
            $this->listedRatingCounts[$this->storefrontRatingCountScope($filters, $sortBy, $sellerId, $addedBy, $type).$currencyCode] = $products->getMatchFigures();
        }

        return $products;
    }

    public function getStorefrontRatingCounts(
        array $filters = [],
        ?string $sortBy = null,
        ?int $sellerId = null,
        ?string $addedBy = null,
        ?string $currencyCode = null,
        ?string $type = null,
    ): array {
        $scope = $this->storefrontRatingCountScope($filters, $sortBy, $sellerId, $addedBy, $type);
        $listedCounts = $this->listedRatingCounts[$scope.$currencyCode] ?? null;

        if ($listedCounts !== null) {
            return $listedCounts;
        }

        if (! $this->isStorefrontRatingCountCacheable($filters)) {
            return $this->countStorefrontRatingBuckets($filters, $sortBy, $sellerId, $addedBy, $currencyCode, $type);
        }

        return AppCache::rememberStale(
            group: self::STOREFRONT_RATING_COUNTS_CACHE_GROUPS,
            key: self::STOREFRONT_RATING_COUNTS_CACHE_KEY,
            params: ['scope' => $scope],
            build: fn (): array => $this->countStorefrontRatingBuckets($filters, $sortBy, $sellerId, $addedBy, $currencyCode, $type),
        );
    }

    private function storefrontRatingCountScope(array $filters, ?string $sortBy, ?int $sellerId, ?string $addedBy, ?string $type): string
    {
        return hash('xxh128', serialize([
            'module' => $this->businessModule(),
            'rating_source' => $this->ratingAverageSql(),
            'filters' => $this->withoutEmptyFilterValues($filters),
            'sort_by' => $sortBy,
            'seller_id' => $sellerId,
            'added_by' => $addedBy,
            'type' => $type,
            'match_limit' => $this->getStorefrontSearchKeyword($filters) !== null ? $this->getKeywordMatchLimit() : null,
        ]));
    }

    private function ratingBucketFigures(): array
    {
        $bucket = $this->ratingBucketSql(rating: $this->ratingAverageSql());

        return collect(self::RATING_BUCKETS)
            ->mapWithKeys(fn (int $rating): array => ['rating_'.$rating => "CASE WHEN ({$bucket}) = {$rating} THEN 1 ELSE 0 END"])
            ->all();
    }

    private function ratingBucketSql(string $rating): string
    {
        return str_replace(':rating', '('.$rating.')', self::RATING_BUCKET_EXPRESSION);
    }

    private function isStorefrontRatingCountCacheable(array $filters): bool
    {
        return empty($filters[self::FILTER_MIN_PRICE]) && empty($filters[self::FILTER_MAX_PRICE]);
    }

    private function withoutEmptyFilterValues(array $filters): array
    {
        $filters = array_map(
            fn (mixed $value): mixed => $value instanceof Builder ? $value->toRawSql() : $value,
            array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []),
        );

        ksort($filters);

        return $filters;
    }

    private function countStorefrontRatingBuckets(
        array $filters,
        ?string $sortBy,
        ?int $sellerId,
        ?string $addedBy,
        ?string $currencyCode,
        ?string $type,
    ): array {
        $ratingAverage = $this->ratingAverageSql();

        $listedRatings = $this->getStorefrontListQuery($filters, $sortBy, $sellerId, $addedBy, $currencyCode, $type)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->selectRaw($ratingAverage.' as rating_average')
            ->when(
                $this->getStorefrontSearchKeyword($filters) !== null,
                fn (QueryBuilder $rows) => $rows->limit($this->getKeywordMatchLimit() + 1),
                fn (QueryBuilder $rows) => $rows->whereRaw($ratingAverage.' > 0'),
            );

        $bucketCounts = DB::query()
            ->fromSub($listedRatings, 'rated_products')
            ->selectRaw($this->ratingBucketSql(rating: 'rating_average').' as rating_bucket, COUNT(*) as product_count')
            ->where('rating_average', '>', 0)
            ->groupBy('rating_bucket')
            ->pluck('product_count', 'rating_bucket');

        $counts = [];

        foreach (self::RATING_BUCKETS as $bucket) {
            $counts['rating_'.$bucket] = (int) ($bucketCounts[$bucket] ?? 0);
        }

        return $counts;
    }

    public function getRatingCounts(Collection|LengthAwarePaginatorContract $products): array
    {
        $counts = ['rating_1' => 0, 'rating_2' => 0, 'rating_3' => 0, 'rating_4' => 0, 'rating_5' => 0];

        foreach ($products as $product) {
            if (! isset($product->rating[0]['average'])) {
                continue;
            }

            $average = $product->rating[0]['average'];

            $bucket = match (true) {
                $average > 0 && $average < 2 => 1,
                $average >= 2 && $average < 3 => 2,
                $average >= 3 && $average < 4 => 3,
                $average >= 4 && $average < 5 => 4,
                $average == 5 => 5,
                default => null,
            };

            if ($bucket !== null) {
                $counts['rating_'.$bucket]++;
            }
        }

        return $counts;
    }

    private function getStorefrontListQuery(
        array $filters,
        ?string $sortBy,
        ?int $sellerId,
        ?string $addedBy,
        ?string $currencyCode,
        ?string $type,
    ): Builder {
        $query = $this->getStorefrontPriorityProducts(
            $this->buildStorefrontListQuery($filters, $sellerId, $addedBy, $currencyCode, $type),
            $filters,
            $sellerId,
            $addedBy,
        );

        $keepsRankedOrder = $sortBy === self::SORT_LATEST && in_array($filters[self::FILTER_DATA_FROM] ?? null, self::RANKED_LISTS, true);

        $this->applyStorefrontSort($query, $keepsRankedOrder ? null : $sortBy, $filters[self::FILTER_OFFER_TYPE] ?? null);

        $this->applyStorefrontRatingFilter($query, $filters[self::FILTER_RATING] ?? null);
        $this->applyStorefrontRatingBand($query, $filters[self::FILTER_RATING_BAND] ?? null);
        $this->applyIdTieBreak($query);

        return $query;
    }

    private function buildStorefrontListQuery(
        array $filters,
        ?int $sellerId,
        ?string $addedBy,
        ?string $currencyCode,
        ?string $type,
    ): Builder {
        $dataFrom = $filters[self::FILTER_DATA_FROM] ?? null;
        $offerType = $filters[self::FILTER_OFFER_TYPE] ?? null;
        $productType = $filters[self::FILTER_PRODUCT_TYPE] ?? null;
        $clearanceProductIds = $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? [];

        $query = $this->query()
            ->active()
            ->withReviewSummary()
            ->with([
                'category',
                'rating',
                'retailDetail',
                'seller.shop',
                'clearanceSale' => fn ($relation) => $relation->active()->with(['setup']),
            ])
            ->withAvg('reviews', 'rating')
            ->when($addedBy === self::ADDED_BY_ADMIN, fn (Builder $builder) => $builder->where(['added_by' => $addedBy]))
            ->when($sellerId && $addedBy === self::ADDED_BY_SELLER, fn (Builder $builder) => $builder->where(['added_by' => $addedBy, 'user_id' => $sellerId]))
            ->when(in_array($productType, [self::PRODUCT_TYPE_PHYSICAL, self::PRODUCT_TYPE_DIGITAL], true), fn (Builder $builder) => $builder->where(['product_type' => $productType]))
            ->withCount(['reviews' => fn ($relation) => $relation->active()])
            ->withSum(
                ['orderDetails as order_details_sum_qty' => fn (Builder $relation) => $relation->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)],
                'qty',
            );

        if ($type === self::OFFER_FLASH_DEALS && ! empty($filters[self::FILTER_FLASH_DEALS_ID])) {
            $query->whereIn('id', $filters[self::FILTER_FLASH_DEAL_PRODUCT_IDS] ?? []);
        }

        if ($dataFrom === self::LIST_BRAND && ! empty($filters[self::FILTER_BRAND_ID])) {
            $query->where('brand_id', $filters[self::FILTER_BRAND_ID]);
        }

        if (! empty($filters[self::FILTER_BRAND_IDS]) && is_array($filters[self::FILTER_BRAND_IDS])) {
            $query->whereIn('brand_id', $filters[self::FILTER_BRAND_IDS]);
        }

        $this->applyStorefrontSearchCategoryMatch($query, $filters[self::FILTER_SEARCH_CATEGORY_VALUE] ?? null);

        if ($offerType === self::OFFER_CLEARANCE_SALE) {
            $query->whereIn('id', $clearanceProductIds);
        }

        if ($this->hasCategoryTreeFilter($filters)) {
            $this->applyCategoryTreeMatch(query: $query, filters: $filters);
        }

        $this->applyStorefrontPublisherFilters($query, $filters);
        $this->applyStorefrontAuthorFilters($query, $filters);

        if ($offerType === self::OFFER_DISCOUNTED) {
            $this->applyDiscountedOrClearanceMatch(query: $query, clearanceProductIds: $clearanceProductIds);
        }

        if ($dataFrom === self::LIST_MOST_FAVORITE) {
            $this->whereWishlisted($query);
        }

        if ($dataFrom == self::LIST_LATEST || $dataFrom == '') {
            $query->orderBy('id', 'desc');
        }

        if (! empty($filters[self::FILTER_COLOR_IDS]) && is_array($filters[self::FILTER_COLOR_IDS])) {
            $query->where(function (Builder $inner) use ($filters): void {
                foreach ($filters[self::FILTER_COLOR_IDS] as $color) {
                    $inner->orWhere('colors', 'like', '%'.$color.'%');
                }
            });
        }

        if ($dataFrom === self::LIST_TOP_RATED) {
            $this->whereEverReviewed($query);
        }

        if ($dataFrom === self::LIST_BEST_SELLING) {
            $this->whereEverOrdered($query);
        }

        if ($offerType === self::OFFER_FEATURED_DEAL) {
            $query->whereIn('id', $filters[self::FILTER_FEATURED_DEAL_PRODUCT_IDS] ?? []);
        }

        if (! empty($filters[self::FILTER_NAME])) {
            $this->applyKeywordRelevanceOrder($query, (string) $filters[self::FILTER_NAME]);
        }

        $this->applyStorefrontKeywordMatch($query, $filters, $dataFrom);
        $this->applyStorefrontPriceRange($query, $filters, $currencyCode);

        if (($filters[self::FILTER_RATINGS] ?? null) != null) {
            $query->whereHas('rating');
        }

        return $query;
    }

    private function applyDiscountedOrClearanceMatch(Builder $query, array $clearanceProductIds): Builder
    {
        return $query->where(fn (Builder $outer) => $outer
            ->where(fn (Builder $inner) => $inner->where('discount', '!=', 0))
            ->orWhere(fn (Builder $inner) => $inner->whereIn('id', $clearanceProductIds)));
    }

    /**
     * @return array<int, array{0: Builder, 1: Closure}>
     */
    private function getStorefrontKnownTotals(array $filters): array
    {
        if (($filters[self::FILTER_OFFER_TYPE] ?? null) !== self::OFFER_DISCOUNTED) {
            return [];
        }

        $clearanceProductIds = $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? [];

        return [[
            $this->applyDiscountedOrClearanceMatch(query: $this->query()->active(), clearanceProductIds: $clearanceProductIds),
            fn (): int => $this->getCachedDiscountedCount(clearanceProductIds: $clearanceProductIds),
        ]];
    }

    private function applyStorefrontSearchCategoryMatch(Builder $query, mixed $searchCategoryValue): void
    {
        if (empty($searchCategoryValue) || $searchCategoryValue === self::CATEGORY_ALL) {
            return;
        }

        $query->where(fn (Builder $outer) => $outer
            ->where('category_id', $searchCategoryValue)
            ->orWhere('sub_category_id', $searchCategoryValue)
            ->orWhere('sub_sub_category_id', $searchCategoryValue));
    }

    public function hasCategoryTreeFilter(array $filters): bool
    {
        $dataFrom = $filters[self::FILTER_DATA_FROM] ?? null;
        $hasSingleCategory = ($filters[self::FILTER_CATEGORY_ID] ?? null)
            || ($filters[self::FILTER_SUB_CATEGORY_ID] ?? null)
            || ($filters[self::FILTER_SUB_SUB_CATEGORY_ID] ?? null);

        return ($dataFrom === self::LIST_CATEGORY && $hasSingleCategory)
            || (! empty($filters[self::FILTER_CATEGORY_IDS]) && is_array($filters[self::FILTER_CATEGORY_IDS]));
    }

    private function applyCategoryTreeMatch(Builder $query, array $filters): void
    {
        $categoryIdsByColumn = array_filter([
            'category_id' => $filters[self::FILTER_TREE_CATEGORY_IDS] ?? [],
            'sub_category_id' => $filters[self::FILTER_TREE_SUB_CATEGORY_IDS] ?? [],
            'sub_sub_category_id' => $filters[self::FILTER_TREE_SUB_SUB_CATEGORY_IDS] ?? [],
        ]);

        if ($categoryIdsByColumn === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where(function (Builder $tree) use ($categoryIdsByColumn): void {
            foreach ($categoryIdsByColumn as $column => $categoryIds) {
                $tree->orWhereIn($tree->qualifyColumn($column), $categoryIds);
            }
        });
    }

    private function getCategoryTreeProductIds(array $filters, ?int $sellerId, ?string $addedBy): array
    {
        $columns = [
            'category_id' => $filters[self::FILTER_TREE_CATEGORY_IDS] ?? [],
            'sub_category_id' => $filters[self::FILTER_TREE_SUB_CATEGORY_IDS] ?? [],
            'sub_sub_category_id' => $filters[self::FILTER_TREE_SUB_SUB_CATEGORY_IDS] ?? [],
        ];

        $productIds = [];

        foreach ($columns as $column => $categoryIds) {
            if ($categoryIds === []) {
                continue;
            }

            $productIds = array_merge($productIds, $this->query()
                ->whereIn($column, $categoryIds)
                ->when($addedBy === self::ADDED_BY_ADMIN, fn (Builder $builder) => $builder->where(['added_by' => $addedBy]))
                ->when($sellerId && $addedBy === self::ADDED_BY_SELLER, fn (Builder $builder) => $builder->where(['added_by' => $addedBy, 'user_id' => $sellerId]))
                ->when(in_array($filters[self::FILTER_PRODUCT_TYPE] ?? null, [self::PRODUCT_TYPE_PHYSICAL, self::PRODUCT_TYPE_DIGITAL], true), fn (Builder $builder) => $builder->where(['product_type' => $filters[self::FILTER_PRODUCT_TYPE]]))
                ->pluck('id')
                ->toArray());
        }

        return $productIds;
    }

    private function applyStorefrontPublisherFilters(Builder $query, array $filters): void
    {
        $publishingHouseId = $filters[self::FILTER_PUBLISHING_HOUSE_ID] ?? null;

        if ($publishingHouseId != '' && $publishingHouseId != 0) {
            $query->whereHas(
                'digitalProductPublishingHouse',
                fn (Builder $inner) => $inner->where('publishing_house_id', $publishingHouseId),
            );
        }

        if ($publishingHouseId != '' && $publishingHouseId == 0) {
            $query->where(['product_type' => self::PRODUCT_TYPE_DIGITAL])
                ->whereNotIn('id', $filters[self::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS] ?? []);
        }

        $publishingHouseIds = $filters[self::FILTER_PUBLISHING_HOUSE_IDS] ?? null;

        if (empty($publishingHouseIds)) {
            return;
        }

        $query->where(['product_type' => self::PRODUCT_TYPE_DIGITAL])->where(fn (Builder $inner) => $inner
            ->whereIn('id', $filters[self::FILTER_SELECTED_PUBLISHER_PRODUCT_IDS] ?? [])
            ->when(in_array(0, $publishingHouseIds), fn (Builder $builder) => $builder
                ->orWhereIn('id', $this->unattachedDigitalIdQuery($filters[self::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS] ?? []))));
    }

    private function applyStorefrontAuthorFilters(Builder $query, array $filters): void
    {
        $authorId = $filters[self::FILTER_AUTHOR_ID] ?? null;

        if ($authorId != '' && $authorId != 0) {
            $query->whereHas(
                'digitalProductAuthors',
                fn (Builder $inner) => $inner->where('author_id', $authorId),
            );
        }

        if ($authorId != '' && $authorId == 0) {
            $query->where(['product_type' => self::PRODUCT_TYPE_DIGITAL])
                ->whereNotIn('id', $filters[self::FILTER_ATTACHED_AUTHOR_PRODUCT_IDS] ?? []);
        }

        $authorIds = $filters[self::FILTER_AUTHOR_IDS] ?? null;

        if (empty($authorIds) || ! is_array($authorIds)) {
            return;
        }

        $query->where(['product_type' => self::PRODUCT_TYPE_DIGITAL])->where(fn (Builder $inner) => $inner
            ->whereIn('id', $filters[self::FILTER_SELECTED_AUTHOR_PRODUCT_IDS] ?? [])
            ->when(in_array(0, $authorIds), fn (Builder $builder) => $builder
                ->orWhereIn('id', $this->unattachedDigitalIdQuery($filters[self::FILTER_ATTACHED_AUTHOR_PRODUCT_IDS] ?? []))));
    }

    private function unattachedDigitalIdQuery(array|Builder $attachedProductIds): Builder
    {
        return $this->query()
            ->active()
            ->where(['product_type' => self::PRODUCT_TYPE_DIGITAL])
            ->whereNotIn('id', $attachedProductIds)
            ->select('id');
    }

    private function applyStorefrontKeywordMatch(Builder $query, array $filters, ?string $dataFrom): void
    {
        $search = $filters[self::FILTER_SEARCH] ?? null;
        $name = $filters[self::FILTER_NAME] ?? null;
        $productName = $filters[self::FILTER_PRODUCT_NAME] ?? null;

        if (! (($dataFrom === self::LIST_SEARCH && ! empty($search)) || ! empty($name) || ! empty($productName))) {
            return;
        }

        $keyword = (string) ($search ?: ($productName ?? $name));

        $this->applyListSearchMatch($query, $keyword, $filters);
        $this->applyKeywordRelevanceOrder($query, $keyword);
    }

    private function applyKeywordRelevanceOrder(Builder $query, string $keyword): void
    {
        $searchKeyword = $this->normalizeSearchKeyword($keyword);

        if ($searchKeyword === '') {
            $query->orderBy($query->qualifyColumn('name'));

            return;
        }

        $query->orderByRaw(
            'CASE WHEN name LIKE ? THEN 1 ELSE 2 END, LOCATE(?, name), name',
            ["%{$searchKeyword}%", $searchKeyword],
        );
    }

    private function applyStorefrontPriceRange(Builder $query, array $filters, ?string $currencyCode): void
    {
        $minPrice = $filters[self::FILTER_MIN_PRICE] ?? null;
        $maxPrice = $filters[self::FILTER_MAX_PRICE] ?? null;

        if ($minPrice != null && $minPrice > 0) {
            $query->where(self::DISCOUNTED_UNIT_PRICE_COLUMN, '>=', Convert::usdPaymentModule($minPrice, $currencyCode));
        }

        if ($maxPrice != null) {
            $query->where(self::DISCOUNTED_UNIT_PRICE_COLUMN, '<=', Convert::usdPaymentModule($maxPrice, $currencyCode));
        }
    }

    private function applyListSearchMatch(Builder $query, string $keyword, array $filters): void
    {
        $terms = explode(' ', $keyword);
        $visibleMatchScope = fn (): Builder => $this->searchPriorityIdQuery($this->applyKeywordProductFilters(query: $this->query()->active(), filters: $filters));

        if (getDefaultLanguage() === getSystemDefaultLanguage() && $this->hasNameOrTagMatch(scope: $visibleMatchScope, keyword: $keyword, terms: $terms)) {
            $this->applySearchPriorityFilters(query: $query);
            $this->applyNameOrTagMatch(query: $this->applyKeywordProductFilters(query: $query, filters: $filters), keyword: $keyword, terms: $terms);

            return;
        }

        $translatedMatchIdQuery = $this->searchPriorityIdQuery($this->query()->whereIn('id', $this->unionIdQuery(
            $this->translatedIdQuery(searchValue: $keyword)->select('translationable_id as id')->toBase(),
            $this->tagMatchedProductIdQuery([$keyword]),
        )));

        $query->whereIn('id', $this->unionIdQuery(
            $this->applyNameOrTagMatch(query: $visibleMatchScope(), keyword: $keyword, terms: $terms)->toBase(),
            $translatedMatchIdQuery->toBase(),
        ));
    }

    private function applyKeywordProductFilters(Builder $query, array $filters): Builder
    {
        $authorProductIds = $filters[self::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS] ?? [];
        $publisherProductIds = $filters[self::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS] ?? [];

        return $query
            ->when($authorProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $authorProductIds))
            ->when($publisherProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $publisherProductIds));
    }

    private function applyNameOrTagMatch(Builder $query, string $keyword, array $terms): Builder
    {
        if (! $this->isFulltextNameMatched(keyword: $keyword, terms: $terms)) {
            $matchedIds = $this->getBoundedNameOrTagMatchedIds(keyword: $keyword, terms: $terms);

            return $matchedIds === null
                ? $this->capMatchesInNameOrder(query: $query->where(fn (Builder $match) => $this->applyInsideWordNameOrTagMatch(query: $match, keyword: $keyword, terms: $terms)))
                : $query->whereIntegerInRaw($query->qualifyColumn('id'), $matchedIds);
        }

        $tagTerms = $this->tagSearchTerms(keyword: $keyword, terms: $terms);

        if (! $this->hasTagMatch(terms: $tagTerms)) {
            return $query->where(fn (Builder $inner) => $this->applyNameSearch($inner, $keyword, $terms));
        }

        return $query->whereIn($query->qualifyColumn('id'), $this->unionIdQuery(
            $this->nameMatchedIdQuery(keyword: $keyword, terms: $terms, isInsideWordMatch: false),
            $this->tagMatchedProductIdQuery($tagTerms),
        ));
    }

    private function hasNameOrTagMatch(Closure $scope, string $keyword, array $terms): bool
    {
        $scopeKey = hash('xxh128', $this->nameMatchScope(keyword: $keyword, terms: $terms).$scope()->toRawSql());

        return $this->visibleNameOrTagMatches[$scopeKey] ??= $this->findVisibleNameOrTagMatch(scope: $scope, keyword: $keyword, terms: $terms);
    }

    private function findVisibleNameOrTagMatch(Closure $scope, string $keyword, array $terms): bool
    {
        if ($this->isFulltextNameSearch(searchValue: $keyword, terms: $terms)
            && $scope()->where(fn (Builder $inner) => $this->applyNameSearch($inner, $keyword, $terms))->exists()) {
            return $this->fulltextNameMatches[$this->nameMatchScope(keyword: $keyword, terms: $terms)] = true;
        }

        if (! $this->isFulltextNameMatched(keyword: $keyword, terms: $terms)) {
            return $this->applyNameOrTagMatch(query: $scope(), keyword: $keyword, terms: $terms)->exists();
        }

        $tagTerms = $this->tagSearchTerms(keyword: $keyword, terms: $terms);

        return $this->hasTagMatch(terms: $tagTerms) && $scope()->whereIn('products.id', $this->tagMatchedProductIdQuery($tagTerms))->exists();
    }

    private function hasTagMatch(array $terms): bool
    {
        return $this->tagMatches[hash('xxh128', serialize($terms))] ??= $this->tagMatchedProductIdQuery($terms)->exists();
    }

    private function tagSearchTerms(string $keyword, array $terms): array
    {
        return $terms === [] ? [$keyword] : $terms;
    }

    private function applyInsideWordNameOrTagMatch(Builder $query, string $keyword, array $terms): void
    {
        $this->applyNameSearch($query, $keyword, $terms, isInsideWordMatch: true);

        $query->orWhereHas('tags', fn (Builder $tag) => $this->applyTagTermsMatch(query: $tag, terms: $this->tagSearchTerms(keyword: $keyword, terms: $terms)));
    }

    /**
     * @return array<int, int>|null
     */
    private function getBoundedNameOrTagMatchedIds(string $keyword, array $terms): ?array
    {
        $bound = $this->getKeywordMatchLimit();
        $scope = hash('xxh128', serialize(['module' => $this->businessModule(), 'keyword' => $keyword, 'terms' => $terms, 'driver' => config('search.driver'), 'bound' => $bound]));

        if (! array_key_exists($scope, $this->nameOrTagMatchedIds)) {
            $packedIds = AppCache::rememberStale(
                group: self::SEARCH_SLICE_CACHE_GROUPS,
                key: self::BOUNDED_NAME_OR_TAG_MATCH_CACHE_KEY,
                params: ['scope' => $scope],
                build: fn (): ?string => $this->packBoundedNameOrTagMatchedIds(keyword: $keyword, terms: $terms, bound: $bound),
            );

            $this->nameOrTagMatchedIds[$scope] = $packedIds === null ? null : $this->unpackIds(packedIds: $packedIds);
        }

        return $this->nameOrTagMatchedIds[$scope];
    }

    private function packBoundedNameOrTagMatchedIds(string $keyword, array $terms, int $bound): ?string
    {
        $nameMatchedIds = $this->nameMatchedIdQuery(keyword: $keyword, terms: $terms, isInsideWordMatch: true)->limit($bound + 1)->pluck('id');

        if ($nameMatchedIds->count() > $bound) {
            return null;
        }

        $matchedIds = $nameMatchedIds
            ->merge($this->tagMatchedProductIdQuery($this->tagSearchTerms(keyword: $keyword, terms: $terms))->distinct()->limit($bound + 1)->pluck('id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return count($matchedIds) > $bound ? null : $this->packIds(ids: $matchedIds);
    }

    private function tagMatchedProductIdQuery(array $terms): QueryBuilder
    {
        $tags = $this->model->tags();
        $tag = $tags->getRelated();

        return $tags->newPivotStatement()
            ->select($tags->getQualifiedForeignPivotKeyName().' as id')
            ->whereIn($tags->getQualifiedRelatedPivotKeyName(), $tag->newQuery()
                ->select($tag->getQualifiedKeyName())
                ->where(fn (Builder $group) => $this->applyTagTermsMatch(query: $group, terms: $terms)));
    }

    private function applyTagTermsMatch(Builder $query, array $terms): void
    {
        foreach ($terms as $term) {
            $query->where('tag', 'like', "%{$term}%");
        }
    }

    private function unionIdQuery(QueryBuilder $firstIdQuery, QueryBuilder ...$otherIdQueries): QueryBuilder
    {
        foreach ($otherIdQueries as $otherIdQuery) {
            $firstIdQuery->unionAll($otherIdQuery);
        }

        return DB::query()->fromSub($firstIdQuery, 'matched_products')->select('matched_products.id');
    }

    private function searchPriorityIdQuery(Builder $query): Builder
    {
        return $this->applySearchPriorityFilters(query: $query)->select('products.id');
    }

    private function applySearchPriorityFilters(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::SEARCH_PRIORITY_SETTING);

        if ($priority !== null) {
            $this->applyPriorityFilters($query, $priority);
        }

        return $query;
    }

    private function getStorefrontPriorityProducts(Builder $query, array $filters, ?int $sellerId, ?string $addedBy): Builder
    {
        $dataFrom = $filters[self::FILTER_DATA_FROM] ?? null;
        $offerType = $filters[self::FILTER_OFFER_TYPE] ?? null;

        if ($dataFrom === self::LIST_CATEGORY) {
            $this->applyCategoryPriority($query);

            return $query;
        }

        if ($dataFrom === self::LIST_TOP_RATED) {
            return $this->getTopRatedPriorityProducts($query);
        }

        if ($dataFrom === self::LIST_BEST_SELLING) {
            return $this->getBestSellingPriorityProducts($query);
        }

        if ($dataFrom === self::LIST_FEATURED) {
            return $this->getFeaturedPriorityProducts($query);
        }

        if ($dataFrom === self::LIST_MOST_FAVORITE) {
            return $query->withCount('wishList')
                ->orderBy($this->sortColumn('wish_list_count'), 'desc')
                ->orderBy('id');
        }

        if ($offerType === self::OFFER_FEATURED_DEAL) {
            return $this->getFeaturedDealPriorityProducts($query);
        }

        if ($dataFrom === self::LIST_SEARCH) {
            return $this->getSearchPriorityProducts($query, (string) ($filters[self::FILTER_NAME] ?? ''));
        }

        if ($offerType === self::OFFER_CLEARANCE_SALE) {
            return $this->getClearancePriorityProducts($query);
        }

        if ($offerType === self::OFFER_FLASH_DEALS) {
            return $this->getFlashDealPriorityProducts($query);
        }

        if ($sellerId && $addedBy) {
            return $this->getVendorPriorityProducts($query);
        }

        return $query;
    }

    private function getFeaturedPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::FEATURED_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query)
            ->whereHas('retailDetail', fn (Builder $detail) => $this->whereFeaturedFlagSet($detail));

        if ($priority === null) {
            return $query->orderByDesc('products.id');
        }

        $this->applyPriorityOrderingAfterExistingOrder($query, $priority);

        return $query;
    }

    private function getTopRatedPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::TOP_RATED_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query);

        if ($priority === null) {
            return $this->orderByHighestRating($query);
        }

        $this->applyPriorityOrderingAfterExistingOrder($query, $priority);

        return $query;
    }

    private function getBestSellingPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::BEST_SELLING_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query);

        if ($priority === null) {
            return $query->orderByDesc($this->sortColumn(self::SOLD_QUANTITY_COLUMN));
        }

        $this->applyPriorityOrderingAfterExistingOrder($query, $priority);

        return $query;
    }

    private function getNewArrivalPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::NEW_ARRIVAL_PRIORITY_SETTING);

        if ($priority === null) {
            return $query->orderByDesc($this->sortColumn('order_details_count'));
        }

        $this->applyNewArrivalDuration($query, $priority);
        $this->applyPriorityOrderingAfterExistingOrder($query, $priority);

        return $query;
    }

    private function getFeaturedDealPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::FEATURED_DEAL_PRIORITY_SETTING);
        $runningDeal = fn ($deal) => $deal
            ->whereDate('start_date', '<=', date('Y-m-d'))
            ->whereDate('end_date', '>=', date('Y-m-d'));

        $query->with([
            'seller.shop',
            'flashDealProducts.featureDeal' => $runningDeal,
        ])
            ->whereHas('flashDealProducts.featureDeal', $runningDeal);

        $this->withMissingPriorityFigures(query: $query);

        if ($priority === null) {
            return $query->orderByDesc('products.id');
        }

        $this->applyPriorityOrdering($query, $priority);

        return $query->with(['flashDealProducts.flashDeal'])
            ->afterQuery(fn (Collection $products): Collection => $this->stampFeaturedDealStatus($products));
    }

    private function stampFeaturedDealStatus(Collection $products): Collection
    {
        foreach ($products as $product) {
            $flashDealStatus = 0;
            $flashDealEndDate = 0;
            $flashDealEndAt = null;

            foreach ($product->flashDealProducts as $dealProduct) {
                $flashDealStatus = $dealProduct->flashDeal ? 1 : $flashDealStatus;
                $flashDealEndDate = isset($dealProduct->flashDeal->end_date)
                    ? date('Y-m-d H:i:s', strtotime($dealProduct->flashDeal->end_date))
                    : $flashDealEndDate;
                $flashDealEndAt = $dealProduct->flashDeal?->end_at ?? $flashDealEndAt;
            }

            $product['flash_deal_status'] = $flashDealStatus;
            $product['flash_deal_end_date'] = $flashDealEndDate;
            $product['flash_deal_end_at'] = $flashDealEndAt;
        }

        return $products;
    }

    private function withMissingPriorityFigures(Builder $query, array $countedRelations = self::PRIORITY_COUNTED_RELATIONS): Builder
    {
        $selectedAliases = $this->getSelectAliases(query: $query->getQuery());
        $missingCounts = array_values(array_filter(
            $countedRelations,
            fn (string $relation): bool => ! in_array(Str::snake($relation.'Count'), $selectedAliases, true),
        ));

        if ($missingCounts !== []) {
            $query->withCount($missingCounts);
        }

        if (! in_array(self::REVIEW_AVERAGE_ALIAS, $selectedAliases, true)) {
            $query->withAvg('reviews', 'rating');
        }

        return $query;
    }

    private function getFlashDealPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::FLASH_DEAL_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query, countedRelations: self::FLASH_DEAL_COUNTED_RELATIONS);

        if ($priority !== null) {
            $this->applyPriorityOrdering($query, $priority);
        }

        return $query;
    }

    private function getClearancePriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::CLEARANCE_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query);

        if ($priority === null) {
            return $query;
        }

        $vendorPriority = getWebConfig(name: self::CLEARANCE_VENDOR_PRIORITY_SETTING);
        $isSortedByExpiration = ($priority['sort_by'] ?? null) === StockClearanceProductService::SORT_CLEARANCE_EXPIRATION;

        if ($isSortedByExpiration) {
            $query->whereHas('clearanceSale.setup', fn (Builder $setup) => $setup->where('duration_end_date', '>=', now()));
        }

        $this->applyPriorityOrdering(
            $query,
            $priority,
            function (Builder $ordered) use ($vendorPriority, $isSortedByExpiration): void {
                if (! empty($vendorPriority)) {
                    $this->orderByClearanceVendorPriority($ordered, array_values((array) $vendorPriority));
                }

                if ($isSortedByExpiration) {
                    $this->orderByClearanceExpiration($ordered);
                }
            },
        );

        return $query;
    }

    private function orderByClearanceVendorPriority(Builder $query, array $shopIds): void
    {
        $query->withAggregate(
            [self::CLEARANCE_SHOP_ALIAS_RELATION => fn ($clearance) => $clearance->active()],
            'shop_id',
        );

        $placeholders = implode(', ', array_fill(0, count($shopIds), '?'));

        $query->orderByRaw('GREATEST(FIELD('.self::CLEARANCE_SHOP_ALIAS.", {$placeholders}) - 1, 0)", $shopIds);
    }

    private function orderByClearanceExpiration(Builder $query): void
    {
        $query->withAggregate(
            [self::CLEARANCE_END_DATE_ALIAS_RELATION => fn ($clearance) => $clearance->active()->join(
                'stock_clearance_setups as clearance_setup',
                'clearance_setup.id',
                '=',
                'stock_clearance_products.setup_id',
            )],
            'clearance_setup.duration_end_date',
        );

        $query->orderBy(self::CLEARANCE_END_DATE_ALIAS);
    }

    private function getVendorPriorityProducts(Builder $query): Builder
    {
        $priority = $this->getCustomPriority(self::VENDOR_LIST_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query);

        if ($priority === null) {
            return $query->orderByDesc('products.id');
        }

        $this->applyPriorityOrdering($query, $priority);

        return $query;
    }

    private function getSearchPriorityProducts(Builder $query, string $keyword): Builder
    {
        $priority = $this->getCustomPriority(self::SEARCH_PRIORITY_SETTING);

        $this->withSearchAggregates($query);

        $this->applyKeywordRelevanceOrder($query, $keyword);

        if ($priority !== null) {
            $this->applyPriorityOrdering($query, $priority);
        }

        return $query;
    }

    private function applyPriorityOrdering(Builder $query, array $priority, ?Closure $rankBeforeSortBy = null): void
    {
        $this->applyPriorityFilters($query, $priority);

        $this->prependOrders(
            $query,
            function (Builder $ordered) use ($priority, $rankBeforeSortBy): void {
                $this->applyPriorityPlacementOrder($ordered, $priority);

                if ($rankBeforeSortBy !== null) {
                    $rankBeforeSortBy($ordered);
                }

                $this->applyPrioritySortColumn($ordered, $priority['sort_by'] ?? null);
            },
        );

        $this->applyIdTieBreak($query);
    }

    private function applyPriorityOrderingAfterExistingOrder(Builder $query, array $priority): void
    {
        $this->applyPriorityFilters($query, $priority);

        $this->prependOrders(
            $query,
            function (Builder $ordered) use ($priority): void {
                $this->applyPriorityPlacementOrder($ordered, $priority);
            },
        );

        $this->applyPrioritySortColumn($query, $priority['sort_by'] ?? null);
        $this->applyIdTieBreak($query);
    }

    private function applyPriorityFilters(Builder $query, array $priority): void
    {
        $minimumRatingPoint = $priority['minimum_rating_point'] ?? null;

        $this->applyTemporaryCloseHide($query, $priority['temporary_close_sorting'] ?? null);

        if (($priority['out_of_stock_product'] ?? null) === self::PRIORITY_HIDE) {
            $this->applyInStockOnly($query);
        }

        if (in_array($minimumRatingPoint, self::MINIMUM_RATING_POINTS, true)) {
            $query->where($this->sortColumn('reviews_avg_rating'), '>=', (float) $minimumRatingPoint);
        }
    }

    private function applyPriorityPlacementOrder(Builder $query, array $priority): void
    {
        if (($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_DESC) {
            $query->orderByRaw($this->shopTemporaryCloseExpression());
        }

        if (($priority['out_of_stock_product'] ?? null) === self::PRIORITY_DESC) {
            $query->orderByRaw($this->inStockSortExpression());
        }
    }

    private function applyPrioritySortColumn(Builder $query, ?string $sortBy): void
    {
        match ($sortBy) {
            'latest_created' => $query->orderByDesc('products.id'),
            'first_created' => $query->orderBy('products.id'),
            'most_order' => $query->orderByDesc($this->sortColumn('order_details_count')),
            'reviews_count' => $query->orderByDesc($this->sortColumn('reviews_count')),
            'rating' => $query->orderByDesc($this->sortColumn('reviews_avg_rating'))->orderByDesc($this->sortColumn('reviews_count')),
            'a_to_z' => $query->orderBy('products.name'),
            'z_to_a' => $query->orderByDesc('products.name'),
            default => null,
        };
    }

    private function prependOrders(Builder $query, Closure $applyOrders): void
    {
        $baseQuery = $query->getQuery();
        $existingOrders = $baseQuery->orders ?? [];
        $existingBindings = $baseQuery->bindings['order'];

        $baseQuery->orders = null;
        $baseQuery->bindings['order'] = [];

        $applyOrders($query);

        $baseQuery->orders = [...($baseQuery->orders ?? []), ...$existingOrders];
        $baseQuery->bindings['order'] = [...$baseQuery->bindings['order'], ...$existingBindings];
    }

    private function applyIdTieBreak(Builder $query): void
    {
        $lastOrder = Arr::last($query->getQuery()->orders ?? []);

        $isAlreadyBrokenById = in_array($lastOrder['column'] ?? null, ['id', 'products.id'], true)
            && ($lastOrder['direction'] ?? null) === 'desc';

        if (! $isAlreadyBrokenById) {
            $query->orderByDesc('products.id');
        }
    }

    private function applyStorefrontSort(Builder $query, ?string $sortBy, ?string $offerType): void
    {
        if (! $sortBy) {
            return;
        }

        if ($offerType === self::OFFER_CLEARANCE_SALE && $sortBy === self::SORT_LATEST) {
            $query->whereHas('clearanceSale', fn (Builder $clearance) => $clearance->active());
        }

        $this->prependOrders($query, fn (Builder $ordered) => match ($sortBy) {
            self::SORT_LATEST => $ordered->orderByDesc('products.id'),
            self::SORT_PRICE_LOW_HIGH => $ordered->orderBy($ordered->qualifyColumn(self::DISCOUNTED_UNIT_PRICE_COLUMN)),
            self::SORT_PRICE_HIGH_LOW => $ordered->orderByDesc($ordered->qualifyColumn(self::DISCOUNTED_UNIT_PRICE_COLUMN)),
            self::SORT_NAME_A_TO_Z => $ordered->orderBy('products.name'),
            self::SORT_NAME_Z_TO_A => $ordered->orderByDesc('products.name'),
            self::SORT_RATING_LOW_HIGH => $ordered->orderBy($this->sortColumn('reviews_avg_rating'))->orderBy($this->sortColumn('reviews_count')),
            self::SORT_RATING_HIGH_LOW => $ordered->orderByDesc($this->sortColumn('reviews_avg_rating'))->orderByDesc($this->sortColumn('reviews_count')),
            default => null,
        });
    }

    private function applyStorefrontRatingFilter(Builder $query, mixed $rating): void
    {
        if ($rating == null) {
            return;
        }

        $query->whereIn(DB::raw('FLOOR(COALESCE('.$this->ratingAverageSql().', 0))'), (array) $rating);
    }

    private function ratingAverageSql(): string
    {
        $averageRating = $this->sortColumn('reviews_avg_rating');

        return $averageRating instanceof Expression
            ? (string) $averageRating->getValue($this->query()->getQuery()->getGrammar())
            : 'products.'.$averageRating;
    }

    private function applyStorefrontRatingBand(Builder $query, mixed $ratingBand): void
    {
        if (! is_numeric($ratingBand)) {
            return;
        }

        $lowerBound = (float) $ratingBand;
        $average = 'COALESCE('.$this->ratingAverageSql().', 0)';

        $query->whereRaw("{$average} >= ? and {$average} < ?", [$lowerBound, $lowerBound + 1]);
    }

    public function getPrioritySectionList(
        string $section,
        int|string $dataLimit,
        int $page = 1,
        ?array $productIds = null,
        ?array $relations = null,
        bool $isIdOnly = false,
    ): LengthAwarePaginatorContract {
        if ($productIds === []) {
            return $this->stampFlashDealStatus(new LengthAwarePaginator(
                items: Collection::make(),
                total: 0,
                perPage: $dataLimit === 'all' ? 1 : (int) $dataLimit,
                currentPage: $page,
                options: ['path' => Paginator::resolveCurrentPath()],
            ));
        }

        $query = match ($section) {
            self::SECTION_FEATURED => $this->getFeaturedPriorityProducts($this->sectionCardQuery($relations)),
            self::SECTION_TOP_RATED => $this->getTopRatedPriorityProducts($this->whereEverReviewed($this->rankedSectionQuery($relations))),
            self::SECTION_BEST_SELLING => $this->getBestSellingPriorityProducts($this->whereEverOrdered($this->rankedSectionQuery($relations))),
            self::SECTION_NEW_ARRIVAL => $this->getNewArrivalPriorityProducts(
                $this->sectionCardQuery($relations)->withAvg('reviews', 'rating')->withCount(['reviews', 'orderDetails']),
            ),
            self::SECTION_CLEARANCE => $this->getClearancePriorityProducts(
                $this->sectionCardQuery($relations)->whereHas('clearanceSale', fn (Builder $clearance) => $clearance->active()),
            ),
            self::SECTION_FEATURED_DEAL => $this->getFeaturedDealPriorityProducts($this->sectionCardQuery($relations)),
            default => throw new InvalidArgumentException("Unknown priority section [{$section}]."),
        };

        $query->when($productIds !== null, fn (Builder $builder) => $builder->whereIn('products.id', $productIds))
            ->when($isIdOnly, fn (Builder $builder) => $builder->withoutGlobalScope('translate'));

        $this->applyIdTieBreak($query);

        if ($dataLimit !== 'all') {
            return $this->stampFlashDealStatus($this->paginateListQuery(query: $query, dataLimit: $dataLimit, page: $page));
        }

        $products = $query->get();

        return $this->stampFlashDealStatus(new LengthAwarePaginator(
            items: $products,
            total: $products->count(),
            perPage: max($products->count(), 1),
            currentPage: 1,
            options: ['path' => Paginator::resolveCurrentPath()],
        ));
    }

    public function getCachedFeaturedDealList(string $locale): Collection
    {
        $products = AppCache::remember(
            group: [...self::ACTIVE_PRODUCT_CACHE_GROUPS, CacheGroup::PROMOTIONS],
            key: self::FEATURED_DEAL_LIST_CACHE_KEY,
            params: ['locale' => $locale],
            build: fn (): Collection => $this->getPrioritySectionList(section: self::SECTION_FEATURED_DEAL, dataLimit: 'all')->getCollection(),
        );

        return $this->stampFlashDealStatus(ClearanceSaleVisibility::hideExpired($products));
    }

    public function getCachedSectionList(
        string $section,
        array $filters = [],
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
        bool $withReviewRows = true,
    ): Collection|LengthAwarePaginatorContract {
        if ($dataLimit !== 'all' && $section === self::SECTION_JUST_FOR_YOU) {
            return $this->getJustForYouFromCandidatePool(filters: $filters, dataLimit: (int) $dataLimit, page: $page);
        }

        if ($dataLimit !== 'all' && $section === self::SECTION_SEARCH) {
            return $this->getCachedSearchSection(filters: $filters, dataLimit: (int) $dataLimit, page: $page);
        }

        $isCacheable = in_array($section, self::CACHEABLE_SECTIONS, true)
            && ($section !== self::SECTION_CATEGORY || array_keys($filters) === [self::FILTER_CATEGORY_ID]);

        if ($dataLimit === 'all' || ! $isCacheable) {
            return $this->getSectionList(section: $section, filters: $filters, dataLimit: $dataLimit, page: $page);
        }

        $slice = AppCache::rememberStale(
            group: self::ACTIVE_PRODUCT_CACHE_GROUPS,
            key: self::SECTION_IDS_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'section' => $section === self::SECTION_MOST_SEARCHED ? self::SECTION_BEST_SELLING : $section,
                'category_id' => $section === self::SECTION_CATEGORY ? (int) $filters[self::FILTER_CATEGORY_ID] : null,
                'limit' => $dataLimit,
                'page' => $page,
            ],
            build: fn (): array => AppCache::warm(function () use ($section, $filters, $dataLimit, $page): array {
                $products = $this->getSectionList(section: $section, filters: $filters, dataLimit: $dataLimit, page: $page);

                return ['ids' => array_map(fn (Model $product): int => (int) $product->id, $products->items()), 'total' => $products->total()];
            }),
        );

        $products = $this->hydrateProducts(ids: $slice['ids'], relations: match (true) {
            $section === self::SECTION_CATEGORY => $this->categorySectionRelations(),
            in_array($section, self::RANKED_SECTIONS, true) => $this->rankedSectionRelations(),
            default => $this->sectionCardRelations(),
        }, withReviewRows: $withReviewRows);

        if (in_array($section, self::RANKED_SECTIONS, true)) {
            $this->countLoadedReviews($products);
        }

        return $this->rebuildSectionPaginator(products: $products, total: $slice['total'], dataLimit: (int) $dataLimit, page: $page);
    }

    public function getCachedPrioritySectionList(
        string $section,
        int|string $dataLimit,
        int $page = 1,
        ?array $productIds = null,
        ?array $relations = null,
        bool $withReviewRows = true,
    ): LengthAwarePaginatorContract {
        if ($dataLimit === 'all' || $productIds === [] || ! in_array($section, self::CACHEABLE_PRIORITY_SECTIONS, true)) {
            return $this->getPrioritySectionList(
                section: $section,
                dataLimit: $dataLimit,
                page: $page,
                productIds: $productIds,
                relations: $relations,
            );
        }

        $slice = AppCache::rememberStale(
            group: $section === self::SECTION_CLEARANCE ? [...self::ACTIVE_PRODUCT_CACHE_GROUPS, CacheGroup::PROMOTIONS] : self::ACTIVE_PRODUCT_CACHE_GROUPS,
            key: self::PRIORITY_SECTION_IDS_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'section' => $section,
                'product_ids' => $productIds,
                'limit' => $dataLimit,
                'page' => $page,
            ],
            build: fn (): array => AppCache::warm(function () use ($section, $dataLimit, $page, $productIds): array {
                $products = $this->getPrioritySectionList(section: $section, dataLimit: $dataLimit, page: $page, productIds: $productIds, relations: [], isIdOnly: true);

                return ['ids' => array_map(fn (Model $product): int => (int) $product->id, $products->items()), 'total' => $products->total()];
            }),
        );

        $isRanked = in_array($section, self::RANKED_SECTIONS, true);
        $products = $this->hydrateProducts(
            ids: $slice['ids'],
            relations: $relations ?? ($isRanked ? $this->rankedSectionRelations() : $this->sectionCardRelations()),
            withReviewRows: $withReviewRows,
        );

        return $this->rebuildSectionPaginator(products: $products, total: $slice['total'], dataLimit: (int) $dataLimit, page: $page);
    }

    public function getCachedDiscountedCount(array $clearanceProductIds): int
    {
        $clearanceProductIds = array_values(array_unique(array_map(intval(...), $clearanceProductIds)));
        sort($clearanceProductIds);

        return AppCache::rememberStale(
            group: [...self::ACTIVE_PRODUCT_CACHE_GROUPS, CacheGroup::PROMOTIONS],
            key: self::DISCOUNTED_COUNT_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'clearance_product_ids' => $clearanceProductIds],
            build: fn (): int => $this->getActiveNonZeroDiscountTotal() + $this->countActiveWithoutDiscountAmong(productIds: $clearanceProductIds),
        );
    }

    /** @return array<int, int> */
    public function getCachedFlashDealPageIds(int $dealId, int $limit, ?string $sortBy = null): array
    {
        return AppCache::rememberStale(
            group: [...self::ACTIVE_PRODUCT_CACHE_GROUPS, CacheGroup::SETTINGS, CacheGroup::PROMOTIONS],
            key: self::FLASH_DEAL_PAGE_IDS_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'deal_id' => $dealId, 'limit' => $limit, 'sort' => $sortBy],
            build: fn (): array => $this->getListQuery(
                searchValue: null,
                relations: [],
                withCount: [],
                filters: [self::FILTER_ACTIVE => true, self::FILTER_FLASH_DEAL => $dealId],
                sortBy: $sortBy,
            )->limit($limit)->pluck($this->model->qualifyColumn('id'))->map(intval(...))->all(),
        );
    }

    private function countActiveWithoutDiscountAmong(array $productIds): int
    {
        if ($productIds === []) {
            return 0;
        }

        return $this->query()
            ->active()
            ->whereIn('id', $productIds)
            ->where(fn (Builder $discount) => $discount->where('discount', 0)->orWhereNull('discount'))
            ->count();
    }

    private function getDiscountedCandidateIdsFromRandomPivot(): array
    {
        $discountedIds = fn (): Builder => $this->getActiveIdQuery(filters: [self::FILTER_POSITIVE_DISCOUNT => true])
            ->orderBy('products.id')
            ->limit(self::SECTION_CANDIDATE_POOL_SIZE);

        return $discountedIds()
            ->whereRaw('products.id >= '.self::RANDOM_PRODUCT_ID_PIVOT_SQL)
            ->unionAll($discountedIds())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->take(self::SECTION_CANDIDATE_POOL_SIZE)
            ->values()
            ->all();
    }

    public function getCachedRandomDiscountedProduct(array $relations = []): ?Model
    {
        $candidateIds = AppCache::rememberStale(
            group: [...self::ACTIVE_PRODUCT_CACHE_GROUPS, CacheGroup::PROMOTIONS],
            key: self::DISCOUNTED_CANDIDATE_IDS_CACHE_KEY,
            params: ['module' => $this->businessModule()],
            build: fn (): array => $this->getDiscountedCandidateIdsFromRandomPivot(),
        );

        if ($candidateIds === []) {
            return null;
        }

        return $this->hydrateProducts(ids: [Arr::random($candidateIds)], relations: $relations)->first()
            ?? $this->getRandomDiscountedProduct(relations: $relations);
    }

    public function hydrateProducts(array $ids, array $relations, bool $withReviewRows = true): Collection
    {
        if ($ids === []) {
            return Collection::make();
        }

        $positions = array_flip(array_values($ids));

        $products = $this->query()
            ->active()
            ->when(! $withReviewRows, fn (Builder $query): Builder => $query->withReviewSummary())
            ->with([self::RETAIL_DETAIL_RELATION, ...$relations])
            ->withAvg('reviews', 'rating')
            ->withCount(['reviews', 'orderDetails'])
            ->addSelect($this->model->qualifyColumn(self::WISHLIST_COUNT_COLUMN).' as '.self::WISHLIST_COUNT_ATTRIBUTE)
            ->withSum('orderDetails', 'qty')
            ->whereIn('products.id', $ids)
            ->get()
            ->sortBy(fn (Model $product): int => $positions[$product->id] ?? PHP_INT_MAX)
            ->values();

        return $this->stampFlashDealStatus(ClearanceSaleVisibility::hideExpired($products));
    }

    private function getJustForYouFromCandidatePool(array $filters, int $dataLimit, int $page): LengthAwarePaginatorContract
    {
        $preferredCategoryIds = (array) ($filters[self::FILTER_PREFERRED_CATEGORY_IDS] ?? []);

        $pool = AppCache::rememberStale(
            group: self::ACTIVE_PRODUCT_CACHE_GROUPS,
            key: self::SECTION_IDS_CACHE_KEY,
            params: [
                'module' => $this->businessModule(),
                'section' => self::SECTION_JUST_FOR_YOU,
                'category_ids' => $preferredCategoryIds,
                'limit' => self::SECTION_CANDIDATE_POOL_SIZE,
            ],
            build: function () use ($filters): array {
                $products = $this->getJustForYouSection(filters: $filters, dataLimit: self::SECTION_CANDIDATE_POOL_SIZE, page: 1);

                return ['ids' => array_map(fn (Model $product): int => (int) $product->id, $products->items()), 'total' => $products->total()];
            },
        );

        $isPastLastPage = ($page - 1) * $dataLimit >= $pool['total'];
        $sampledIds = $isPastLastPage ? [] : array_slice(Arr::shuffle($pool['ids']), 0, $dataLimit);

        $products = $this->hydrateProducts(
            ids: $sampledIds,
            relations: [...self::activeClearanceSaleRelation()],
        );

        return $this->rebuildSectionPaginator(products: $products, total: $pool['total'], dataLimit: $dataLimit, page: $page);
    }

    private function rebuildSectionPaginator(Collection $products, int $total, int $dataLimit, int $page): LengthAwarePaginatorContract
    {
        return new LengthAwarePaginator(
            items: $products,
            total: $total,
            perPage: $dataLimit,
            currentPage: $page,
            options: ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    private function getStorefrontNameMatches(
        string $keyword,
        int|string $categoryId,
        array $authorProductIds,
        array $publishingHouseProductIds,
        int $limit,
        int $page,
    ): array {
        $query = $this->applyNameOrTagMatch(query: $this->query()->active(), keyword: $keyword, terms: [])
            ->with(['rating', 'tags'])
            ->when($authorProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $authorProductIds))
            ->when($publishingHouseProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $publishingHouseProductIds));

        if ($categoryId !== self::CATEGORY_ALL) {
            $this->applyAnyCategoryLevelMatch(query: $query, categoryId: $categoryId);
            $this->applyCategoryPriority($query);
        } else {
            $this->applySearchPriorityOrdering($query, $keyword);
        }

        return $this->hydratePageRows(query: $query, ids: $this->getKeywordPageSlice(query: $query, perPage: $limit, page: $page)['ids'])->all();
    }

    private function getStorefrontTranslatedMatches(string $keyword, int|string $categoryId, int $limit, int $page): array
    {
        $query = $this->query()
            ->active()
            ->with(['tags', 'translations'])
            ->whereIn('id', $this->translatedIds(searchValue: $keyword));

        if ($categoryId !== self::CATEGORY_ALL) {
            $this->applyAnyCategoryLevelMatch(query: $query, categoryId: $categoryId);
        }

        $this->applySearchPriorityOrdering($query, $keyword, translated: true);

        return $this->hydratePageRows(query: $query, ids: $this->getKeywordPageSlice(query: $query, perPage: $limit, page: $page)['ids'])->all();
    }

    private function applyAnyCategoryLevelMatch(Builder $query, int|string $categoryId): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->where('category_id', $categoryId)
            ->orWhere('sub_category_id', $categoryId)
            ->orWhere('sub_sub_category_id', $categoryId));
    }

    private function applySearchPriorityOrdering(Builder $query, string $keyword, bool $translated = false): void
    {
        $priority = $this->getCustomPriority(self::SEARCH_PRIORITY_SETTING) ?? [];

        $this->withSearchAggregates($query);

        $this->applyPriorityFilters($query, $priority);
        $this->applyKeywordRelevanceOrder($query, $keyword);

        $this->prependOrders(
            $query,
            function (Builder $ordered) use ($priority, $keyword, $translated): void {
                if (($priority['temporary_close_sorting'] ?? null) === self::PRIORITY_DESC) {
                    $ordered->orderByRaw($this->shopTemporaryCloseExpression());
                }

                if ($translated) {
                    $this->orderByLocalizedNamePosition($ordered, $keyword);
                }

                if (($priority['out_of_stock_product'] ?? null) === self::PRIORITY_DESC) {
                    $ordered->orderByRaw($this->inStockSortExpression());
                }

                $this->applyPrioritySortColumn($ordered, $priority['sort_by'] ?? null);
            },
        );

        $this->applyIdTieBreak($query);
    }

    private function orderByLocalizedNamePosition(Builder $query, string $keyword): void
    {
        $localizedName = 'COALESCE((SELECT translations.value FROM translations'
            .' WHERE translations.translationable_type = ? AND translations.translationable_id = products.id'
            .' AND translations.locale = ? AND translations.`key` = ? AND translations.value IS NOT NULL AND translations.value <> ?'
            .' ORDER BY translations.id LIMIT 1), products.name)';

        $query->orderByRaw(
            "GREATEST(LOCATE(CAST(? AS BINARY), CAST({$localizedName} AS BINARY)) - 1, 0)",
            [$keyword, $this->model::class, getDefaultLanguage(), self::TRANSLATED_NAME_KEY, ''],
        );
    }

    private function applyCategoryPriority(Builder $query): void
    {
        $priority = getWebConfig(name: self::CATEGORY_PRIORITY_SETTING);

        $this->withMissingPriorityFigures(query: $query);

        if (! $priority || ($priority['custom_sorting_status'] ?? 0) != 1) {
            $query->orderBy($this->sortColumn('order_details_count'), 'desc');

            return;
        }

        $this->applyTemporaryCloseHide($query, $priority['temporary_close_sorting'] ?? null);

        if (($priority['out_of_stock_product'] ?? null) === 'hide') {
            $query->where('product_type', '!=', self::PRODUCT_TYPE_DIGITAL)->where('current_stock', '>', 0);
        }

        if (($priority['temporary_close_sorting'] ?? null) === 'desc') {
            $query->orderByRaw($this->shopTemporaryCloseExpression());
        }

        if (($priority['out_of_stock_product'] ?? null) === 'desc') {
            $query->orderByRaw($this->inStockSortExpression());
        }

        match ($priority['sort_by'] ?? null) {
            'latest_created' => $query->orderBy('id', 'desc'),
            'first_created' => $query->orderBy('id'),
            'most_order' => $query->orderBy($this->sortColumn('order_details_count'), 'desc'),
            'reviews_count' => $query->orderBy($this->sortColumn('reviews_count'), 'desc'),
            'rating' => $query->orderBy($this->sortColumn('reviews_avg_rating'), 'desc'),
            'a_to_z' => $query->orderBy('name'),
            'z_to_a' => $query->orderBy('name', 'desc'),
            default => null,
        };
    }

    public function getSectionList(
        string $section,
        array $filters = [],
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
    ): Collection|LengthAwarePaginatorContract {
        return match ($section) {
            self::SECTION_LATEST => $this->getLatestSection($dataLimit, $page),
            self::SECTION_NEW_ARRIVAL => $this->getNewArrivalSection($dataLimit, $page),
            self::SECTION_FEATURED => $this->getFeaturedSection($dataLimit, $page),
            self::SECTION_TOP_RATED => $this->getTopRatedSection($dataLimit, $page),
            self::SECTION_BEST_SELLING, self::SECTION_MOST_SEARCHED => $this->getBestSellingSection($dataLimit, $page),
            self::SECTION_DISCOUNTED => $this->getDiscountedSection($filters, $dataLimit, $page),
            self::SECTION_JUST_FOR_YOU => $this->getJustForYouSection($filters, $dataLimit, $page),
            self::SECTION_SHOP_AGAIN => $this->getShopAgainSection($filters),
            self::SECTION_RELATED => $this->getRelatedSection($filters),
            self::SECTION_SEARCH => $this->getSearchSection($filters, $dataLimit, $page),
            self::SECTION_FILTER => $this->getFilterSection($filters, $dataLimit, $page),
            self::SECTION_CATEGORY => $this->getCategorySection($filters, $dataLimit, $page),
            self::SECTION_BRAND => $this->getBrandSection($filters, $dataLimit, $page),
            self::SECTION_SHOP => $this->getShopSection($filters, $dataLimit, $page),
            self::SECTION_SHOP_BEST_SELLING => $this->getShopBestSellingSection($filters, $dataLimit, $page),
            self::SECTION_SHOP_FEATURED => $this->getShopFeaturedSection($filters, $dataLimit, $page),
            self::SECTION_SHOP_RECOMMENDED => $this->getShopRecommendedSection($filters, $dataLimit, $page),
            default => throw new InvalidArgumentException($section),
        };
    }

    public function getFormattedColors(Model $product, array $colorNames): array
    {
        $codes = json_decode((string) $product->getRawOriginal('colors'), true);
        $codes = is_array($codes) ? $codes : [];
        $formatted = [];

        foreach (array_intersect_key($colorNames, array_flip($codes)) as $code => $name) {
            $image = collect($product->color_images_full_url ?? [])
                ->last(fn ($colorImage): bool => ! empty($colorImage['color']) && '#'.$colorImage['color'] == $code);

            $formatted[] = ['name' => $name, 'code' => $code, 'image' => $image['image_name']['key'] ?? null];
        }

        return $formatted;
    }

    public function findBuilderStorefrontProduct(
        int $id,
        ?string $addedBy = null,
        ?int $sellerId = null,
        array $relations = [],
    ): ?Model {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->whereKey($id)
            ->with($relations)
            ->first();
    }

    public function getBuilderStorefrontIdBySlug(string $slug, ?string $addedBy = null, ?int $sellerId = null): ?int
    {
        $id = $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)->where('slug', $slug)->value('id');

        return $id ? (int) $id : null;
    }

    public function getBuilderStorefrontPriceBounds(?string $addedBy = null, ?int $sellerId = null): array
    {
        $row = $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->selectRaw('MIN(unit_price) as min_price, MAX(unit_price) as max_price')
            ->first();

        return ['min' => (float) ($row->min_price ?? 0), 'max' => (float) ($row->max_price ?? 0)];
    }

    public function getBuilderStorefrontList(
        int $dataLimit,
        int $page,
        ?string $sortBy = null,
        ?string $addedBy = null,
        ?int $sellerId = null,
        array $categoryIds = [],
        array $searchWords = [],
        array $searchCategoryIds = [],
        ?float $minPrice = null,
        ?float $maxPrice = null,
        ?float $minRating = null,
        ?int $excludeId = null,
        bool $isDiscountedOnly = false,
    ): LengthAwarePaginatorContract {
        $query = $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->when($isDiscountedOnly, fn (Builder $builder) => $builder->where('discount', '>', 0))
            ->when($categoryIds !== [], fn (Builder $builder) => $builder->where(function (Builder $nested) use ($categoryIds): void {
                $nested->whereIn('category_id', $categoryIds);
                foreach ($categoryIds as $categoryId) {
                    $nested->orWhereJsonContains('category_ids', ['id' => (string) $categoryId]);
                }
            }))
            ->when($searchWords !== [], fn (Builder $builder) => $this->applyBuilderStorefrontSearch(query: $builder, words: $searchWords, matchedCategoryIds: $searchCategoryIds))
            ->when($minPrice !== null, fn (Builder $builder) => $builder->where('unit_price', '>=', $minPrice))
            ->when($maxPrice !== null, fn (Builder $builder) => $builder->where('unit_price', '<=', $maxPrice))
            ->when($minRating !== null, fn (Builder $builder) => $builder->having('reviews_avg_rating', '>=', $minRating))
            ->when($excludeId !== null, fn (Builder $builder) => $builder->whereKeyNot($excludeId));

        $this->applyBuilderStorefrontSort(query: $query, sortBy: $sortBy);

        return $query->paginate(perPage: $dataLimit, page: $page);
    }

    public function getBuilderStorefrontListByIds(array $ids, ?string $addedBy = null, ?int $sellerId = null): Collection
    {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->whereIn('products.id', $ids)
            ->get();
    }

    public function getBuilderStorefrontLatestList(int $dataLimit, ?int $excludeId = null, ?string $addedBy = null, ?int $sellerId = null): Collection
    {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->when($excludeId, fn (Builder $builder) => $builder->whereKeyNot($excludeId))
            ->latest('products.created_at')
            ->limit($dataLimit)
            ->get();
    }

    public function getBuilderStorefrontTopSellingList(int $dataLimit, ?string $addedBy = null, ?int $sellerId = null): Collection
    {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->withCount('orderDetails')
            ->orderByDesc('order_details_count')
            ->orderByDesc('products.created_at')
            ->limit($dataLimit)
            ->get();
    }

    public function getBuilderStorefrontSimilarList(
        int|string|null $categoryId,
        int $excludeId,
        int $dataLimit,
        ?string $addedBy = null,
        ?int $sellerId = null,
    ): Collection {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->whereKeyNot($excludeId)
            ->where('category_id', $categoryId)
            ->orderByDesc('reviews_avg_rating')
            ->latest('products.created_at')
            ->limit($dataLimit)
            ->get();
    }

    public function getBuilderStorefrontWishlist(
        int $customerId,
        int $dataLimit,
        int $page,
        ?string $addedBy = null,
        ?int $sellerId = null,
    ): LengthAwarePaginatorContract {
        return $this->builderStorefrontWishlistQuery(customerId: $customerId, addedBy: $addedBy, sellerId: $sellerId)
            ->withMax(['wishList as wishlisted_at' => fn (Builder $wishlist) => $wishlist->where('customer_id', $customerId)], 'created_at')
            ->orderByDesc('wishlisted_at')
            ->paginate(perPage: $dataLimit, page: $page);
    }

    public function countBuilderStorefrontWishlist(int $customerId, ?string $addedBy = null, ?int $sellerId = null): int
    {
        return $this->builderStorefrontWishlistQuery(customerId: $customerId, addedBy: $addedBy, sellerId: $sellerId)->count();
    }

    public function getBuilderStorefrontCategoryCounts(array $categoryIds, ?string $addedBy = null, ?int $sellerId = null): array
    {
        $counts = [];

        foreach ($categoryIds as $categoryId) {
            $counts[(int) $categoryId] = $this->applyBuilderStorefrontOwner(query: $this->query()->active(), addedBy: $addedBy, sellerId: $sellerId)
                ->where(function (Builder $builder) use ($categoryId): void {
                    $builder->where('category_id', $categoryId)
                        ->orWhereJsonContains('category_ids', ['id' => (string) $categoryId]);
                })
                ->count();
        }

        return $counts;
    }

    private function builderStorefrontQuery(?string $addedBy, ?int $sellerId): Builder
    {
        return $this->applyBuilderStorefrontOwner(
            query: $this->query()->active()->withAvg('reviews', 'rating')->withCount('reviews'),
            addedBy: $addedBy,
            sellerId: $sellerId,
        );
    }

    private function builderStorefrontWishlistQuery(int $customerId, ?string $addedBy, ?int $sellerId): Builder
    {
        return $this->builderStorefrontQuery(addedBy: $addedBy, sellerId: $sellerId)
            ->whereHas('wishList', fn (Builder $wishlist) => $wishlist->where('customer_id', $customerId));
    }

    private function applyBuilderStorefrontOwner(Builder $query, ?string $addedBy, ?int $sellerId): Builder
    {
        return $query
            ->when($addedBy !== null, fn (Builder $builder) => $builder->where('added_by', $addedBy))
            ->when($addedBy === self::ADDED_BY_SELLER, fn (Builder $builder) => $builder->where('user_id', $sellerId));
    }

    private function applyBuilderStorefrontSearch(Builder $query, array $words, array $matchedCategoryIds): void
    {
        $query->where(function (Builder $nested) use ($words, $matchedCategoryIds): void {
            $nested->where(function (Builder $textQuery) use ($words): void {
                foreach ($words as $word) {
                    $this->applyNameOrTranslatedNameMatch(query: $textQuery, searchValue: (string) $word);
                }
            });

            if ($matchedCategoryIds !== []) {
                $nested->orWhere(function (Builder $categoryQuery) use ($matchedCategoryIds): void {
                    $categoryQuery->whereIn('category_id', $matchedCategoryIds)
                        ->orWhereIn('sub_category_id', $matchedCategoryIds)
                        ->orWhereIn('sub_sub_category_id', $matchedCategoryIds);
                    foreach ($matchedCategoryIds as $categoryId) {
                        $categoryQuery->orWhereJsonContains('category_ids', ['id' => (string) $categoryId]);
                    }
                });
            }
        });
    }

    private function applyBuilderStorefrontSort(Builder $query, ?string $sortBy): void
    {
        match ($sortBy) {
            self::BUILDER_SORT_PRICE_LOW_HIGH => $query->orderBy('unit_price'),
            self::BUILDER_SORT_NAME_A_TO_Z => $query->orderBy('name'),
            self::BUILDER_SORT_NAME_Z_TO_A => $query->orderByDesc('name'),
            self::BUILDER_SORT_RATING => $query->orderByDesc('reviews_avg_rating')->orderByDesc('reviews_count'),
            self::BUILDER_SORT_NEWEST => $query->latest('products.created_at'),
            self::BUILDER_SORT_RANDOM => $query->inRandomOrder(),
            default => $query->orderByDesc('unit_price'),
        };
    }

    public function getPosList(
        int $sellerId,
        array $categoryIds = [],
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
        array $relations = [],
    ): Collection|LengthAwarePaginatorContract {
        $query = $this->query()
            ->active()
            ->with(['digitalVariation', ...self::activeClearanceSaleRelation()])
            ->with($relations)
            ->withCount('reviews')
            ->where(['added_by' => self::ADDED_BY_SELLER, 'user_id' => $sellerId, 'status' => 1])
            ->orderByDesc('id');

        $this->applyAnyCategoryLevel($query, $categoryIds);
        $this->applyWholeWordNameMatch(query: $query, keyword: (string) $searchValue);

        return $this->paginateSectionQuery($query, $dataLimit, $page);
    }

    public function getPosTaxProducts(int $sellerId, array $productIds, array $relations = [], array $withCount = []): Collection
    {
        $activeTaxes = fn ($relation) => $relation->with(['tax'])->whereHas('tax', fn (Builder $tax) => $tax->where('is_active', 1));

        return $this->query()
            ->where(['added_by' => self::ADDED_BY_SELLER, 'user_id' => $sellerId])
            ->whereIn('id', $productIds)
            ->with([
                ...$relations,
                'digitalVariation',
                'category' => fn ($category) => $category->with(['taxVats' => $activeTaxes]),
                ...self::activeClearanceSaleRelation(),
                'taxVats' => $activeTaxes,
            ])
            ->withCount($withCount)
            ->get();
    }

    public function adjustStockForEditedLine(?int $productId, ?string $variant, int $quantityChange): void
    {
        if (! $productId || $quantityChange === 0) {
            return;
        }

        DB::transaction(function () use ($productId, $variant, $quantityChange): void {
            $product = $this->model->newFromBuilder(['id' => $productId]);
            $retailDetail = $product->retailDetail()->lockForUpdate()->first();

            $isStockUpdated = $this->announceStockChange(
                productId: $productId,
                quantityChange: $quantityChange,
                isChanged: $this->model->newQuery()
                    ->whereKey($productId)
                    ->update(['current_stock' => DB::raw('COALESCE(current_stock, 0) + '.$quantityChange)]) === 1,
            );

            if (! $isStockUpdated) {
                return;
            }

            $variations = [];
            foreach (json_decode($retailDetail?->variation ?? '[]', true) ?: [] as $variation) {
                if ($variant !== null && $variant === ($variation['type'] ?? null)) {
                    $variation['qty'] = ($variation['qty'] ?? 0) + $quantityChange;
                }
                $variations[] = $variation;
            }

            $product->retailDetail()->updateOrCreate(
                ['product_id' => $productId],
                ['variation' => json_encode($variations)],
            );
        });
    }

    public function deductPosStock(Model $product, ?string $variant, int|float $quantity): void
    {
        DB::transaction(function () use ($product, $variant, $quantity): void {
            $lockedProduct = $this->model->newQuery()->withoutGlobalScopes()->with(['retailDetail'])->lockForUpdate()->find($product->id);

            if ($lockedProduct !== null) {
                $this->writePosStockDeduction(lockedProduct: $lockedProduct, variant: $variant, quantity: $quantity);
            }
        });
    }

    public function deductPosStockIfAvailable(Model $product, ?string $variant, int|float $quantity): bool
    {
        return DB::transaction(function () use ($product, $variant, $quantity): bool {
            $lockedProduct = $this->model->newQuery()->withoutGlobalScopes()->with(['retailDetail'])->lockForUpdate()->find($product->id);

            if ($lockedProduct === null) {
                return false;
            }

            if ($lockedProduct->product_type == self::PRODUCT_TYPE_PHYSICAL && $quantity > $this->getStockOnHand(product: $lockedProduct, variant: $variant)) {
                return false;
            }

            $this->writePosStockDeduction(lockedProduct: $lockedProduct, variant: $variant, quantity: $quantity);

            return true;
        });
    }

    public function getPosAvailableStock(int $productId, ?string $variant): int
    {
        $product = $this->model->newQuery()->withoutGlobalScopes()->with(['retailDetail'])->find($productId);

        return $product === null ? 0 : $this->getStockOnHand(product: $product, variant: $variant);
    }

    private function writePosStockDeduction(Model $lockedProduct, ?string $variant, int|float $quantity): void
    {
        if ($variant != null) {
            $variations = array_map(static function (array $variation) use ($variant, $quantity): array {
                if ($variant == $variation['type']) {
                    $variation['qty'] -= $quantity;
                }

                return $variation;
            }, $this->storedVariations($lockedProduct));

            $this->writeRetailDetail($lockedProduct->id, ['variation' => json_encode($variations)]);
        }

        if ($lockedProduct->product_type == self::PRODUCT_TYPE_PHYSICAL) {
            $this->model->newQuery()->whereKey($lockedProduct->id)->update([
                'current_stock' => $lockedProduct->current_stock - $quantity,
            ]);
        }
    }

    private function getStockOnHand(Model $product, ?string $variant): int
    {
        $variationRow = $variant == null ? null : collect($this->storedVariations($product))->firstWhere('type', $variant);

        return (int) ($variationRow === null ? $product->current_stock : $variationRow['qty']);
    }

    public function getSellerCatalogueList(
        int $sellerId,
        array $filters = [],
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
        ?array $orderedQuantities = null,
    ): Collection|LengthAwarePaginatorContract {
        $isClearance = ($filters[self::FILTER_OFFER_TYPE] ?? null) === self::OFFER_CLEARANCE_SALE;
        $search = $filters[self::FILTER_SEARCH] ?? null;
        $activeTaxes = fn ($relation) => $relation->with(['tax'])->whereHas('tax', fn (Builder $tax) => $tax->where('is_active', 1));

        $query = $this->query()
            ->when($isClearance, fn (Builder $builder) => $builder->active())
            ->with([
                'brand', 'category', 'rating', 'tags', 'reviews', 'seoInfo', 'digitalVariation',
                'digitalProductAuthors' => fn ($relation) => $relation->with(['author']),
                'digitalProductPublishingHouse' => fn ($relation) => $relation->with(['publishingHouse']),
                ...self::activeClearanceSaleRelation(),
                'taxVats' => $activeTaxes,
            ])
            ->withCount('reviews')
            ->where(['user_id' => $sellerId, 'added_by' => self::ADDED_BY_SELLER]);

        $this->applyWholeWordNameMatch(query: $query, keyword: (string) $search);

        $query->when($search && $isClearance, fn (Builder $builder) => $builder->whereNotIn('id', $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? []));

        $this->applyCatalogueColumnFilters($query, $filters, $sellerId);
        $this->applyCatalogueSort($query, $filters[self::FILTER_CATALOGUE_SORT] ?? null);
        $this->applyCatalogueRangeFilters($query, $filters);
        $this->applyStorefrontPublisherFilters($query, $filters);
        $this->applyStorefrontAuthorFilters($query, $filters);

        $products = $this->paginateSectionQuery($query->latest(), $dataLimit, $page);

        if ($orderedQuantities !== null) {
            foreach ($products as $product) {
                $orderedQuantity = $orderedQuantities[$product->id] ?? 0;
                $product->current_stock = max(0, $product->current_stock) + ($orderedQuantity > 0 ? $orderedQuantity : 0);
            }
        }

        return $products;
    }

    public function updateStockAndVariation(mixed $id, int $currentStock, string|array $variation): ?Model
    {
        $product = $this->query()->find($id);

        if ($product === null) {
            return null;
        }

        DB::transaction(function () use ($id, $currentStock, $variation, $product): void {
            $this->announceStockChange(
                productId: (int) $id,
                quantityChange: $currentStock - (int) $product->current_stock,
                isChanged: $this->model->newQuery()->whereKey($id)->update(['current_stock' => $currentStock]) === 1,
            );
            AppCache::forgetGroup(CacheGroup::PRODUCTS);
            $this->writeRetailDetail($id, ['variation' => is_array($variation) ? json_encode($variation) : $variation]);
        });

        return $this->query()->with(['retailDetail'])->find($id);
    }

    public function clearDigitalVariationFile(mixed $productId, string $variantKey): bool
    {
        $variations = $this->query()->find($productId)?->digitalVariation()->where('variant_key', $variantKey);

        if ($variations === null || ! $variations->exists()) {
            return false;
        }

        $variations->update(['file' => null]);

        return true;
    }

    public function storeDigitalFile(UploadedFile $file): ?string
    {
        try {
            return $this->fileUpload(dir: self::DIGITAL_DIRECTORY, format: $file->getClientOriginalExtension(), file: $file);
        } catch (DigitalFileNotStoredException) {
            return null;
        }
    }

    public function isDigitalFileUsableBy(string $fileName, string $addedBy, int $userId, ?int $productId = null): bool
    {
        return $this->query()
            ->withoutGlobalScopes()
            ->where(function (Builder $query) use ($addedBy, $userId, $productId): void {
                $query->where('added_by', $addedBy)
                    ->when($addedBy === self::ADDED_BY_SELLER, fn (Builder $ownerQuery) => $ownerQuery->where('user_id', $userId))
                    ->when($productId !== null, fn (Builder $ownerQuery) => $ownerQuery->orWhere('id', $productId));
            })
            ->where(fn (Builder $query) => $this->whereReferencesDigitalFile(query: $query, fileName: $fileName))
            ->exists();
    }

    public function isDigitalFileInUse(string $fileName): bool
    {
        return $this->query()
            ->withoutGlobalScopes()
            ->where(fn (Builder $query) => $this->whereReferencesDigitalFile(query: $query, fileName: $fileName))
            ->exists();
    }

    private function whereReferencesDigitalFile(Builder $query, string $fileName): Builder
    {
        return $query->whereHas('retailDetail', fn (Builder $retail) => $retail->where('digital_file_ready', $fileName))
            ->orWhereHas('digitalVariation', fn (Builder $variation) => $variation->where('file', $fileName));
    }

    private function getLatestSection(int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->sectionCardQuery()
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->orderByDesc('id');

        return $this->stampFlashDealStatus($this->paginateListQuery(query: $query, dataLimit: $dataLimit, page: $page));
    }

    private function getNewArrivalSection(int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->sectionCardQuery()
            ->withAvg('reviews', 'rating')
            ->withCount(['reviews', 'orderDetails']);

        return $this->stampFlashDealStatus(
            $this->paginateListQuery(query: $this->getNewArrivalPriorityProducts($query), dataLimit: $dataLimit, page: $page),
        );
    }

    private function getFeaturedSection(int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->sectionCardQuery()
            ->withAvg('reviews', 'rating')
            ->withCount(['reviews', 'orderDetails']);

        return $this->stampFlashDealStatus($this->paginateFeatured($query, $dataLimit, $page));
    }

    private function getTopRatedSection(int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->whereEverReviewed($this->rankedSectionQuery());

        $products = $this->getCustomPriority(self::TOP_RATED_PRIORITY_SETTING) === null
            ? $this->paginateListQuery(query: $this->orderByHighestRating($query->withCount('orderDetails')), dataLimit: $dataLimit, page: $page)
            : $this->paginateListQuery(query: $this->getTopRatedPriorityProducts($query), dataLimit: $dataLimit, page: $page);

        return $this->stampFlashDealStatus($this->countLoadedReviews($products));
    }

    private function getBestSellingSection(int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->whereEverOrdered($this->rankedSectionQuery());

        $products = $this->getCustomPriority(self::BEST_SELLING_PRIORITY_SETTING) === null
            ? $this->paginateThenHydratePage(
                query: $query->withCount('orderDetails')->orderByDesc($this->sortColumn(self::SOLD_QUANTITY_COLUMN))->orderByDesc('products.id'),
                dataLimit: $dataLimit,
                page: $page,
            )
            : $this->paginateThenHydratePage(query: $this->getBestSellingPriorityProducts($query), dataLimit: $dataLimit, page: $page);

        return $this->stampFlashDealStatus($this->countLoadedReviews($products));
    }

    private function getDiscountedSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $clearanceProductIds = $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? [];

        $query = $this->query()
            ->active()
            ->with(['rating', 'reviews', 'tags', ...self::activeClearanceSaleRelation()])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->where(fn (Builder $outer) => $outer
                ->where('discount', '!=', 0)
                ->orWhereIn('id', $clearanceProductIds))
            ->orderByDesc('id');

        if ($dataLimit === 'all') {
            return $query->get();
        }

        return $query->paginate(
            perPage: (int) $dataLimit,
            page: $page,
            total: fn (): int => $this->getCachedSectionTotal(
                section: self::SECTION_DISCOUNTED,
                params: ['clearance_product_ids' => $clearanceProductIds],
                query: $query,
            ),
        );
    }

    private function getJustForYouSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $activeFilters = [self::FILTER_PREFERRED_CATEGORY_IDS => (array) ($filters[self::FILTER_PREFERRED_CATEGORY_IDS] ?? [])];
        $relations = [...self::activeClearanceSaleRelation()];

        if ($dataLimit === 'all') {
            return $this->getActiveIdQuery(filters: $activeFilters)
                ->select($this->model->qualifyColumn('*'))
                ->with($relations)
                ->inRandomOrder()
                ->get();
        }

        $perPage = max((int) $dataLimit, 1);
        $total = $this->getCachedSectionTotal(
            section: self::SECTION_JUST_FOR_YOU,
            params: ['category_ids' => $activeFilters[self::FILTER_PREFERRED_CATEGORY_IDS]],
            query: $this->getActiveIdQuery(filters: $activeFilters),
        );
        $remainingCount = $total - ($page - 1) * $perPage;

        $products = $remainingCount < 1 ? Collection::make() : $this->hydrateProducts(
            ids: $this->getRandomActiveIds(limit: min($perPage, $remainingCount), filters: $activeFilters),
            relations: $relations,
        );

        return $this->rebuildSectionPaginator(products: $products, total: $total, dataLimit: $perPage, page: $page);
    }

    private function getCachedSectionTotal(string $section, array $params, Builder $query): int
    {
        return AppCache::rememberStale(
            group: self::SECTION_TOTAL_CACHE_GROUPS,
            key: self::SECTION_TOTAL_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'section' => $section, ...$params],
            build: fn (): int => $query->toBase()->getCountForPagination(),
        );
    }

    private function whereEverOrdered(Builder $query): Builder
    {
        return $this->whereHasRelatedRow(query: $query, relation: self::ORDER_DETAILS_RELATION);
    }

    private function whereEverReviewed(Builder $query): Builder
    {
        return $this->whereHasRelatedRow(query: $query, relation: self::REVIEWS_RELATION);
    }

    private function whereWishlisted(Builder $query): Builder
    {
        return $this->isSortSourceDenormalized()
            ? $query->where($query->qualifyColumn(self::WISHLIST_COUNT_COLUMN), '>', 0)
            : $query->whereHas(self::WISHLIST_RELATION);
    }

    private function whereHasRelatedRow(Builder $query, string $relation): Builder
    {
        $relatedRows = $this->model->{$relation}();
        $productIdColumn = $relatedRows->getForeignKeyName();
        $relatedRowsQuery = $relatedRows->getRelated()->newQuery()->toBase();

        return $query->whereIn(
            $query->qualifyColumn('id'),
            $relatedRowsQuery->selectRaw(self::FIRST_MATCH_SEMIJOIN_HINT.' '.$relatedRowsQuery->getGrammar()->wrap($relatedRowsQuery->from.'.'.$productIdColumn)),
        );
    }

    private function whereFeaturedFlagSet(Builder $detail): Builder
    {
        return $detail
            ->where(fn (Builder $indexRange) => $indexRange
                ->where(self::FEATURED_COLUMN, '<', '0')
                ->orWhere(fn (Builder $leadingDigit) => $leadingDigit->where(self::FEATURED_COLUMN, '>', '0')->where(self::FEATURED_COLUMN, '<', '2')))
            ->where(self::FEATURED_COLUMN, 1);
    }

    private function getShopAgainSection(array $filters): Collection
    {
        $productId = $this->model->qualifyColumn('id');
        $randomIds = $this->query()
            ->active()
            ->whereIn($productId, $filters[self::FILTER_PRODUCT_IDS] ?? [])
            ->inRandomOrder()
            ->limit(self::SHOP_AGAIN_LIMIT)
            ->pluck($productId)
            ->all();
        $positions = array_flip($randomIds);

        $products = $this->query()
            ->with(['retailDetail', 'seller.shop', 'reviews', ...self::activeClearanceSaleRelation()])
            ->whereIn($productId, $randomIds === [] ? [0] : $randomIds)
            ->get()
            ->sortBy(fn (Model $product): int => $positions[$product->getKey()] ?? PHP_INT_MAX)
            ->values();

        return $this->countLoadedReviews($products);
    }

    private function getRelatedSection(array $filters): Collection
    {
        $products = $this->query()
            ->active()
            ->withReviewSummary()
            ->with(['rating', 'flashDealProducts.flashDeal', 'tags', 'retailDetail', 'seller.shop', ...self::activeClearanceSaleRelation()])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->where('category_ids', $filters[self::FILTER_EXACT_CATEGORY_IDS] ?? '')
            ->whereNotIn('id', $filters[self::FILTER_EXCLUDE_IDS] ?? [])
            ->orderBy('products.added_by')
            ->orderBy('products.user_id')
            ->orderBy('products.id')
            ->limit(self::RELATED_LIMIT)
            ->get();

        return $this->stampFlashDealStatus($products);
    }

    private function getSearchSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        if ($dataLimit === 'all') {
            return $this->getAllSearchMatches($filters);
        }

        $slice = $this->getSearchMatchSlice(filters: $filters, perPage: (int) $dataLimit, page: $page);

        return $this->rebuildSearchPaginator(slice: $slice, perPage: (int) $dataLimit, page: $page);
    }

    private function getCachedSearchSection(array $filters, int $dataLimit, int $page): LengthAwarePaginatorContract
    {
        $slice = $this->resolveSearchMatchSlice(
            filters: $filters,
            getSlice: fn (bool $isTranslated): array => $this->sliceKeywordRanking(ranking: $this->getCachedSearchRanking(filters: $filters, isTranslated: $isTranslated), perPage: $dataLimit, page: $page),
        );

        return $this->rebuildSearchPaginator(slice: $slice, perPage: $dataLimit, page: $page);
    }

    private function getCachedSearchRanking(array $filters, bool $isTranslated): array
    {
        return AppCache::rememberStale(
            group: self::SEARCH_SLICE_CACHE_GROUPS,
            key: self::SEARCH_RANKING_CACHE_KEY,
            params: [
                'scope' => hash('xxh128', serialize(['module' => $this->businessModule(), 'filters' => $this->withoutEmptyFilterValues($filters)])),
                'is_translated' => $isTranslated,
                'match_limit' => $this->getKeywordMatchLimit(),
            ],
            build: fn (): array => $this->getKeywordRanking(query: $this->getSearchSliceQuery(filters: $filters, isTranslated: $isTranslated)),
        );
    }

    private function getAllSearchMatches(array $filters): Collection
    {
        $keyword = (string) ($filters[self::FILTER_SEARCH] ?? '');

        if (empty($filters[self::FILTER_SEARCH_TRANSLATED_ONLY])) {
            $matches = $this->getKeywordMatchRows(query: $this->orderedSearchMatchQuery(keyword: $keyword, filters: $filters));

            if ($matches->isNotEmpty()) {
                return $matches;
            }
        }

        return $this->getKeywordMatchRows(query: $this->orderedTranslatedSearchQuery(keyword: $keyword));
    }

    private function getSearchMatchSlice(array $filters, int $perPage, int $page): array
    {
        return $this->resolveSearchMatchSlice(
            filters: $filters,
            getSlice: fn (bool $isTranslated): array => $this->getKeywordPageSlice(query: $this->getSearchSliceQuery(filters: $filters, isTranslated: $isTranslated), perPage: $perPage, page: $page),
        );
    }

    private function resolveSearchMatchSlice(array $filters, Closure $getSlice): array
    {
        if (empty($filters[self::FILTER_SEARCH_TRANSLATED_ONLY])) {
            $slice = $getSlice(false);

            if ($slice['ids'] !== [] || $slice['is_total_capped']) {
                return [...$slice, 'is_translated' => false];
            }
        }

        return [...$getSlice(true), 'is_translated' => true];
    }

    private function getSearchSliceQuery(array $filters, bool $isTranslated): Builder
    {
        $keyword = (string) ($filters[self::FILTER_SEARCH] ?? '');

        return $isTranslated
            ? $this->orderedTranslatedSearchQuery(keyword: $keyword)
            : $this->orderedSearchMatchQuery(keyword: $keyword, filters: $filters);
    }

    private function rebuildSearchPaginator(array $slice, int $perPage, int $page): LengthAwarePaginatorContract
    {
        $products = $slice['ids'] === [] ? Collection::make() : $this->withSearchAggregates($this->query())
            ->with($slice['is_translated'] ? $this->translatedSearchRelations() : $this->searchMatchRelations())
            ->whereIn('products.id', $slice['ids'])
            ->active()
            ->get();

        return $this->newCappedTotalPaginator(
            items: $this->sortByIdPosition(products: $products, ids: $slice['ids']),
            total: $slice['total'],
            perPage: $perPage,
            page: $page,
            isTotalCapped: $slice['is_total_capped'] ?? false,
        );
    }

    private function orderedSearchMatchQuery(string $keyword, array $filters): Builder
    {
        $query = $this->searchMatchQuery($keyword, $filters);

        $this->applySearchPriorityOrdering($query, $keyword);

        return $query;
    }

    private function orderedTranslatedSearchQuery(string $keyword): Builder
    {
        $query = $this->translatedSearchQuery($keyword);

        $this->applySearchPriorityOrdering($query, $keyword, translated: true);

        return $query;
    }

    private function withSearchAggregates(Builder $query): Builder
    {
        return $this->withMissingPriorityFigures(query: $query);
    }

    private function searchMatchRelations(): array
    {
        return ['rating', 'tags', 'retailDetail', 'seller.shop', ...self::activeClearanceSaleRelation()];
    }

    private function translatedSearchRelations(): array
    {
        return ['tags', 'retailDetail', 'seller.shop', ...self::activeClearanceSaleRelation()];
    }

    private function paginateThenHydratePage(Builder $query, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        if ($dataLimit === 'all') {
            return $query->get();
        }

        $slice = $this->getPageIdSlice(query: $query, perPage: (int) $dataLimit, page: $page);

        return $this->rebuildSectionPaginator(
            products: $this->hydratePageRows(query: $query, ids: $slice['ids']),
            total: $slice['total'],
            dataLimit: (int) $dataLimit,
            page: $page,
        );
    }

    private function getPageIdSlice(Builder $query, int $perPage, int $page): array
    {
        $total = $query->toBase()->getCountForPagination();

        return [
            'ids' => $total === 0 ? [] : (clone $query)->toBase()
                ->select($query->qualifyColumn('id'))
                ->forPage($page, $perPage)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all(),
            'total' => $total,
        ];
    }

    private function getFilterSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $isClearance = ($filters[self::FILTER_OFFER_TYPE] ?? null) === self::OFFER_CLEARANCE_SALE;
        $categoryIds = $filters[self::FILTER_CATEGORY_IDS] ?? [];
        $subCategoryIds = $filters[self::FILTER_SUB_CATEGORY_IDS] ?? [];
        $subSubCategoryIds = $filters[self::FILTER_SUB_SUB_CATEGORY_IDS] ?? [];
        $priceMin = $filters[self::FILTER_PRICE_MIN] ?? null;
        $priceMax = $filters[self::FILTER_PRICE_MAX] ?? null;
        $keyword = (string) ($filters[self::FILTER_SEARCH] ?? '');

        $query = $this->query()
            ->active()
            ->with(['rating', 'tags', 'retailDetail', 'seller.shop', ...self::activeClearanceSaleRelation()])
            ->when($keyword !== '', fn (Builder $builder) => $this->applyFilterKeywordMatch(query: $builder, keyword: $keyword, filters: $filters))
            ->withCount(['reviews' => fn ($review) => $review->active()->whereNull('delivery_man_id')]);

        $this->applyProductTypeFilter($query, $filters);

        $query->when(! empty($filters[self::FILTER_BRAND_IDS]), fn (Builder $builder) => $builder->whereIn('brand_id', $filters[self::FILTER_BRAND_IDS]))
            ->when(! empty($categoryIds), fn (Builder $builder) => $builder
                ->whereIn('category_id', $categoryIds)
                ->when(! empty($subCategoryIds), fn (Builder $inner) => $inner->whereIn('sub_category_id', $subCategoryIds))
                ->when(! empty($subSubCategoryIds), fn (Builder $inner) => $inner->whereIn('sub_sub_category_id', $subSubCategoryIds)));

        $this->applyStorefrontPublisherFilters($query, $filters);
        $this->applyStorefrontAuthorFilters($query, $filters);

        match ($filters[self::FILTER_SORT_BY] ?? null) {
            self::SORT_PRICE_LOW_HIGH => $query->orderBy(self::DISCOUNTED_UNIT_PRICE_COLUMN),
            self::SORT_PRICE_HIGH_LOW => $query->orderByDesc(self::DISCOUNTED_UNIT_PRICE_COLUMN),
            self::SORT_NAME_A_TO_Z => $query->orderBy('name'),
            self::SORT_NAME_Z_TO_A => $query->orderByDesc('name'),
            self::SORT_LATEST => $query->latest(),
            default => null,
        };

        $query->when($isClearance, fn (Builder $builder) => $builder->whereIn('id', $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? []))
            ->when(! empty($priceMin) || ! empty($priceMax), fn (Builder $builder) => $builder->whereBetween(self::DISCOUNTED_UNIT_PRICE_COLUMN, [$priceMin, $priceMax]));

        if ($isClearance) {
            return $this->paginateClearance(query: $query, dataLimit: $dataLimit, page: $page, isKeywordList: $keyword !== '');
        }

        $this->applySearchPriorityOrdering($query, $keyword);

        return $this->paginateListQuery(query: $query, dataLimit: $dataLimit, page: $page, isKeywordList: $keyword !== '');
    }

    private function getCategorySection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->query()
            ->active()
            ->with($this->categorySectionRelations())
            ->withCount('reviews');

        $this->applyAnyCategoryLevelMatch(query: $query, categoryId: (int) ($filters[self::FILTER_CATEGORY_ID] ?? 0));
        $this->applyKeywordProductMatch($query, $filters);
        $this->applyProductTypeFilter($query, $filters);

        $query->when(! empty($filters[self::FILTER_BRAND_IDS]), fn (Builder $builder) => $builder->whereIn('brand_id', $filters[self::FILTER_BRAND_IDS]));

        $this->applyStorefrontPublisherFilters($query, $filters);
        $this->applyStorefrontAuthorFilters($query, $filters);
        $this->applyCategoryPriority($query);

        return $this->stampFlashDealStatus($this->paginateSectionQuery($query, $dataLimit, $page));
    }

    private function getBrandSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->query()
            ->active()
            ->with([...self::activeClearanceSaleRelation()]);

        $this->applyKeywordProductMatch($query, $filters);

        $query->withCount('reviews')->where('brand_id', $filters[self::FILTER_BRAND_ID] ?? 0);

        return $this->paginateSectionQuery($query, $dataLimit, $page);
    }

    private function getShopSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $isClearance = ($filters[self::FILTER_OFFER_TYPE] ?? null) === self::OFFER_CLEARANCE_SALE;

        $query = $this->query()
            ->active()
            ->with([
                'rating', 'flashDealProducts.flashDeal', 'tags', 'digitalProductAuthors.author',
                'digitalProductPublishingHouse.publishingHouse', ...self::activeClearanceSaleRelation(),
            ])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');

        $this->applyProductTypeFilter($query, $filters);
        $this->applyShopOwnership($query, $filters);
        $this->applyWholeWordNameMatch(query: $query, keyword: (string) ($filters[self::FILTER_SEARCH] ?? ''));

        $query->when(! empty($filters[self::FILTER_BRAND_IDS]), fn (Builder $builder) => $builder->whereIn('brand_id', $filters[self::FILTER_BRAND_IDS]));

        $this->applyShopCategoryLevels($query, $filters);
        $this->applyStorefrontPublisherFilters($query, $filters);
        $this->applyStorefrontAuthorFilters($query, $filters);

        $query->when($isClearance, fn (Builder $builder) => $builder->whereIn('id', $filters[self::FILTER_CLEARANCE_PRODUCT_IDS] ?? []))
            ->when(! empty($filters[self::FILTER_EXCLUDE_IDS]), fn (Builder $builder) => $builder->whereNotIn('id', $filters[self::FILTER_EXCLUDE_IDS]));

        $products = match (true) {
            $isClearance => $this->paginateClearance(query: $query, dataLimit: $dataLimit, page: $page, isKeywordList: ($filters[self::FILTER_SEARCH] ?? '') !== ''),
            ($filters[self::FILTER_SEARCH] ?? '') !== '' => $this->paginateKeywordSection(query: $this->getVendorPriorityProducts($query), dataLimit: $dataLimit, page: $page),
            default => $this->paginateSectionQuery($this->getVendorPriorityProducts($query), $dataLimit, $page),
        };

        return $this->stampFlashDealStatus($products);
    }

    private function getShopBestSellingSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->query()
            ->active()
            ->with(['rating', ...self::activeClearanceSaleRelation()])
            ->whereHas('orderDetails')
            ->withCount('orderDetails')
            ->orderByDesc('order_details_count');

        $this->applyShopOwnership($query, $filters);

        return $this->paginateSectionQuery($query, $dataLimit, $page);
    }

    private function getShopFeaturedSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->query()
            ->active()
            ->with(['reviews', 'rating', ...self::activeClearanceSaleRelation()])
            ->whereHas('retailDetail', fn (Builder $detail) => $this->whereFeaturedFlagSet($detail));

        $this->applyShopOwnership($query, $filters);

        return $this->countLoadedReviews($this->paginateFeatured($query, $dataLimit, $page));
    }

    private function getShopRecommendedSection(array $filters, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        $query = $this->query()->active()->with(['category', 'reviews', ...self::activeClearanceSaleRelation()]);

        $this->applyShopOwnership($query, $filters);
        $this->applyShopCategoryLevels($query, $filters);

        $query->withCount('orderDelivered')
            ->withSum('tags', 'visit_count')
            ->orderByDesc('order_delivered_count')
            ->orderByDesc('tags_sum_visit_count');

        return $this->countLoadedReviews($this->paginateSectionQuery($query, $dataLimit, $page));
    }

    private function sectionCardQuery(?array $relations = null): Builder
    {
        return $this->query()
            ->active()
            ->with($relations ?? $this->sectionCardRelations());
    }

    private function rankedSectionQuery(?array $relations = null): Builder
    {
        return $this->query()
            ->active()
            ->withSum('orderDetails', 'qty')
            ->with($relations ?? $this->rankedSectionRelations())
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');
    }

    private function sectionCardRelations(): array
    {
        return ['rating', 'tags', 'retailDetail', 'seller.shop', 'flashDealProducts.flashDeal', ...self::activeClearanceSaleRelation()];
    }

    private function rankedSectionRelations(): array
    {
        return [
            'retailDetail', 'seller.shop', 'category', 'rating', 'flashDealProducts.flashDeal',
            ...self::activeClearanceSaleRelation(),
        ];
    }

    private function categorySectionRelations(): array
    {
        return ['flashDealProducts.flashDeal', 'rating', 'retailDetail', 'seller.shop', 'tags', ...self::activeClearanceSaleRelation()];
    }

    private function paginateFeatured(Builder $query, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        if ($this->getCustomPriority(self::FEATURED_PRIORITY_SETTING) !== null) {
            return $this->paginateListQuery(query: $this->getFeaturedPriorityProducts($query), dataLimit: $dataLimit, page: $page);
        }

        $query->withCount(['orderDetails', 'reviews'])
            ->withAvg('reviews', 'rating')
            ->whereHas('retailDetail', fn (Builder $detail) => $this->whereFeaturedFlagSet($detail))
            ->orderByDesc('id');

        return $this->paginateListQuery(query: $query, dataLimit: $dataLimit, page: $page);
    }

    private function paginateClearance(Builder $query, int|string $dataLimit, int $page, bool $isKeywordList = false): Collection|LengthAwarePaginatorContract
    {
        if ($this->getCustomPriority(self::CLEARANCE_PRIORITY_SETTING) !== null) {
            $this->getClearancePriorityProducts($query);
        } else {
            $this->withMissingPriorityFigures(query: $query);
        }

        return $isKeywordList
            ? $this->paginateKeywordSection(query: $query, dataLimit: $dataLimit, page: $page)
            : $this->paginateSectionQuery($query, $dataLimit, $page);
    }

    private function paginateSectionQuery(Builder $query, int|string $dataLimit, int $page): Collection|LengthAwarePaginatorContract
    {
        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page);
    }

    private function getCustomPriority(string $setting): ?array
    {
        $priority = getWebConfig(name: $setting);

        return is_array($priority) && ($priority['custom_sorting_status'] ?? 0) == 1 ? $priority : null;
    }

    private function applyNewArrivalDuration(Builder $query, array $priority): void
    {
        $duration = (int) ($priority['duration'] ?? 0);

        if ($duration === 0) {
            return;
        }

        match ($priority['duration_type'] ?? null) {
            'days' => $query->whereDate('created_at', '>=', Carbon::now()->subDays($duration)),
            'month' => $query->whereDate('created_at', '>=', Carbon::now()->subMonths($duration)),
            default => null,
        };
    }

    private function searchMatchQuery(string $keyword, array $filters): Builder
    {
        $terms = explode(' ', $keyword);
        $authorProductIds = $filters[self::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS] ?? [];
        $publisherProductIds = $filters[self::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS] ?? [];

        return $this->applyNameOrTagMatch(query: $this->query()->active(), keyword: $keyword, terms: $terms)
            ->with($this->searchMatchRelations())
            ->when($authorProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $authorProductIds))
            ->when($publisherProductIds !== [], fn (Builder $builder) => $builder->whereIntegerInRaw('id', $publisherProductIds));
    }

    private function applyFilterKeywordMatch(Builder $query, string $keyword, array $filters): void
    {
        $terms = explode(' ', $keyword);
        $priority = $this->getCustomPriority(self::SEARCH_PRIORITY_SETTING) ?? [];
        $visibleMatchScope = function () use ($filters, $priority): Builder {
            $scope = $this->applyKeywordProductFilters(query: $this->query()->active(), filters: $filters);

            $this->applyPriorityFilters($scope, $priority);

            return $scope;
        };

        if (empty($filters[self::FILTER_SEARCH_TRANSLATED_ONLY]) && $this->hasNameOrTagMatch(scope: $visibleMatchScope, keyword: $keyword, terms: $terms)) {
            $this->applyPriorityFilters($query, $priority);
            $this->applyNameOrTagMatch(query: $this->applyKeywordProductFilters(query: $query, filters: $filters), keyword: $keyword, terms: $terms);

            return;
        }

        $translatedQuery = $this->translatedSearchQuery($keyword);

        $this->applyPriorityFilters($translatedQuery, $priority);

        $query->whereIn('products.id', $translatedQuery->select('products.id'));
    }

    private function translatedSearchQuery(string $keyword): Builder
    {
        return $this->query()
            ->active()
            ->with($this->translatedSearchRelations())
            ->whereIn('id', $this->unionIdQuery(
                $this->translatedIdQuery(searchValue: $keyword)->select('translationable_id as id')->toBase(),
                $this->tagMatchedProductIdQuery([$keyword]),
            ));
    }

    private function applyKeywordProductMatch(Builder $query, array $filters): void
    {
        if (empty($filters[self::FILTER_SEARCH])) {
            return;
        }

        $productIds = (array) ($filters[self::FILTER_SEARCH_PRODUCT_IDS] ?? []);

        $query->whereIn('id', $productIds === [] ? [0] : $productIds);

        $this->applyKeywordRelevanceOrder($query, (string) $filters[self::FILTER_SEARCH]);
    }

    private function applyProductTypeFilter(Builder $query, array $filters): void
    {
        $productType = $filters[self::FILTER_PRODUCT_TYPE] ?? null;

        if (in_array($productType, [self::PRODUCT_TYPE_PHYSICAL, self::PRODUCT_TYPE_DIGITAL], true)) {
            $query->where('product_type', $productType);
        }
    }

    private function applyShopOwnership(Builder $query, array $filters): void
    {
        if (($filters[self::FILTER_ADDED_BY] ?? null) === self::ADDED_BY_ADMIN) {
            $query->where('added_by', self::ADDED_BY_ADMIN);

            return;
        }

        $query->where('added_by', self::ADDED_BY_SELLER)->where('user_id', (int) ($filters[self::FILTER_SELLER_ID] ?? 0));
    }

    private function applyShopCategoryLevels(Builder $query, array $filters): void
    {
        $categoryIds = $filters[self::FILTER_CATEGORY_IDS] ?? [];
        $subCategoryIds = $filters[self::FILTER_SUB_CATEGORY_IDS] ?? [];
        $subSubCategoryIds = $filters[self::FILTER_SUB_SUB_CATEGORY_IDS] ?? [];

        $query->when(! empty($categoryIds), fn (Builder $builder) => $builder
            ->whereIn('category_id', $categoryIds)
            ->when(! empty($subCategoryIds), fn (Builder $inner) => $inner->whereIn('sub_category_id', $subCategoryIds))
            ->when(! empty($subSubCategoryIds), fn (Builder $inner) => $inner->whereIn('sub_sub_category_id', $subSubCategoryIds)));
    }

    private function applyAnyCategoryLevel(Builder $query, array $categoryIds): void
    {
        if ($categoryIds === []) {
            return;
        }

        $query->where(fn (Builder $inner) => $inner
            ->whereIn('category_id', $categoryIds)
            ->orWhereIn('sub_category_id', $categoryIds)
            ->orWhereIn('sub_sub_category_id', $categoryIds));
    }

    private function applyCatalogueColumnFilters(Builder $query, array $filters, int $sellerId): void
    {
        $this->applyProductTypeFilter($query, $filters);

        $query->when(is_array($filters[self::FILTER_PRODUCT_TYPES] ?? null), fn (Builder $builder) => $builder->whereIn('product_type', $filters[self::FILTER_PRODUCT_TYPES]))
            ->when(! empty($filters[self::FILTER_BRAND_IDS]), fn (Builder $builder) => $builder->whereIn('brand_id', $filters[self::FILTER_BRAND_IDS]));

        $this->applyAnyCategoryLevel($query, (array) ($filters[self::FILTER_CATEGORY_IDS] ?? []));

        if (array_key_exists(self::FILTER_TREE_CATEGORY_IDS, $filters)) {
            $query->whereIn('id', $this->getCategoryTreeProductIds($filters, $sellerId, self::ADDED_BY_SELLER));
        }

        $query->when(isset($filters[self::FILTER_STATUS]), fn (Builder $builder) => $builder->where('status', $filters[self::FILTER_STATUS]))
            ->when(is_array($filters[self::FILTER_STATUSES] ?? null), fn (Builder $builder) => $builder->whereIn('status', $filters[self::FILTER_STATUSES]))
            ->when(isset($filters[self::FILTER_REQUEST_STATUS]), fn (Builder $builder) => $builder->where('request_status', $filters[self::FILTER_REQUEST_STATUS]));
    }

    private function applyCatalogueSort(Builder $query, ?string $sortBy): void
    {
        $deliveredWithoutApprovedRefund = fn ($detail) => $detail
            ->where('delivery_status', self::DELIVERY_STATUS_DELIVERED)
            ->whereDoesntHave('refundStatus', fn (Builder $refund) => $refund->where('status', self::REFUND_STATUS_APPROVED));

        match ($sortBy) {
            self::SORT_LATEST => $query->orderByDesc('id'),
            self::SORT_OLDEST => $query->orderBy('id'),
            self::SORT_BEST_SELLING => $query->withCount([
                'orderDetails' => $deliveredWithoutApprovedRefund,
                'orderDetails as totalSoldAmount' => fn ($detail) => $deliveredWithoutApprovedRefund($detail->select(DB::raw('SUM(qty * price)'))),
            ])->orderByDesc('order_details_count'),
            self::SORT_MOST_FAVORITE => $query
                ->with(['reviews' => fn ($review) => $review->whereHas('product', fn (Builder $product) => $product->active())])
                ->withCount(['reviews' => fn ($review) => $review->whereNull('delivery_man_id')])
                ->withAvg('rating as ratings_average', 'rating')
                ->orderByDesc('reviews_count'),
            default => null,
        };
    }

    private function applyCatalogueRangeFilters(Builder $query, array $filters): void
    {
        $minPrice = $filters[self::FILTER_MIN_PRICE] ?? null;
        $maxPrice = $filters[self::FILTER_MAX_PRICE] ?? null;
        $currencyCode = $filters[self::FILTER_CURRENCY_CODE] ?? null;

        $query->when($minPrice != null && $minPrice > 0, fn (Builder $builder) => $builder->where('unit_price', '>=', Convert::usdPaymentModule($minPrice, $currencyCode)))
            ->when($maxPrice != null, fn (Builder $builder) => $builder->where('unit_price', '<=', Convert::usdPaymentModule($maxPrice, $currencyCode)));

        foreach ([self::FILTER_START_DATE => '>=', self::FILTER_END_DATE => '<='] as $key => $operator) {
            $date = $filters[$key] ?? null;

            if ($date !== null && checkDateFormatInMDYAndTime(dateTime: $date)) {
                $query->whereDate('created_at', $operator, Carbon::createFromFormat(self::CATALOGUE_DATE_FORMAT, $date));
            }
        }
    }

    private function countLoadedReviews(Collection|LengthAwarePaginatorContract $products): Collection|LengthAwarePaginatorContract
    {
        foreach ($products as $product) {
            $product->setAttribute('reviews_count', $product->total_reviews);
        }

        return $products;
    }

    private function stampFlashDealStatus(Collection|LengthAwarePaginatorContract $products): Collection|LengthAwarePaginatorContract
    {
        $now = date('Y-m-d H:i:s');

        foreach ($products as $product) {
            if (! $product->relationLoaded('flashDealProducts')) {
                continue;
            }

            $flashDeal = $product->flashDealProducts->pluck('flashDeal')->filter()->last();

            $isRunning = $flashDeal !== null
                && $flashDeal->status == 1
                && $now >= date('Y-m-d H:i:s', strtotime($flashDeal->start_date))
                && $now <= date('Y-m-d H:i:s', strtotime($flashDeal->end_date));

            $product->setAttribute('flash_deal_status', $isRunning ? 1 : 0);
            $product->setAttribute('flash_deal_end_date', $flashDeal?->end_date ?? 0);
            $product->setAttribute('flash_deal_end_at', $flashDeal?->end_at);
        }

        return $products;
    }
}
