<?php

namespace App\Http\Controllers\Web\v6;

use App\Enums\BusinessModule;
use App\Enums\StorefrontFilterOption;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Product\FilterOptionRequest;
use App\Http\Requests\Customer\Product\ListRequest;
use App\Http\Requests\Customer\Shop\VacationCheckRequest;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\ReviewService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use App\Traits\FilterOptionResponseTrait;
use App\Utils\CartManager;
use App\View\Composers\Web\ProductFilterSidebarComposer;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Fluent;

class ShopController extends Controller
{
    use FilterOptionResponseTrait;

    private const BUSINESS_MODE_SETTING = 'business_mode';

    private const BUSINESS_MODE_SINGLE = 'single';

    private const AUTHOR_TYPE_ADMIN = 'admin';

    private const CLEARANCE_OFFER = 'clearance_sale';

    private const PAGE_SIZE = 20;

    private const FEATURED_PRIORITY_SORT = 'featured_product_priority';

    private const FEATURED_RAIL_LIMIT = 12;

    private const FEATURED_RAIL_COUNTS = ['orderDetails', 'reviews', 'wishList'];

    private const PRODUCT_VIEW_STYLES = ['grid-view', 'list-view'];

    private const PRODUCT_VIEW_SESSION_KEY = 'product_view_style';

    private const SIDEBAR_PART = 'sidebar';

    private const CATEGORY_BRANCH_PART = 'category-branch:';

    private const TOTAL_SUFFIX = '_total';

    private const FILTER_OPTION_FACETS = [
        StorefrontFilterOption::BRANDS => 'brands',
        StorefrontFilterOption::AUTHORS => 'authors',
        StorefrontFilterOption::PUBLISHING_HOUSES => 'publishing_houses',
    ];

    private const FILTER_OPTION_SELECTION_KEYS = [
        'brands' => ['brand_id', 'brand_ids'],
        'authors' => ['author_id', 'author_ids'],
        'publishing_houses' => ['publishing_house_id', 'publishing_house_ids'],
    ];

    private const COUPON_SESSION_KEYS = [
        'coupon_code',
        'coupon_type',
        'coupon_bearer',
        'coupon_discount',
        'coupon_seller_id',
    ];

    private const LIST_REQUEST_KEYS = [
        'id',
        'name',
        'brand_id',
        'category_id',
        'data_from',
        'offer_type',
        'sort_by',
        'min_price',
        'max_price',
        'product_type',
        'shop_id',
        'author_id',
        'publishing_house_id',
        'search_category_value',
        'product_name',
    ];

    public function __construct(
        private readonly ShopService $shopService,
        private readonly VendorService $vendorService,
        private readonly ProductRetailService $productService,
        private readonly CategoryService $categoryService,
        private readonly BrandService $brandService,
        private readonly PublishingHouseService $publishingHouseService,
        private readonly AuthorService $authorService,
        private readonly ReviewService $reviewService,
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly StockClearanceProductService $stockClearanceProductService,
        private readonly StockClearanceSetupService $stockClearanceSetupService,
    ) {}

    public function show(ListRequest $request, string $slug): View|JsonResponse|RedirectResponse
    {
        $shop = $this->shopService->findBy(params: ['slug' => $slug], relations: ['seller']);

        if (! $shop) {
            ToastMagic::error(translate('Shop does not exist'));

            return redirect()->route('home');
        }

        if (getWebConfig(name: self::BUSINESS_MODE_SETTING) == self::BUSINESS_MODE_SINGLE && $shop['author_type'] != self::AUTHOR_TYPE_ADMIN) {
            ToastMagic::error(translate('Access denied!!'));

            return redirect()->route('home');
        }

        $this->flashUnapprovedSellerWarning($shop);
        $this->normalizeListRequest($request);

        return $this->renderShopPage($request, $shop);
    }

