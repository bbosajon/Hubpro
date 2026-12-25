<?php

namespace App\Http\Controllers\Web\v6;

use App\Enums\StorefrontFilterOption;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Product\FilterOptionRequest;
use App\Http\Requests\Customer\Product\FilterRequest;
use App\Http\Requests\Customer\Product\ListRequest;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\Deal\FeaturedDealService;
use App\Services\New\Deal\FlashDealProductService;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\RobotsMetaContentService;
use App\Services\New\ShopService;
use App\Services\ProductRecommendationService;
use App\Traits\FilterOptionResponseTrait;
use App\View\Composers\Web\ProductFilterSidebarComposer;
use Closure;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;

class ProductListController extends Controller
{
    use FilterOptionResponseTrait;

    private const FILTER_OPTION_CONTEXT_KEYS = [
        ProductRetailService::FILTER_OFFER_TYPE,
        ProductRetailService::FILTER_FLASH_DEALS_ID,
        ProductRetailService::FILTER_DATA_FROM,
    ];

    private const THEME_ASTER = 'theme_aster';

    private const PAGE_SIZE = 20;

    private const FILTER_PAGE_SIZE = 25;

    private const PER_PAGE_PRODUCT_KEY = 'per_page_product';

    private const PRODUCT_VIEW_SESSION_KEY = 'product_view_style';

    private const DEFAULT_AJAX_PARTIAL = 'web-views.products._ajax-products';

    private const ASTER_FILTER_TAGS_PARTIAL = 'theme-views.product._selected_filter_tags';

    private const FLASH_DEAL_PRODUCTS_VIEW_DATA_KEYS = [
        'id',
        'name',
        'data_from',
        'sort_by',
        'page_no' => 'page',
        'min_price',
        'max_price',
        'product_type',
        'search_category_value',
    ];

    private const SHOP_ID_KEY = 'shop_id';

    private const CATEGORY_POSITION_FILTERS = [
        CategoryService::POSITION_CATEGORY => ProductRetailService::FILTER_CATEGORY_ID,
        CategoryService::POSITION_SUB_CATEGORY => ProductRetailService::FILTER_SUB_CATEGORY_ID,
        CategoryService::POSITION_SUB_SUB_CATEGORY => ProductRetailService::FILTER_SUB_SUB_CATEGORY_ID,
    ];

    private ?Model $runningFeaturedDeal = null;

    private bool $isRunningFeaturedDealResolved = false;

    public function __construct(
        private readonly ProductRetailService $productService,
        private readonly CategoryService $categoryService,
        private readonly BrandService $brandService,
        private readonly AuthorService $authorService,
        private readonly PublishingHouseService $publishingHouseService,
        private readonly StockClearanceProductService $stockClearanceProductService,
        private readonly StockClearanceSetupService $stockClearanceSetupService,
        private readonly FlashDealProductService $flashDealProductService,
        private readonly FlashDealService $flashDealService,
        private readonly FeaturedDealService $featuredDealService,
        private readonly RobotsMetaContentService $robotsMetaContentService,
        private readonly ShopService $shopService,
    ) {}

    public function index(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $searchKeyword = $request->filled('name') ? $request['name'] : $request->input('product_name');

        if ($searchKeyword) {
            dispatch(fn () => app(ProductRecommendationService::class)->recordSearch($searchKeyword))->afterResponse();
        }

        return $this->renderList(request: $request, pageTitle: $this->getSearchPageTitle($request));
    }

    public function brandProducts(ListRequest $request, string $slug): View|JsonResponse|RedirectResponse
    {
        $brand = $this->productService->isBrandVisible()
            ? $this->brandService->findBy(params: ['slug' => $slug, 'status' => 1], relations: ['seo'])
            : null;

        if (! $brand) {
            ToastMagic::warning(translate('Not found'));

            return redirect()->route('home');
        }

        $this->mergeRouteFilters($request, [
            ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_BRAND,
            ProductRetailService::FILTER_BRAND_ID => $brand['id'],
        ]);

        return $this->renderList(
            request: $request,
            pageTitle: $this->getEntityPageTitle($brand['name']),
            metaData: $brand?->seo,
        );
    }

    public function categoryProducts(ListRequest $request, string $slug): View|JsonResponse|RedirectResponse
    {
        $category = $this->categoryService->findBySlug(slug: $slug);

        if (! $category) {
            ToastMagic::warning(translate('Not found'));

            return redirect()->route('home');
        }

        $this->mergeRouteFilters($request, [
            ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_CATEGORY,
            self::CATEGORY_POSITION_FILTERS[$this->categoryService->getFilterPosition(category: $category)] => $category['id'],
        ]);

        return $this->renderList(
            request: $request,
            pageTitle: $this->getEntityPageTitle($category['name']),
            metaData: $category?->seo,
        );
    }

    public function featuredProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_FEATURED]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Featured Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_FEATURED_PRODUCTS]),
        );
    }

    public function featuredDealProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FEATURED_DEAL]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Featured Deal Products'),
            metaData: $this->getRunningFeaturedDeal()?->seo,
        );
    }

    public function latestProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_LATEST]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Latest Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_LATEST_PRODUCTS]),
        );
    }

    public function bestSellingProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_BEST_SELLING]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Best Selling Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_BEST_SELLING_PRODUCTS]),
        );
    }

    public function topRatedProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_TOP_RATED]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Top Rated Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_TOP_RATED_PRODUCTS]),
        );
    }

    public function mostFavoriteProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_MOST_FAVORITE]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Most Favorite Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_MOST_FAVORITE_PRODUCTS]),
        );
    }

    public function discountedProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_DISCOUNTED]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Discounted Products'),
            metaData: $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::PAGE_NAME_DISCOUNTED_PRODUCTS]),
        );
    }

    public function clearanceSaleProducts(ListRequest $request): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_CLEARANCE_SALE]);

        return $this->renderList(
            request: $request,
            pageTitle: translate('Clearance Sale Products'),
            metaData: $this->stockClearanceSetupService
                ->findBy(params: ['setup_by' => StockClearanceSetupService::SETUP_BY_ADMIN])?->seo,
        );
    }

    public function flashDealProducts(ListRequest $request, string $id): View|JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [
            ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FLASH_DEALS,
            ProductRetailService::FILTER_FLASH_DEALS_ID => $id,
        ]);

        $this->mergeSearchFromProductName($request);

        $deal = $this->getRunningFlashDeal($id);

        if ($deal === null) {
            ToastMagic::warning(translate('Not found'));

            return redirect()->route('home');
        }

        return $this->renderFlashDealList($request, $deal);
    }

    public function filterFlashDealProducts(ListRequest $request, string $id): JsonResponse|RedirectResponse
    {
        $this->mergeRouteFilters($request, [ProductRetailService::FILTER_FLASH_DEALS_ID => $id]);

        $priceRangeResponse = $this->rejectInvalidPriceRange($request);

        if ($priceRangeResponse !== null) {
            return $priceRangeResponse;
        }

        $this->mergeSearchFromProductName($request);

        $type = $request->filled(ProductRetailService::FILTER_FLASH_DEALS_ID)
            ? ProductRetailService::OFFER_FLASH_DEALS
            : null;

        $this->normalizeListRequest($request);

        $viewData = $this->getFlashDealProductsViewData($request);
        $paginatedProducts = $this->withListQuery($this->productService->getStorefrontList(
            filters: $this->resolveFilters($request, $type),
            sortBy: $request['sort_by'],
            currencyCode: session('currency_code'),
            type: $type,
            dataLimit: self::PAGE_SIZE,
            page: $this->getRequestedPage($request),
        ), $viewData);

        return response()->json([
            'html_products' => view(themeViewName(key: 'products__ajax_partials'), [
                'products' => $paginatedProducts,
                'paginate_count' => $paginatedProducts->lastPage(),
                'page' => $paginatedProducts->currentPage(),
                'request_data' => $viewData,
                'singlePageProductCount' => self::PAGE_SIZE,
                'data' => $viewData,
            ])->render(),
            'html_tags' => $this->renderSelectedFilterTags($request),
            'products_count' => $paginatedProducts->total(),
            'products' => $paginatedProducts,
            'singlePageProductCount' => self::PAGE_SIZE,
        ]);
    }

    public function filterProducts(FilterRequest $request): JsonResponse|RedirectResponse
    {
        $priceRangeResponse = $this->rejectInvalidPriceRange($request);

        if ($priceRangeResponse !== null) {
            return $priceRangeResponse;
        }

        $this->rememberProductViewStyle($request);

        $singlePageProductCount = (int) ($request[self::PER_PAGE_PRODUCT_KEY] ?? self::FILTER_PAGE_SIZE);
        $shopScope = $this->getShopScope($request);
        $viewData = $request->viewData();

        $this->normalizeListRequest($request);

        $paginatedProducts = $this->withListQuery($this->productService->getStorefrontList(
            filters: $this->resolveFilters($request, null),
            sortBy: $request['sort_by'],
            sellerId: $shopScope['seller_id'],
            addedBy: $shopScope['added_by'],
            currencyCode: session('currency_code'),
            dataLimit: $singlePageProductCount,
            page: $this->getRequestedPage($request),
        ), $viewData);

        return response()->json([
            'html_products' => view(themeViewName(key: 'products__ajax_partials'), [
                'products' => $paginatedProducts,
                'paginate_count' => $paginatedProducts->lastPage(),
                'page' => $paginatedProducts->currentPage(),
                'request_data' => $viewData,
                'singlePageProductCount' => $singlePageProductCount,
                'data' => $viewData,
            ])->render(),
            'html_tags' => $this->renderSelectedFilterTags($request),
            'products_count' => $paginatedProducts->total(),
            'products' => $paginatedProducts,
            'singlePageProductCount' => $singlePageProductCount,
        ]);
    }

    public function getFilterOptions(FilterOptionRequest $request): JsonResponse
    {
        return $this->renderFilterOptions(request: $request, type: null, dealId: null);
    }

    public function getFlashDealFilterOptions(FilterOptionRequest $request, string $id): JsonResponse
    {
        $this->mergeRouteFilters($request, [
            ProductRetailService::FILTER_OFFER_TYPE => ProductRetailService::OFFER_FLASH_DEALS,
            ProductRetailService::FILTER_FLASH_DEALS_ID => $id,
        ]);

        $deal = $this->getRunningFlashDeal($id);

        abort_if($deal === null, 404);

        return $this->renderFilterOptions(request: $request, type: ProductRetailService::OFFER_FLASH_DEALS, dealId: (int) $deal->id);
    }

    private function renderFilterOptions(FilterOptionRequest $request, ?string $type, ?int $dealId): JsonResponse
    {
        return match ($request[FilterOptionRequest::INPUT_TYPE]) {
            StorefrontFilterOption::CATEGORIES => $this->getCategoryChildrenResponse(
                request: $request,
                branch: $this->categoryService->getCachedFacetChildren(
                    ...$this->getCategoryFacetArguments($request, $type),
                    parentId: (int) $request[FilterOptionRequest::INPUT_PARENT_ID],
                ),
            ),
            StorefrontFilterOption::BRANDS => $this->getFilterOptionResponse(request: $request, rows: $this->getActiveBrands($request)),
            StorefrontFilterOption::AUTHORS => $this->getFilterOptionResponse(request: $request, rows: $dealId === null
                ? $this->getAuthorFacetRows()
                : $this->getFlashDealAuthors($dealId, $this->flashDealProductService->getCachedProductIds(dealId: $dealId))),
            StorefrontFilterOption::PUBLISHING_HOUSES => $this->getFilterOptionResponse(request: $request, rows: $dealId === null
                ? $this->publishingHouseService->getCachedFacetRowsRankedByProducts(unattachedProductCount: $this->getUnattachedDigitalCount(null, $this->publishingHouseService->getAttachedProductIdQuery()))
                : $this->getFlashDealPublishingHouses($dealId, $this->flashDealProductService->getCachedProductIds(dealId: $dealId))),
        };
    }

    private function getAuthorFacetRows(): Collection
    {
        return $this->authorService->getCachedFacetRowsRankedByProducts(
            unattachedProductCount: $this->getUnattachedDigitalCount(null, $this->authorService->getAttachedProductIdQuery()),
        );
    }

    private function getFilterOptionsUrl(ListRequest $request, ?Model $flashDeal = null): string
    {
        if ($flashDeal !== null) {
            return route('flash-deals.filter-options', ['id' => $flashDeal->id]);
        }

        $context = [];

        foreach (self::FILTER_OPTION_CONTEXT_KEYS as $key) {
            if ($request->filled($key) && is_scalar($request[$key])) {
                $context[$key] = $request[$key];
            }
        }

        return route('products.filter-options', $context);
    }

    /**
     * @return array{seller_id: ?int, added_by: ?string}
     */
    private function getShopScope(FilterRequest $request): array
    {
        if (! $request->has(self::SHOP_ID_KEY)) {
            return ['seller_id' => null, 'added_by' => null];
        }

        $shopId = (int) $request[self::SHOP_ID_KEY];

        return $shopId === ShopService::IN_HOUSE_ID
            ? ['seller_id' => ShopService::IN_HOUSE_ID, 'added_by' => ProductRetailService::ADDED_BY_ADMIN]
            : [
                'seller_id' => (int) $this->shopService->find(id: $shopId)?->seller_id,
                'added_by' => ProductRetailService::ADDED_BY_SELLER,
            ];
    }

    private function renderSelectedFilterTags(ListRequest $request): string
    {
        if (theme_root_path() !== self::THEME_ASTER) {
            return '';
        }

        return view(self::ASTER_FILTER_TAGS_PARTIAL, [
            ...$this->getSelectedFilterTags($request),
            'selectedRatings' => $request[ProductRetailService::FILTER_RATING] ?? [],
            'sort_by' => $request['sort_by'],
        ])->render();
    }

    private function mergeSearchFromProductName(ListRequest $request): void
    {
        if (! $request->filled(ProductRetailService::FILTER_PRODUCT_NAME)) {
            return;
        }

        $this->mergeRouteFilters($request, [
            ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
            ProductRetailService::FILTER_SEARCH => $request[ProductRetailService::FILTER_PRODUCT_NAME],
        ]);
    }

    private function getRunningFlashDeal(mixed $id): ?Model
    {
        if (! is_numeric($id)) {
            return null;
        }

        return $this->flashDealService
            ->getCachedRunningDeals(relations: ['seo'], withCount: ['products'], locale: getDefaultLanguage())
            ->firstWhere('id', (int) $id);
    }

    private function renderFlashDealList(ListRequest $request, Model $deal): View|JsonResponse
    {
        $this->rememberProductViewStyle($request);

        $viewData = $request->viewData();

        $this->normalizeListRequest($request);

        $filters = $this->resolveFilters($request, ProductRetailService::OFFER_FLASH_DEALS);

        $ratings = $this->productService->getStorefrontRatingCounts(
            filters: $filters,
            sortBy: $request['sort_by'],
            currencyCode: session('currency_code'),
            type: ProductRetailService::OFFER_FLASH_DEALS,
        );

        $paginatedProducts = $this->withListQuery($this->productService->getStorefrontList(
            filters: [...$filters, ProductRetailService::FILTER_RATING_BAND => $request[ProductRetailService::FILTER_RATINGS]],
            sortBy: $request['sort_by'],
            currencyCode: session('currency_code'),
            type: ProductRetailService::OFFER_FLASH_DEALS,
            dataLimit: self::PAGE_SIZE,
            page: $this->getRequestedPage($request),
        ), $viewData);
        $productIds = $paginatedProducts->pluck('id')->toArray();
        $dealProductIds = $this->flashDealProductService->getCachedProductIds(dealId: $deal->id);

        if ($request->ajax()) {
            return $this->listFragmentResponse(payload: [
                'total_product' => formatListTotal($paginatedProducts),
                'html_products' => view(themeViewName(key: 'products__ajax_partials'), [
                    'products' => $paginatedProducts,
                    'product_ids' => $productIds,
                    'singlePageProductCount' => self::PAGE_SIZE,
                    'page' => $paginatedProducts->currentPage(),
                ])->render(),
            ]);
        }

        return view(themeViewName(key: 'flash_deals'), [
            'pageTitleContent' => translate('Flash Deal Products'),
            'products' => $paginatedProducts,
            'paginate_count' => $paginatedProducts->lastPage(),
            'data' => $viewData,
            'ratings' => $ratings,
            'selectedRatings' => $request[ProductRetailService::FILTER_RATING] ?? [],
            'product_ids' => $productIds,
            ...$this->getSidebarBrands($request),
            'productCategories' => $this->getCategoryTree($request, ProductRetailService::OFFER_FLASH_DEALS),
            'publishingHouses' => $this->getFlashDealPublishingHouses((int) $deal->id, $dealProductIds),
            'digitalProductAuthors' => $this->getFlashDealAuthors((int) $deal->id, $dealProductIds),
            'deal' => $deal,
            'singlePageProductCount' => self::PAGE_SIZE,
            'page' => $paginatedProducts->currentPage(),
            'robotsMetaContentData' => $deal?->seo,
            ProductFilterSidebarComposer::DATA_OPTIONS_URL => $this->getFilterOptionsUrl($request, $deal),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFlashDealProductsViewData(ListRequest $request): array
    {
        $data = [];

        foreach (self::FLASH_DEAL_PRODUCTS_VIEW_DATA_KEYS as $dataKey => $requestKey) {
            $data[is_int($dataKey) ? $requestKey : $dataKey] = $request[$requestKey];
        }

        if ($request->has(self::SHOP_ID_KEY)) {
            $data[self::SHOP_ID_KEY] = $request[self::SHOP_ID_KEY];
        }

        return $data;
    }

    private function mergeRouteFilters(ListRequest $request, array $filters): void
    {
        $request->merge($filters);
        request()->merge($filters);
    }

    private function renderList(
        ListRequest $request,
        string $pageTitle,
        ?Model $metaData = null,
        ?string $type = null,
    ): View|JsonResponse|RedirectResponse {
        $priceRangeResponse = $this->rejectInvalidPriceRange($request);

        if ($priceRangeResponse !== null) {
            return $priceRangeResponse;
        }

        $this->rememberProductViewStyle($request);

        $viewData = $request->viewData();

        $this->normalizeListRequest($request);

        $filters = $this->resolveFilters($request, $type);

        $products = $this->withListQuery($this->productService->getStorefrontList(
            filters: $filters,
            sortBy: $request['sort_by'],
            currencyCode: session('currency_code'),
            type: $type,
            dataLimit: self::PAGE_SIZE,
            page: $this->getRequestedPage($request),
            isRatingCounted: theme_root_path() === self::THEME_ASTER,
        ), $viewData);

        return theme_root_path() === self::THEME_ASTER
            ? $this->getAsterPayload($request, $products, $viewData, $pageTitle, $metaData, $filters, $type)
            : $this->getDefaultPayload($request, $products, $viewData, $pageTitle, $metaData);
    }

    private function getDefaultPayload(
        ListRequest $request,
        LengthAwarePaginator $paginatedProducts,
        array $viewData,
        string $pageTitle,
        ?Model $metaData,
    ): View|JsonResponse {
        if ($request->ajax()) {
            return $this->listFragmentResponse(payload: [
                'total_product' => formatListTotal($paginatedProducts),
                'html_products' => view(self::DEFAULT_AJAX_PARTIAL, ['products' => $paginatedProducts])->render(),
            ]);
        }

        return view(themeViewName(key: 'products_view_page'), [
            'pageTitleContent' => $pageTitle,
            'products' => $paginatedProducts,
            'data' => $viewData,
            ...$this->getSidebarBrands($request),
            'categories' => $this->getCategoryTree($request),
            'robotsMetaContentData' => $metaData,
            'digitalProductAuthors' => $this->getAuthorFacetRows(),
            ProductFilterSidebarComposer::DATA_OPTIONS_URL => $this->getFilterOptionsUrl($request),
        ]);
    }

    private function getAsterPayload(
        ListRequest $request,
        LengthAwarePaginator $paginatedProducts,
        array $viewData,
        string $pageTitle,
        ?Model $metaData,
        array $filters,
        ?string $type,
    ): View|JsonResponse {
        $ratings = $this->productService->getStorefrontRatingCounts(
            filters: $filters,
            sortBy: $request['sort_by'],
            currencyCode: session('currency_code'),
            type: $type,
        );
        $productIds = $paginatedProducts->pluck('id')->toArray();
        $selectedRatings = $request['rating'] ?? [];

        if ($request->ajax()) {
            return $this->listFragmentResponse(payload: [
                'total_product' => formatListTotal($paginatedProducts),
                'html_products' => view(themeViewName(key: 'products__ajax_partials'), [
                    'products' => $paginatedProducts,
                    'product_ids' => $productIds,
                    'singlePageProductCount' => self::PAGE_SIZE,
                    'page' => $request['page'] ?? 1,
                ])->render(),
                'html_tags' => view(self::ASTER_FILTER_TAGS_PARTIAL, [
                    ...$this->getSelectedFilterTags($request),
                    'selectedRatings' => $selectedRatings,
                    'sort_by' => $request['sort_by'],
                ])->render(),
            ]);
        }

        return view(themeViewName(key: 'products_view_page'), [
            'pageTitleContent' => $pageTitle,
            'products' => $paginatedProducts,
            'data' => $viewData,
            'ratings' => $ratings,
            'selectedRatings' => $selectedRatings,
            'product_ids' => $productIds,
            ...$this->getSidebarBrands($request),
            'categories' => $this->getCategoryTree($request),
            'singlePageProductCount' => self::PAGE_SIZE,
            'page' => $request['page'] ?? 1,
            ...$this->getSelectedFilterTags($request),
            'sort_by' => $request['sort_by'],
            'robotsMetaContentData' => $metaData,
            'digitalProductAuthors' => $this->getAuthorFacetRows(),
            ProductFilterSidebarComposer::DATA_OPTIONS_URL => $this->getFilterOptionsUrl($request),
        ]);
    }

    private function withListQuery(LengthAwarePaginator $products, array $viewData): LengthAwarePaginator
    {
        return $products->withQueryString()->appends($viewData);
    }

    private function getRequestedPage(ListRequest $request): int
    {
        $page = filter_var($request['page'], FILTER_VALIDATE_INT);

        return $page !== false && $page >= 1 ? $page : 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSelectedFilterTags(ListRequest $request): array
    {
        return [
            'tags_category' => $request[ProductRetailService::FILTER_CATEGORY_IDS]
                ? $this->categoryService->getList(
                    dataLimit: 'all',
                    filters: ['id' => $request[ProductRetailService::FILTER_CATEGORY_IDS]],
                    sortBy: CategoryService::SORT_OLDEST_ID,
                    position: null,
                )
                : [],
            'tags_brands' => $request[ProductRetailService::FILTER_BRAND_IDS]
                ? $this->brandService->getList(
                    dataLimit: 'all',
                    filters: ['id' => $request[ProductRetailService::FILTER_BRAND_IDS]],
                    sortBy: BrandService::SORT_OLDEST_ID,
                )
                : [],
            'publishingHouse' => $request[ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS]
                ? $this->publishingHouseService->getList(
                    dataLimit: 'all',
                    filters: ['id' => $request[ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS]],
                )
                : [],
            'productAuthors' => $request[ProductRetailService::FILTER_AUTHOR_IDS]
                ? $this->authorService->getList(
                    dataLimit: 'all',
                    filters: ['id' => $request[ProductRetailService::FILTER_AUTHOR_IDS]],
                )
                : [],
            'priceRangeTag' => $this->getPriceRangeTag(request: $request),
        ];
    }

    /**
     * @return array{label: string, min: float, max: float}|null
     */
    private function getPriceRangeTag(ListRequest $request): ?array
    {
        $minPrice = $request[ProductRetailService::FILTER_MIN_PRICE];
        $maxPrice = $request[ProductRetailService::FILTER_MAX_PRICE];
        $defaultMaxPrice = (float) getProductMaxUnitPriceRange(type: 'web');
        $hasMinPrice = is_numeric($minPrice) && (float) $minPrice > 0;
        $hasMaxPrice = is_numeric($maxPrice) && (float) $maxPrice < $defaultMaxPrice;

        if (! $hasMinPrice && ! $hasMaxPrice) {
            return null;
        }

        $min = $hasMinPrice ? (float) $minPrice : 0.0;
        $max = is_numeric($maxPrice) ? (float) $maxPrice : $defaultMaxPrice;
        $currencyCode = (string) session('currency_code');

        return [
            'label' => translate('Price').': '.setCurrencySymbol(amount: $min, currencyCode: $currencyCode, type: 'web')
                .' - '.setCurrencySymbol(amount: $max, currencyCode: $currencyCode, type: 'web'),
            'min' => $min,
            'max' => $max,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveFilters(ListRequest $request, ?string $type): array
    {
        $filters = $request->filters();
        $offerType = $filters[ProductRetailService::FILTER_OFFER_TYPE] ?? null;

        if (in_array($offerType, [ProductRetailService::OFFER_CLEARANCE_SALE, ProductRetailService::OFFER_DISCOUNTED], true)) {
            $filters[ProductRetailService::FILTER_CLEARANCE_PRODUCT_IDS] = $this->stockClearanceProductService->getProductIds(running: true);
        }

        if ($offerType === ProductRetailService::OFFER_FEATURED_DEAL) {
            $filters[ProductRetailService::FILTER_FEATURED_DEAL_PRODUCT_IDS] = $this->getFeaturedDealProductIds();
        }

        if ($type === ProductRetailService::OFFER_FLASH_DEALS && ! empty($filters[ProductRetailService::FILTER_FLASH_DEALS_ID])) {
            $flashDealId = $this->getRequestedFlashDealId($request);

            $filters[ProductRetailService::FILTER_FLASH_DEAL_PRODUCT_IDS] = $flashDealId === null
                ? []
                : $this->flashDealProductService->getCachedProductIds(dealId: $flashDealId);
        }

        return [
            ...$filters,
            ...$this->resolvePublisherFilters($filters),
            ...$this->resolveAuthorFilters($filters),
            ...$this->resolveCategoryTreeFilters($filters),
            ...$this->resolveKeywordFilters($filters),
        ];
    }

    /**
     * @return array<string, mixed>
     */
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

    /**
     * @return array<string, mixed>
     */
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

    /**
     * @return array<string, mixed>
     */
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

    /**
     * @return array<string, mixed>
     */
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

    private function rejectInvalidPriceRange(ListRequest $request): JsonResponse|RedirectResponse|null
    {
        $hasRange = $request->has(ProductRetailService::FILTER_MIN_PRICE)
            && $request[ProductRetailService::FILTER_MIN_PRICE] != ''
            && $request->has(ProductRetailService::FILTER_MAX_PRICE)
            && $request[ProductRetailService::FILTER_MAX_PRICE] != '';

        if (! $hasRange || $request[ProductRetailService::FILTER_MIN_PRICE] <= $request[ProductRetailService::FILTER_MAX_PRICE]) {
            return null;
        }

        if ($request->ajax()) {
            return $this->listFragmentResponse(payload: [
                'success' => 0,
                'message' => translate('Minimum price should be less than or equal to maximum price.'),
            ]);
        }

        ToastMagic::error(translate('Minimum price should be less than or equal to maximum price.'));

        return back();
    }

    private function normalizeListRequest(ListRequest $request): void
    {
        if ($request->has(ProductRetailService::FILTER_CATEGORY_IDS)) {
            $request->merge([
                ProductRetailService::FILTER_CATEGORY_IDS => array_filter(
                    (array) $request[ProductRetailService::FILTER_CATEGORY_IDS],
                    static fn ($value): bool => ! is_null($value) && $value != ProductRetailService::CATEGORY_ALL,
                ),
            ]);

            return;
        }

        if ($request->has(ProductRetailService::FILTER_SEARCH_CATEGORY_VALUE)) {
            unset($request[ProductRetailService::FILTER_SEARCH_CATEGORY_VALUE]);
        }
    }

    private function rememberProductViewStyle(ListRequest $request): void
    {
        $viewStyle = $request->productViewStyle();

        if ($viewStyle !== null) {
            session()->put(self::PRODUCT_VIEW_SESSION_KEY, $viewStyle);
        }
    }

    private function getSearchPageTitle(ListRequest $request): string
    {
        if ($request->filled(ProductRetailService::FILTER_AUTHOR_ID)) {
            return $this->getEntityPageTitle($this->authorService->find(id: $request[ProductRetailService::FILTER_AUTHOR_ID])?->name);
        }

        if ($request->filled(ProductRetailService::FILTER_PUBLISHING_HOUSE_ID)) {
            return $this->getEntityPageTitle($this->publishingHouseService->find(id: $request[ProductRetailService::FILTER_PUBLISHING_HOUSE_ID])?->name);
        }

        return translate('Products');
    }

    private function getEntityPageTitle(?string $name): string
    {
        return trim(ucwords(str_replace(['-', '_'], ' ', (string) $name)).' '.translate('Products'));
    }

    /**
     * @return array<int, int>
     */
    private function getFeaturedDealProductIds(): array
    {
        $featuredDeal = $this->getRunningFeaturedDeal();

        return $featuredDeal === null ? [] : $this->flashDealProductService->getCachedProductIds(dealId: $featuredDeal->id);
    }

    private function getRunningFeaturedDeal(): ?Model
    {
        if (! $this->isRunningFeaturedDealResolved) {
            $this->runningFeaturedDeal = $this->featuredDealService
                ->getCachedRunningDeals(relations: ['seo'], locale: getDefaultLanguage())
                ->first();

            $this->isRunningFeaturedDealResolved = true;
        }

        return $this->runningFeaturedDeal;
    }

    private function getCategoryTree(ListRequest $request, ?string $type = null): Collection
    {
        return $this->categoryService->getCachedFacetBranches(
            ...$this->getCategoryFacetArguments($request, $type),
            selectedIds: $request->selectedCategoryIds(),
        );
    }

    /**
     * @return array{offerType: ?string, dealId: ?int, filters: array<string, mixed>, productCountFilters: array<string, mixed>, productCounts: ?Closure}
     */
    private function getCategoryFacetArguments(ListRequest $request, ?string $type): array
    {
        $isFlashDealList = $type === ProductRetailService::OFFER_FLASH_DEALS;
        $flashDealId = $isFlashDealList ? $this->getRequestedFlashDealId($request) : null;

        $filters = match (true) {
            $isFlashDealList && $flashDealId !== null => [CategoryService::FILTER_FLASH_DEAL_ID => $flashDealId],
            $isFlashDealList => [CategoryService::FILTER_HAS_FLASH_DEAL_PRODUCTS => true],
            default => [],
        };

        $productCountFilters = $this->resolveCategoryCountFilters($request, $type);

        return [
            'offerType' => $request[ProductRetailService::FILTER_OFFER_TYPE] ?? null,
            'dealId' => $flashDealId,
            'filters' => $filters,
            'productCountFilters' => $productCountFilters,
            'productCounts' => $this->resolveKnownCategoryCounts($productCountFilters),
        ];
    }

    private function resolveKnownCategoryCounts(array $productCountFilters): ?Closure
    {
        return match ($productCountFilters) {
            [] => $this->productService->getActiveCategoryCountResolver(),
            [CategoryService::COUNT_FILTER_DISCOUNTED_ONLY => true] => $this->productService->getActiveCategoryCountResolver(isDiscountedOnly: true),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveCategoryCountFilters(ListRequest $request, ?string $type = null): array
    {
        $offerType = $request[ProductRetailService::FILTER_OFFER_TYPE] ?? null;
        $countFilters = [];

        if ($type === ProductRetailService::OFFER_FLASH_DEALS) {
            $flashDealId = $this->getRequestedFlashDealId($request);

            if ($flashDealId === null) {
                $countFilters[CategoryService::COUNT_FILTER_FLASH_DEAL_ONLY] = true;
            } else {
                $countFilters[CategoryService::COUNT_FILTER_FLASH_DEAL_ID] = $flashDealId;
            }
        }

        if ($offerType === ProductRetailService::OFFER_CLEARANCE_SALE) {
            $countFilters[CategoryService::COUNT_FILTER_CLEARANCE_ONLY] = true;
        }

        if ($offerType === ProductRetailService::OFFER_DISCOUNTED) {
            $countFilters[CategoryService::COUNT_FILTER_DISCOUNTED_ONLY] = true;
        }

        if ($offerType === ProductRetailService::OFFER_FEATURED_DEAL) {
            $countFilters[CategoryService::COUNT_FILTER_PRODUCT_IDS] = $this->getFeaturedDealProductIds();
        }

        if (($request[ProductRetailService::FILTER_DATA_FROM] ?? null) === ProductRetailService::LIST_PUBLISHING_HOUSE) {
            $countFilters[CategoryService::COUNT_FILTER_DIGITAL_ONLY] = true;
        }

        return $countFilters;
    }

    private function getActiveBrands(ListRequest $request): Collection
    {
        return $this->brandService->getCachedFacetList(...$this->getBrandFacetArguments($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function getSidebarBrands(ListRequest $request): array
    {
        if ($request->filled(ProductRetailService::FILTER_BRAND_ID) || $request->filled(ProductRetailService::FILTER_BRAND_IDS)) {
            return ['activeBrands' => $this->getActiveBrands($request)];
        }

        $head = $this->brandService->getCachedFacetListHead(...$this->getBrandFacetArguments($request), limit: StorefrontFilterOption::PAGE_SIZE);

        return ['activeBrands' => $head['rows'], ProductFilterSidebarComposer::DATA_BRAND_TOTAL => $head['total']];
    }

    /**
     * @return array{offerType: ?string, dealId: ?int, filters: array<string, mixed>, productCountFilters: array<string, mixed>, productCounts: ?Closure}
     */
    private function getBrandFacetArguments(ListRequest $request): array
    {
        $offerType = $request[ProductRetailService::FILTER_OFFER_TYPE] ?? null;
        $isFlashDealList = $offerType === ProductRetailService::OFFER_FLASH_DEALS;
        $flashDealId = $isFlashDealList ? $this->getRequestedFlashDealId($request) : null;

        $filters = match (true) {
            $isFlashDealList && $flashDealId !== null => [BrandService::FILTER_FLASH_DEAL_ID => $flashDealId],
            $isFlashDealList => [BrandService::FILTER_HAS_FLASH_DEAL_PRODUCTS => true],
            default => [],
        };

        $productCountFilters = $this->resolveBrandCountFilters($request);

        return [
            'offerType' => $offerType,
            'dealId' => $flashDealId,
            'filters' => $filters,
            'productCountFilters' => $productCountFilters,
            'productCounts' => $productCountFilters === [] ? $this->productService->getActiveBrandCountResolver() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveBrandCountFilters(ListRequest $request): array
    {
        $flashDealId = $this->getRequestedFlashDealId($request);

        return match ($request[ProductRetailService::FILTER_OFFER_TYPE] ?? null) {
            ProductRetailService::OFFER_CLEARANCE_SALE => [BrandService::COUNT_FILTER_CLEARANCE_ONLY => true],
            ProductRetailService::OFFER_FLASH_DEALS => $flashDealId === null
                ? [BrandService::COUNT_FILTER_FLASH_DEAL_ONLY => true]
                : [BrandService::COUNT_FILTER_FLASH_DEAL_ID => $flashDealId],
            default => [],
        };
    }

    private function getFlashDealPublishingHouses(int $dealId, array $dealProductIds): Collection
    {
        if ($dealProductIds === []) {
            return new Collection;
        }

        return $this->publishingHouseService->getCachedOfferFacetList(
            offerType: ProductRetailService::OFFER_FLASH_DEALS,
            dealId: $dealId,
            productIds: $dealProductIds,
            unattachedProductCount: $this->getUnattachedDigitalCount(
                $dealProductIds,
                $this->publishingHouseService->getAttachedProductIdQuery(),
            ),
        );
    }

    private function getFlashDealAuthors(int $dealId, array $dealProductIds): Collection
    {
        if ($dealProductIds === []) {
            return new Collection;
        }

        return $this->authorService->getCachedOfferFacetList(
            offerType: ProductRetailService::OFFER_FLASH_DEALS,
            dealId: $dealId,
            productIds: $dealProductIds,
            unattachedProductCount: $this->getUnattachedDigitalCount(
                $dealProductIds,
                $this->authorService->getAttachedProductIdQuery(),
            ),
        );
    }

    private function getUnattachedDigitalCount(?array $productIds, Builder $attachedProductIdQuery): int
    {
        return $this->productService->count(filters: [
            ProductRetailService::FILTER_ACTIVE => true,
            ProductRetailService::FILTER_EXCLUDE_IDS => $attachedProductIdQuery,
            'product_type' => ProductRetailService::PRODUCT_TYPE_DIGITAL,
            ...($productIds === null ? [] : ['id' => $productIds]),
        ]);
    }

    private function getRequestedFlashDealId(ListRequest $request): ?int
    {
        $flashDeal = $this->getRunningFlashDeal($request[ProductRetailService::FILTER_FLASH_DEALS_ID] ?? null);

        return $flashDeal === null ? null : (int) $flashDeal->id;
    }
}