    public function getFilterOptions(FilterOptionRequest $request, string $slug): JsonResponse
    {
        $shop = $this->shopService->findBy(params: ['slug' => $slug], relations: ['seller']);

        abort_if($shop === null, 404);
        abort_if(getWebConfig(name: self::BUSINESS_MODE_SETTING) == self::BUSINESS_MODE_SINGLE && $shop['author_type'] != self::AUTHOR_TYPE_ADMIN, 404);

        $seller = $shop['author_type'] === self::AUTHOR_TYPE_ADMIN ? null : $this->vendorService->find(id: $shop['seller_id']);
        $scope = $this->shopScope($request, $shop);
        $type = $request[FilterOptionRequest::INPUT_TYPE];

        if ($type === StorefrontFilterOption::CATEGORIES) {
            $parentId = (int) $request[FilterOptionRequest::INPUT_PARENT_ID];
            $rootId = $this->categoryService->getFacetRootIds(ids: [$parentId])[0] ?? null;
            $branch = $rootId === null ? null : $this->getCachedCategoryBranch(shop: $shop, scope: $scope, seller: $seller, rootId: $rootId);

            return $this->getCategoryChildrenResponse(
                request: $request,
                branch: $branch === null ? null : $this->categoryService->findFacetChildren(tree: new SupportCollection([$branch]), parentId: $parentId),
            );
        }

        return $this->getFilterOptionResponse(
            request: $request,
            rows: $this->getCachedFacetPart(shop: $shop, scope: $scope, seller: $seller, part: self::FILTER_OPTION_FACETS[$type]),
        );
    }

    /** @return array<string, mixed> */
    private function getCachedFacets(Model $shop, array $scope, ?Model $seller): array
    {
        return $this->shopService->getCachedShopPageFacets(
            shop: $shop,
            clearanceOnly: $scope['clearance_only'],
            facets: fn (): array => $this->getShopPageFacets(scope: $this->withClearanceProductIds($scope), shop: $shop, seller: $seller),
        );
    }

    private function getCachedFacetPart(Model $shop, array $scope, ?Model $seller, string $part): mixed
    {
        return $this->shopService->getCachedShopPageFacetPart(
            shop: $shop,
            clearanceOnly: $scope['clearance_only'],
            part: $part,
            build: fn (): mixed => $this->getCachedFacets(shop: $shop, scope: $scope, seller: $seller)[$part],
        );
    }

    private function getCachedCategoryBranch(Model $shop, array $scope, ?Model $seller, int $rootId): ?Fluent
    {
        return $this->shopService->getCachedShopPageFacetPart(
            shop: $shop,
            clearanceOnly: $scope['clearance_only'],
            part: self::CATEGORY_BRANCH_PART.$rootId,
            build: fn (): ?Fluent => $this->getCachedFacets(shop: $shop, scope: $scope, seller: $seller)['categories']
                ->first(fn (Fluent $root): bool => (int) $root['id'] === $rootId),
        );
    }

    /** @return array<string, mixed> */
    private function getCachedSidebar(Model $shop, array $scope, ?Model $seller): array
    {
        return $this->shopService->getCachedShopPageFacetPart(
            shop: $shop,
            clearanceOnly: $scope['clearance_only'],
            part: self::SIDEBAR_PART,
            build: function () use ($shop, $scope, $seller): array {
                $facets = $this->getCachedFacets(shop: $shop, scope: $scope, seller: $seller);

                return [
                    ...$facets,
                    'categories' => $this->categoryService->getFacetBranches(tree: $facets['categories'], selectedIds: []),
                    ...$this->getOptionHeads(facets: $facets),
                ];
            },
        );
    }

    /** @return array<string, mixed> */
    private function getOptionHeads(array $facets): array
    {
        $heads = [];

        foreach (self::FILTER_OPTION_FACETS as $part) {
            $heads[$part] = $facets[$part]->take(StorefrontFilterOption::PAGE_SIZE)->values();
            $heads[$part.self::TOTAL_SUFFIX] = $facets[$part]->count();
        }

        return $heads;
    }

    /** @return array<string, mixed> */
    private function getSidebarOptions(ListRequest $request, Model $shop, array $scope, ?Model $seller, array $sidebar): array
    {
        $options = [];

        foreach (self::FILTER_OPTION_SELECTION_KEYS as $part => $keys) {
            $isSelected = collect($keys)->contains(fn (string $key): bool => $request->filled($key));

            $options[$part] = $isSelected ? $this->getCachedFacetPart(shop: $shop, scope: $scope, seller: $seller, part: $part) : $sidebar[$part];
            $options[$part.self::TOTAL_SUFFIX] = $isSelected ? null : $sidebar[$part.self::TOTAL_SUFFIX];
        }

        return $options;
    }

    public function vacationCheck(VacationCheckRequest $request): JsonResponse
    {
        $currentDate = date('Y-m-d');

        if ($request->isSellerShop()) {
            $shop = getWebConfig(name: self::BUSINESS_MODE_SETTING) == self::BUSINESS_MODE_SINGLE ? null : $this->shopService->findBy(params: ['seller_id' => $request['user_id']]);

            if ($shop === null) {
                return response()->json(['status' => 0, 'message' => translate('Shop is unavailable')]);
            }

            $snapshot = $this->shopService->getVacationSnapshot(shop: $shop);
        } else {
            $snapshot = $this->shopService->getInHouseVacationSnapshot();
        }

        if ($this->shopService->isClosedOn(snapshot: $snapshot, date: $currentDate)) {
            return response()->json(['status' => 'inactive']);
        }

        $product = $this->productService->find(id: $request['id']);

        if ($product === null) {
            return response()->json(['status' => 0, 'message' => translate('Product is unavailable')]);
        }

        unset($request['added_by']);
        $request['quantity'] = $product->minimum_order_qty;

        $cart = CartManager::add_to_cart($request);

        foreach (self::COUPON_SESSION_KEYS as $key) {
            session()->forget($key);
        }

        return response()->json($cart);
    }

    private function renderShopPage(ListRequest $request, Model $shop): View|JsonResponse
    {
        $scope = $this->shopScope($request, $shop);
        $products = $this->getShopProducts($request, $scope);
        $page = $request['page'] ?? 1;

        if ($request->ajax()) {
            return $this->listFragmentResponse(payload: [
                'total_product' => formatListTotal($products),
                'html_products' => view(themeViewName(key: 'products__ajax_partials'), [
                    'products' => $products,
                    'product_ids' => $products->pluck('id')->toArray(),
                    'singlePageProductCount' => self::PAGE_SIZE,
                    'page' => $page,
                ])->render(),
            ]);
        }

        $isInHouseShop = $shop['author_type'] === self::AUTHOR_TYPE_ADMIN;
        $seller = $isInHouseShop ? null : $this->vendorService->find(id: $shop['seller_id']);
        $facets = $this->getCachedSidebar(shop: $shop, scope: $scope, seller: $seller);
        $options = $this->getSidebarOptions(request: $request, shop: $shop, scope: $scope, seller: $seller, sidebar: $facets);
        $reviewSummary = $facets['review_summary'];

        return view(themeViewName(key: 'shop_view_page'), [
            'products' => $products,
            'categories' => $this->categoryService->expandFacetRoots(
                roots: $facets['categories'],
                selectedIds: $request->selectedCategoryIds(),
                getBranch: fn (int $rootId): ?Fluent => $this->getCachedCategoryBranch(shop: $shop, scope: $scope, seller: $seller, rootId: $rootId),
            ),
            ProductFilterSidebarComposer::DATA_OPTIONS_URL => route('vendor-shop.filter-options', array_filter([
                'slug' => $shop['slug'],
                'offer_type' => is_scalar($request['offer_type']) ? $request['offer_type'] : null,
            ])),
            'seller_id' => $shop['seller_id'],
            'products_for_review' => $facets['reviewable_product_count'],
            'featuredProductsList' => $this->getFeaturedProducts($facets['featured_product_ids']),
            'activeBrands' => $options['brands'],
            ProductFilterSidebarComposer::DATA_BRAND_TOTAL => $options['brands'.self::TOTAL_SUFFIX],
            'selectedRatings' => $request['rating'] ?? [],
            'data' => $this->getListRequestData($request),
            'ratings' => $facets['rating_counts'],
            'rattingStatusArray' => $reviewSummary['shares'],
            'stockClearanceProducts' => $this->getClearanceProductCount($scope['shop_id']),
            'stockClearanceSetup' => $this->getClearanceSetupStatus($scope['shop_id']),
            'slug' => $shop['slug'],
            'total_review' => $reviewSummary['total'],
            'avg_rating' => $reviewSummary['average'],
            'shopInfoArray' => $this->getShopInfo($shop, $reviewSummary),
            'shopPublishingHouses' => $options['publishing_houses'],
            ProductFilterSidebarComposer::DATA_PUBLISHING_HOUSE_TOTAL => $options['publishing_houses'.self::TOTAL_SUFFIX],
            'digitalProductAuthors' => $options['authors'],
            ProductFilterSidebarComposer::DATA_AUTHOR_TOTAL => $options['authors'.self::TOTAL_SUFFIX],
            'singlePageProductCount' => self::PAGE_SIZE,
            'page' => $page,
            'isInHouseShop' => $isInHouseShop,
            'isShopVerified' => $isInHouseShop ? isInHouseShopVerified() : (bool) $seller?->hasVerifiedBadge(),
        ]);
    }

    /** @return array<string, mixed> */
    private function getShopPageFacets(array $scope, Model $shop, ?Model $seller): array
    {
        $productFacets = $this->productService->getShopFacets(
            sellerId: (int) $scope['seller_id'],
            addedBy: $scope['added_by'],
            clearanceProductIds: $scope['clearance_product_ids'],
        );
        $productIds = $this->getShopProductIdQuery($scope);

        return [
            'categories' => $this->getShopCategories($scope, $productFacets['category_ids']),
            'brands' => $this->getShopBrands($scope, $productFacets['brand_ids']),
            'rating_counts' => $productFacets['rating_counts'],
            'review_summary' => $this->getShopReviewSummary($scope),
            'publishing_houses' => $this->getShopPublishingHouses($scope, $productIds),
            'authors' => $this->getShopAuthors($scope, $productIds),
            'reviewable_product_count' => $this->getReviewableProductCount($shop, $seller),
            'featured_product_ids' => $this->getFeaturedProductIds($shop, $seller),
        ];
    }

    /** @return array<string, mixed> */
    private function shopScope(ListRequest $request, Model $shop): array
    {
        $isInHouse = $shop['author_type'] === self::AUTHOR_TYPE_ADMIN;
        $sellerId = $shop['seller_id'] == 0 ? 0 : $shop['seller_id'];

        return [
            'added_by' => $isInHouse ? ProductRetailService::ADDED_BY_ADMIN : ProductRetailService::ADDED_BY_SELLER,
            'seller_id' => $sellerId,
            'shop_id' => $isInHouse ? 0 : $shop['id'],
            'clearance_only' => $request['offer_type'] === self::CLEARANCE_OFFER,
        ];
    }

    /** @return array<string, mixed> */
    private function withClearanceProductIds(array $scope): array
    {
        return [
            ...$scope,
            'clearance_product_ids' => $scope['clearance_only']
                ? $this->stockClearanceProductService->getProductIds(running: true)
                : null,
            'brand_clearance_product_ids' => $scope['clearance_only']
                ? $this->getBrandClearanceProductIds($scope['seller_id'])
                : null,
        ];
    }

    /** @return array<int, int> */
    private function getBrandClearanceProductIds(mixed $sellerId): array
    {
        return $sellerId
            ? $this->stockClearanceProductService->getProductIds(
                addedBy: ShopService::AUTHOR_TYPE_VENDOR,
                vendorId: (int) $sellerId,
                running: true,
            )
            : $this->stockClearanceProductService->getProductIds(running: true);
    }

    private function getShopProductIdQuery(array $scope): Builder
    {
        return $this->productService->getActiveIdQuery(filters: $this->ownershipFilters($scope) + $this->clearanceIdFilter($scope));
    }

    /** @return array<string, mixed> */
    private function ownershipFilters(array $scope): array
    {
        $filters = [ProductRetailService::FILTER_ACTIVE => true];

        if ($scope['added_by'] === ProductRetailService::ADDED_BY_ADMIN) {
            $filters['added_by_user'] = ProductRetailService::ADDED_BY_ADMIN;
        }

        if ($scope['seller_id'] && $scope['added_by'] === ProductRetailService::ADDED_BY_SELLER) {
            $filters['added_by_user'] = ProductRetailService::ADDED_BY_SELLER;
            $filters['seller_id'] = $scope['seller_id'];
        }

        return $filters;
    }

    /** @return array<string, mixed> */
    private function clearanceIdFilter(array $scope): array
    {
        return $scope['clearance_only'] ? ['id' => $scope['clearance_product_ids']] : [];
    }

    private function getShopProducts(ListRequest $request, array $scope): LengthAwarePaginator
    {
        $filters = $request->filters();

        return $this->productService
            ->getShopProductList(
                requestData: [
                    ...$filters,
                    ...$this->resolvePublisherFilters($filters),
                    ...$this->resolveAuthorFilters($filters),
                    ...$this->resolveCategoryTreeFilters($filters),
                    ...$this->resolveKeywordFilters($filters),
                    ProductRetailService::FILTER_SORT_BY => $request['sort_by'],
                ],
                sellerId: (int) $scope['seller_id'],
                addedBy: $scope['added_by'],
                currencyCode: session('currency_code'),
                dataLimit: self::PAGE_SIZE,
                page: max(1, (int) $request['page']),
            )
            ->appends($request->all());
    }

    /** @return array<string, mixed> */
    private function resolvePublisherFilters(array $filters): array
    {
        $publishingHouseId = $filters[ProductRetailService::FILTER_PUBLISHING_HOUSE_ID] ?? null;
        $publishingHouseIds = $filters[ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS] ?? [];
        $resolved = [];

        if (($publishingHouseId != '' && $publishingHouseId == 0) || in_array(0, (array) $publishingHouseIds)) {
            $resolved[ProductRetailService::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS] = $this->publishingHouseService->getAttachedProductIdQuery();
        }

        if (! empty($publishingHouseIds)) {
            $resolved[ProductRetailService::FILTER_SELECTED_PUBLISHER_PRODUCT_IDS] = $this->publishingHouseService
                ->getAttachedProductIdQuery(ownerIds: (array) $publishingHouseIds);
        }

        return $resolved;
    }

    /** @return array<string, mixed> */
    private function resolveAuthorFilters(array $filters): array
    {
        $authorId = $filters[ProductRetailService::FILTER_AUTHOR_ID] ?? null;
        $authorIds = $filters[ProductRetailService::FILTER_AUTHOR_IDS] ?? [];
        $resolved = [];

        if (($authorId != '' && $authorId == 0) || in_array(0, (array) $authorIds)) {
            $resolved[ProductRetailService::FILTER_ATTACHED_AUTHOR_PRODUCT_IDS] = $this->authorService->getAttachedProductIdQuery();
        }

        if (! empty($authorIds) && is_array($authorIds)) {
            $resolved[ProductRetailService::FILTER_SELECTED_AUTHOR_PRODUCT_IDS] = $this->authorService
                ->getAttachedProductIdQuery(ownerIds: $authorIds);
        }

        return $resolved;
    }

    /** @return array<string, mixed> */
    private function resolveCategoryTreeFilters(array $filters): array
    {
        if (! $this->productService->hasCategoryTreeFilter($filters)) {
            return [];
        }

        $categoryIds = $filters[ProductRetailService::FILTER_CATEGORY_IDS] ?? [];

        $filterCategoryIds = ! empty($categoryIds) && is_array($categoryIds)
            ? $this->categoryService->getCategoryIdsForFilter(
                categoryIds: $categoryIds,
                subCategoryIds: (array) ($filters[ProductRetailService::FILTER_SUB_CATEGORY_IDS] ?? []),
                subSubCategoryIds: (array) ($filters[ProductRetailService::FILTER_SUB_SUB_CATEGORY_IDS] ?? []),
            )
            : $this->categoryService->getCategoryIdsForFilter(
                categoryIds: [$filters[ProductRetailService::FILTER_CATEGORY_ID] ?? null],
                subCategoryIds: [$filters[ProductRetailService::FILTER_SUB_CATEGORY_ID] ?? null],
                subSubCategoryIds: [$filters[ProductRetailService::FILTER_SUB_SUB_CATEGORY_ID] ?? null],
            );

        return [
            ProductRetailService::FILTER_TREE_CATEGORY_IDS => $filterCategoryIds['category_ids'],
            ProductRetailService::FILTER_TREE_SUB_CATEGORY_IDS => $filterCategoryIds['sub_category_ids'],
            ProductRetailService::FILTER_TREE_SUB_SUB_CATEGORY_IDS => $filterCategoryIds['sub_sub_category_ids'],
        ];
    }

    /** @return array<string, mixed> */
    private function resolveKeywordFilters(array $filters): array
    {
        $keyword = $this->productService->getStorefrontSearchKeyword($filters);

        if ($keyword === null) {
            return [];
        }

        return [
            ProductRetailService::FILTER_KEYWORD_AUTHOR_PRODUCT_IDS => $this->authorService->getMatchingProductIds($keyword),
            ProductRetailService::FILTER_KEYWORD_PUBLISHER_PRODUCT_IDS => $this->publishingHouseService->getMatchingProductIds($keyword),
        ];
    }

    private function getShopCategories(array $scope, array $categoryIds): SupportCollection
    {
        return $this->categoryService->getShopCategoryList(
            categoryIds: $categoryIds,
            addedBy: $scope['added_by'],
            sellerId: $scope['added_by'] === ProductRetailService::ADDED_BY_ADMIN ? null : (int) $scope['seller_id'],
            clearanceOnly: $scope['clearance_only'],
        );
    }

    private function getShopBrands(array $scope, array $brandIds): SupportCollection
    {
        return $this->brandService->getShopBrandList(
            brandIds: $brandIds,
            addedBy: $scope['added_by'],
            sellerId: $scope['seller_id'] ?: null,
            clearanceProductIds: $scope['brand_clearance_product_ids'],
        );
    }

    private function getShopPublishingHouses(array $scope, Builder $productIds): SupportCollection
    {
        return $this->publishingHouseService->getFacetRowsRankedByProducts(
            unattachedProductCount: $this->getUnattachedDigitalCount(
                $scope,
                $productIds,
                $this->publishingHouseService->getAttachedProductIdQuery(),
            ),
            productIds: $productIds,
            sellerId: $scope['seller_id'] ?: null,
            clearanceProductIds: $scope['clearance_product_ids'],
        );
    }

    private function getShopAuthors(array $scope, Builder $productIds): SupportCollection
    {
        return $this->authorService->getFacetRowsRankedByProducts(
            unattachedProductCount: $this->getUnattachedDigitalCount(
                $scope,
                $productIds,
                $this->authorService->getAttachedProductIdQuery(),
            ),
            productIds: $productIds,
            sellerId: $scope['seller_id'] ?: null,
            clearanceProductIds: $scope['clearance_product_ids'],
        );
    }

    private function getUnattachedDigitalCount(array $scope, Builder $productIds, Builder $attachedProductIdQuery): int
    {
        $filters = [
            ProductRetailService::FILTER_ACTIVE => true,
            ProductRetailService::FILTER_EXCLUDE_IDS => $attachedProductIdQuery,
            'product_type' => ProductRetailService::PRODUCT_TYPE_DIGITAL,
            'id' => $productIds,
        ];

        if ($scope['seller_id']) {
            $filters['user_id'] = $scope['seller_id'];
            $filters['added_by'] = ProductRetailService::ADDED_BY_SELLER;
        }

        return $this->productService->count(filters: $filters);
    }

    /** @return array<string, mixed> */
    private function getShopInfo(Model $shop, array $reviewSummary): array
    {
        return $this->shopService->getShopInfo(
            shop: $shop,
            averageRating: $reviewSummary['average'],
            totalReview: $reviewSummary['total'],
            totalOrder: $this->shopService->getCachedOrderCount(
                shop: $shop,
                orderCount: $this->orderDailySummaryService->getOrderCountResolver(),
            ),
        );
    }

    /** @return array{average: float|int|null, total: int, shares: array<string, float|int>} */
    private function getShopReviewSummary(array $scope): array
    {
        $summary = $this->reviewService->getStarRatingSummary(filters: [
            'status' => 1,
            ReviewService::FILTER_PRODUCT_OWNER => [
                'added_by' => $scope['added_by'],
                'seller_id' => $scope['added_by'] === ProductRetailService::ADDED_BY_SELLER ? (int) $scope['seller_id'] : null,
                'business_module' => BusinessModule::RETAIL,
            ],
            ...($scope['clearance_only'] ? ['product_id' => $scope['clearance_product_ids']] : []),
        ]);

        return [
            'average' => $summary['average_rating'],
            'total' => $summary['rating_count'],
            'shares' => [
                'positive' => $summary['positive_percentage'],
                'good' => $summary['good_percentage'],
                'neutral' => $summary['neutral_percentage'],
                'negative' => $summary['negative_percentage'],
            ],
        ];
    }

    /** @return array<int, int> */
    private function getFeaturedProductIds(Model $shop, ?Model $seller): array
    {
        if ($shop['author_type'] !== self::AUTHOR_TYPE_ADMIN && $seller === null) {
            return [];
        }

        $filters = [ProductRetailService::FILTER_ACTIVE => true, 'featured' => 1];

        if ($shop['author_type'] === self::AUTHOR_TYPE_ADMIN) {
            $filters['added_by_user'] = ProductRetailService::ADDED_BY_ADMIN;
        } else {
            $filters['added_by_user'] = ProductRetailService::ADDED_BY_SELLER;
            $filters['seller_id'] = $seller->id;
        }

        return $this->productService->getList(
            dataLimit: self::FEATURED_RAIL_LIMIT,
            page: 1,
            withCount: self::FEATURED_RAIL_COUNTS,
            filters: $filters,
            sortBy: self::FEATURED_PRIORITY_SORT,
        )->getCollection()->map(fn (Model $product): int => (int) $product->id)->all();
    }

    private function getFeaturedProducts(array $productIds): Collection
    {
        if ($productIds === []) {
            return Collection::make();
        }

        $positions = array_flip($productIds);
        $customerId = Auth::guard('customer')->id() ?? 0;

        return $this->productService->getList(
            dataLimit: 'all',
            relations: [
                'seller.shop',
                'reviews',
                'wishList' => fn ($relation) => $relation->where('customer_id', $customerId),
                'compareList' => fn ($relation) => $relation->where('user_id', $customerId),
                'clearanceSale' => fn ($relation) => $relation->active(),
            ],
            withCount: self::FEATURED_RAIL_COUNTS,
            filters: [ProductRetailService::FILTER_ACTIVE => true, 'id' => $productIds],
            sortBy: self::FEATURED_PRIORITY_SORT,
        )->sortBy(fn (Model $product): int => $positions[(int) $product->id] ?? PHP_INT_MAX)->values();
    }

    private function getReviewableProductCount(Model $shop, ?Model $seller): int
    {
        if ($shop['author_type'] === self::AUTHOR_TYPE_ADMIN) {
            return $this->productService->count(filters: [
                ProductRetailService::FILTER_ACTIVE => true,
                'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            ]);
        }

        return $seller === null ? 0 : $this->productService->count(filters: [
            ProductRetailService::FILTER_ACTIVE => true,
            'added_by' => ProductRetailService::ADDED_BY_SELLER,
            'user_id' => $seller->id,
        ]);
    }

    private function getClearanceProductCount(mixed $shopId): int
    {
        return $this->stockClearanceProductService->count(filters: [
            StockClearanceProductService::FILTER_ACTIVE => true,
            'shop_id' => $shopId,
        ]);
    }

    private function getClearanceSetupStatus(mixed $shopId): mixed
    {
        return $this->stockClearanceSetupService->findBy(params: ['shop_id' => $shopId], relations: [])?->is_active ?? 0;
    }

    private function normalizeListRequest(ListRequest $request): void
    {
        if ($request->has('category_ids')) {
            $request->merge([
                'category_ids' => array_filter(
                    (array) $request['category_ids'],
                    static fn ($value): bool => ! is_null($value) && $value != 'all',
                ),
            ]);
        }

        if ($request->has('search_category_value') && ! $request->has('category_ids')) {
            unset($request['search_category_value']);
        }
    }

    /** @return array<string, mixed> */
    private function getListRequestData(ListRequest $request): array
    {
        if ($request->has('product_view') && in_array($request['product_view'], self::PRODUCT_VIEW_STYLES, true)) {
            session()->put(self::PRODUCT_VIEW_SESSION_KEY, $request['product_view']);
        }

        $data = [];

        foreach (self::LIST_REQUEST_KEYS as $key) {
            $data[$key] = $request[$key];
        }

        $data['page_no'] = $request['page'];
        $data['page'] = $request['page'] ?? 1;

        return $data;
    }

    private function flashUnapprovedSellerWarning(Model $shop): void
    {
        if ($shop['author_type'] === self::AUTHOR_TYPE_ADMIN) {
            return;
        }

        $seller = $this->vendorService->findBy(params: [
            'id' => $shop['seller_id'],
            'status' => VendorService::STATUS_APPROVED,
        ]);

        if ($seller === null) {
            ToastMagic::warning(translate('Not found'));
        }
    }
}
