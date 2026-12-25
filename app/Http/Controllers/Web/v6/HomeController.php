<?php

namespace App\Http\Controllers\Web\v6;

use App\Contracts\AuctionHomeProductProvider;
use App\Enums\BusinessModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Home\CategorySectionsRequest;
use App\Services\New\BannerService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\CouponService;
use App\Services\New\Deal\DealOfTheDayService;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\RobotsMetaContentService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use App\Services\ProductRecommendationService;
use App\View\Composers\Web\HeaderComposer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;

class HomeController extends Controller
{
    public const FEATURED_LIMIT = 12;

    public const NEW_ARRIVAL_LIMIT = 8;

    public const LATEST_LIMIT = 8;

    public const RATED_LIMIT = 10;

    public const CLEARANCE_LIMIT = 10;

    private const FOOTER_BANNER_LIMIT = 10;

    public const VENDOR_PRODUCT_SAMPLE = 3;

    public const TOP_VENDOR_LIMIT = 20;

    private const IN_HOUSE_COUPON_SAMPLE = 1;

    private const AUCTION_LIMIT = 8;

    private const FLASH_DEAL_LIMIT = 10;

    private const COUPON_LIMIT = 3;

    private const JUST_FOR_YOU_LIMIT = 8;

    private const MORE_VENDORS_LIMIT = 8;

    private const ORDER_AGAIN_LIMIT = 8;

    private const MENU_CATEGORY_LIMIT = 12;

    private const FIND_WHAT_YOU_NEED_SLIDES_VIEW_KEY = 'home_find_what_you_need_slides';

    private const CATEGORY_SECTIONS_VIEW_KEY = 'home_category_sections';

    private const CATEGORY_SECTIONS_PER_PAGE_CONFIG = 'storefront.home_category_sections_per_page';

    private const DEFAULT_CATEGORY_SECTIONS_PER_PAGE = 6;

    private const HOME_CATEGORY_PRODUCT_RELATIONS = ['flashDealProducts.flashDeal'];

    public const BRAND_LIMIT = 15;

    private const PRODUCT_RELATIONS = ['seller.shop'];

    private const BANNER_MAIN = 'Main Banner';

    private const BANNER_MAIN_SECTION = 'Main Section Banner';

    private const BANNER_FOOTER = 'Footer Banner';

    private const BANNER_SIDEBAR = 'Sidebar Banner';

    private const BANNER_TOP_SIDE = 'Top Side Banner';

    private const CATEGORY_PRODUCTS_ROUTE = 'category-products';

    private const SLUG_PLACEHOLDER = 'slug-placeholder';

    private const URL_SAFE_SLUG_PATTERN = '/^[A-Za-z0-9._~-]+$/';

    public function __construct(
        private readonly BrandService $brandService,
        private readonly CategoryService $categoryService,
        private readonly ProductRetailService $productService,
        private readonly BannerService $bannerService,
        private readonly ShopService $shopService,
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly VendorService $vendorService,
        private readonly CouponService $couponService,
        private readonly OrderService $orderService,
        private readonly FlashDealService $flashDealService,
        private readonly DealOfTheDayService $dealOfTheDayService,
        private readonly StockClearanceProductService $stockClearanceProductService,
        private readonly RobotsMetaContentService $robotsMetaContentService,
        private readonly ProductRecommendationService $recommendationService,
        private readonly AuctionHomeProductProvider $auctionHomeProductProvider,
    ) {}

    public function index(): View
    {
        $homeCategoryPage = $this->getHomeCategoryPage(page: 1);
        $homeCategories = $homeCategoryPage['categories'];
        $flashDeal = $this->getFlashDeal();
        $featuredProductsList = $this->getFeaturedProducts();
        $latestProductsList = $this->getLatestProducts();
        $newArrivalProducts = $this->getNewArrivalProducts();
        $clearanceSaleProducts = $this->getClearanceProducts();
        $featuredDealProducts = $this->getFeaturedDealProducts();

        $bestSellProduct = $this->getBestSellingProducts();
        $bestSellProduct = $bestSellProduct->isEmpty() ? $latestProductsList : $bestSellProduct;

        $topRatedProducts = $this->getTopRatedProducts();
        $topRatedProducts = $topRatedProducts->isEmpty() ? $bestSellProduct : $topRatedProducts;

        $this->personalize(
            homeCategories: $homeCategories,
            lists: [&$featuredProductsList, &$newArrivalProducts, &$latestProductsList, &$clearanceSaleProducts],
            flashDeal: $flashDeal,
            featuredDealProducts: $featuredDealProducts,
        );

        $categories = $this->getMenuRoots();
        $heroCategories = $this->getHeroCategories();
        $topVendorsList = $this->getTopVendors();
        $findWhatYouNeedPage = $this->getFindWhatYouNeedFirstPage();
        $mainSectionBanners = $this->getBanners(type: self::BANNER_MAIN_SECTION);

        return view(themeViewName(key: 'home'), [
            'flashDeal' => $flashDeal,
            'featuredProductsList' => $featuredProductsList,
            'topRatedProducts' => $topRatedProducts,
            'bestSellProduct' => $bestSellProduct,
            'latestProductsList' => $latestProductsList,
            'newArrivalProducts' => $newArrivalProducts,
            'clearanceSaleProducts' => $clearanceSaleProducts,
            'featuredDealProducts' => $featuredDealProducts,
            'homeCategories' => $homeCategories,
            'homeCategorySectionsUrl' => route('home.category-sections'),
            'homeCategorySectionsNextPage' => $homeCategoryPage['next_page'],
            'homeCategorySectionsRemainingPages' => $homeCategoryPage['remaining_pages'],
            'categories' => $categories,
            'heroCategories' => $heroCategories,
            'categoryUrls' => $this->getCategoryUrls(categories: $heroCategories),
            'menuCategories' => $categories->take(self::MENU_CATEGORY_LIMIT),
            'categoryMenuBranchUrl' => route('categories.menu-branch'),
            'brands' => $this->getBrands(),
            'dealOfTheDay' => $this->dealOfTheDayService->findCachedRunningDeal(relations: ['product', ...ProductRetailService::activeClearanceSaleRelation(relationPath: 'product.'.ProductRetailService::CLEARANCE_SALE_RELATION)], locale: getDefaultLanguage()),
            'topVendorsList' => $topVendorsList,
            'recommendedProduct' => $this->productService->getCachedRandomDiscountedProduct(relations: ProductRetailService::activeClearanceSaleRelation()),
            'bannerTypeMainBanner' => $this->getBanners(type: self::BANNER_MAIN),
            'bannerTypeMainSectionBanner' => $mainSectionBanners->first(),
            'bannerTypeMainSectionBanners' => $mainSectionBanners,
            'bannerTypeFooterBanner' => $this->getBanners(type: self::BANNER_FOOTER)->take(self::FOOTER_BANNER_LIMIT),
            'random_coupon' => $this->getRandomCoupons(),
            'bannerTypeSidebarBanner' => $this->getSingleBanner(type: self::BANNER_SIDEBAR),
            'bannerTypeTopSideBanner' => $this->getSingleBanner(type: self::BANNER_TOP_SIDE),
            'final_category' => $findWhatYouNeedPage['categories'],
            'category_slider' => array_chunk($findWhatYouNeedPage['categories'], CategoryService::FIND_WHAT_YOU_NEED_SLIDE_SIZE),
            'findWhatYouNeedLastPage' => $findWhatYouNeedPage['last_page'],
            'findWhatYouNeedUrl' => route('categories.find-what-you-need'),
            'justForYouProducts' => $this->getJustForYouProducts(),
            'moreVendors' => $this->getMoreVendors(),
            'order_again' => $this->getOrderAgainList(),
            'topVendorsListSectionShowingStatus' => $topVendorsList->contains(fn (Model $shop): bool => (int) ($shop->products_count ?? 0) > 0),
            'robotsMetaContentData' => $this->robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::DEFAULT_PAGE_NAME]),
            'auctionProducts' => $this->auctionHomeProductProvider->homeProducts(
                limit: self::AUCTION_LIMIT,
                withCustomerActivity: Auth::guard('customer')->check(),
            ),
            'current_date' => date('Y-m-d H:i:s'),
        ]);
    }

    public function getCategorySections(CategorySectionsRequest $request): JsonResponse
    {
        $homeCategoryPage = $this->getHomeCategoryPage(page: (int) $request['page']);

        $this->personalizeHomeCategories(homeCategories: $homeCategoryPage['categories']);

        return response()->json([
            'html' => trim(view(themeViewName(key: self::CATEGORY_SECTIONS_VIEW_KEY), [
                'homeCategories' => $homeCategoryPage['categories'],
                'decimal_point_settings' => getWebConfig(name: 'decimal_point_settings') ?: 0,
            ])->render()),
            'next_page' => $homeCategoryPage['next_page'],
        ]);
    }

    private function getBrands(): Collection
    {
        return $this->brandService->getCachedActiveList(productCounts: $this->productService->getActiveBrandCountResolver(), limit: self::BRAND_LIMIT);
    }

    /** @return array{categories: Collection, next_page: ?int, remaining_pages: array<int, int>} */
    private function getHomeCategoryPage(int $page): array
    {
        $sectionPage = $this->categoryService->getHomeSectionPage(
            page: $page,
            perPage: (int) config(self::CATEGORY_SECTIONS_PER_PAGE_CONFIG, self::DEFAULT_CATEGORY_SECTIONS_PER_PAGE),
            productLimit: CategoryService::HOME_PRODUCT_LIMIT,
        );
        $productIdsByCategory = $sectionPage['product_ids'];
        $products = $this->productService->hydrateProducts(
            ids: collect($productIdsByCategory)->flatten()->unique()->values()->all(),
            relations: [...self::HOME_CATEGORY_PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        )->keyBy('id');

        return [
            'categories' => $sectionPage['categories']->map(fn (Model $category): Model => $this->withHomeProducts(
                category: clone $category,
                products: collect($productIdsByCategory[$category->id] ?? [])
                    ->map(fn (int $id): ?Model => $products->get($id))
                    ->filter()
                    ->values(),
            )),
            'next_page' => $sectionPage['next_page'],
            'remaining_pages' => $sectionPage['remaining_pages'],
        ];
    }

    private function withHomeProducts(Model $category, SupportCollection $products): Model
    {
        $category->setRelations([...$category->getRelations(), 'product' => $products]);
        $category->products = $products;

        return $category;
    }

    /** @return array<int, int> */
    private function getHomeCategoryProductIds(Collection $homeCategories): array
    {
        return $homeCategories->flatMap(fn (Model $category): SupportCollection => $category->product?->pluck('id') ?? collect())->all();
    }

    private function personalizeHomeCategories(Collection $homeCategories): void
    {
        if (! $this->recommendationService->isActive()) {
            return;
        }

        $this->recommendationService->prime($this->getHomeCategoryProductIds(homeCategories: $homeCategories));

        $homeCategories->each(fn (Model $category): Model => $this->withHomeProducts(
            category: $category,
            products: $this->recommendationService->reorder($category->product),
        ));
    }

    private function getMenuRoots(): SupportCollection
    {
        return $this->categoryService->getCachedMenuRoots(productCounts: $this->productService->getActiveCategoryCountResolver());
    }

    private function getHeroCategories(): SupportCollection
    {
        return $this->categoryService->getCachedHeaderList(
            limit: HeaderComposer::CATEGORY_LIMIT,
            productCounts: $this->productService->getActiveCategoryCountResolver(),
        );
    }

    /** @return array<string, string> */
    private function getCategoryUrls(SupportCollection $categories): array
    {
        $pattern = route(self::CATEGORY_PRODUCTS_ROUTE, ['slug' => self::SLUG_PLACEHOLDER]);
        $urlPrefix = str_ends_with($pattern, self::SLUG_PLACEHOLDER) ? substr($pattern, 0, -strlen(self::SLUG_PLACEHOLDER)) : null;
        $urls = [];
        $pending = $categories->all();

        while ($pending !== []) {
            $category = array_pop($pending);
            $slug = (string) $category->slug;
            array_push($pending, ...($category->childes?->all() ?? []));

            if ($slug === '' || isset($urls[$slug])) {
                continue;
            }

            $urls[$slug] = $urlPrefix !== null && preg_match(self::URL_SAFE_SLUG_PATTERN, $slug) === 1
                ? $urlPrefix.$slug
                : route(self::CATEGORY_PRODUCTS_ROUTE, ['slug' => $slug]);
        }

        return $urls;
    }

    /** @return array{flashDeal: ?Model, flashDealProducts: ?Collection} */
    private function getFlashDeal(): array
    {
        $deal = $this->flashDealService->getCachedRunningDeals(relations: ['seo'], withCount: ['products'], locale: getDefaultLanguage())->first();

        return [
            'flashDeal' => $deal,
            'flashDealProducts' => $deal === null ? null : $this->productService->hydrateProducts(
                ids: $this->productService->getCachedFlashDealPageIds(dealId: (int) $deal->id, limit: self::FLASH_DEAL_LIMIT, sortBy: FlashDealService::PRIORITY_TYPE),
                relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
                withReviewRows: false,
            ),
        ];
    }

    private function getFeaturedProducts(): LengthAwarePaginator
    {
        return $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_FEATURED,
            dataLimit: self::FEATURED_LIMIT,
            relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        );
    }

    private function getTopRatedProducts(): LengthAwarePaginator
    {
        return $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_TOP_RATED,
            dataLimit: self::RATED_LIMIT,
            relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        );
    }

    private function getBestSellingProducts(): LengthAwarePaginator
    {
        return $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_BEST_SELLING,
            dataLimit: self::RATED_LIMIT,
            relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        );
    }

    private function getLatestProducts(): Collection|LengthAwarePaginator
    {
        return $this->productService->getCachedSectionList(
            section: ProductRetailService::SECTION_LATEST,
            dataLimit: self::LATEST_LIMIT,
        );
    }

    private function getNewArrivalProducts(): LengthAwarePaginator
    {
        return $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_NEW_ARRIVAL,
            dataLimit: self::NEW_ARRIVAL_LIMIT,
            relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        );
    }

    private function getClearanceProducts(): LengthAwarePaginator
    {
        return $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_CLEARANCE,
            dataLimit: self::CLEARANCE_LIMIT,
            productIds: $this->stockClearanceProductService->getProductIds(shownInHomepage: true),
            relations: [...self::PRODUCT_RELATIONS, ...ProductRetailService::activeClearanceSaleRelation()],
            withReviewRows: false,
        );
    }

    private function getFeaturedDealProducts(): Collection
    {
        return $this->productService->getCachedFeaturedDealList(locale: getDefaultLanguage() ?? 'en');
    }

    private function getRandomCoupons(): Collection
    {
        return $this->couponService->getList(
            dataLimit: 'all',
            relations: ['seller.shop'],
            filters: [CouponService::FILTER_STOREFRONT_VISIBLE => true, CouponService::FILTER_RUNNING => true],
            sortBy: CouponService::SORT_RANDOM,
        )->take(self::COUPON_LIMIT);
    }

    /** @return array{categories: array<int, array<string, mixed>>, last_page: int} */
    private function getFindWhatYouNeedFirstPage(): array
    {
        if (! hasThemeView(key: self::FIND_WHAT_YOU_NEED_SLIDES_VIEW_KEY)) {
            return ['categories' => [], 'last_page' => 1];
        }

        return $this->categoryService->getFindWhatYouNeedPage(page: 1, productCounts: $this->productService->getActiveCategoryCountResolver());
    }

    private function getJustForYouProducts(): Collection
    {
        $products = $this->productService->hydrateProducts(
            ids: $this->productService->getRandomActiveIds(limit: self::JUST_FOR_YOU_LIMIT),
            relations: ProductRetailService::activeClearanceSaleRelation(),
            withReviewRows: false,
        );

        $products->each(function (Model $product): void {
            $product->average_rating = $product->reviews_avg_rating;
            $product->total_rating = (int) round((float) $product->reviews_avg_rating * (int) $product->reviews_count);
        });

        return $products;
    }

    private function getMoreVendors(): Collection
    {
        return $this->vendorService->getRandomApprovedVendors(limit: self::MORE_VENDORS_LIMIT);
    }

    private function getOrderAgainList(): Collection|LengthAwarePaginator
    {
        $customerId = Auth::guard('customer')->id();

        if ($customerId === null) {
            return Collection::make();
        }

        return $this->orderService->getList(
            dataLimit: self::ORDER_AGAIN_LIMIT,
            relations: ['details.product'],
            filters: ['customer_id' => $customerId, 'order_status' => OrderService::STATUS_DELIVERED],
            sortBy: OrderService::SORT_NEWEST,
        );
    }

    private function getBanners(string $type): Collection
    {
        return $this->bannerService->getList(
            dataLimit: 'all',
            relations: ['storage'],
            filters: $this->bannerFilters(type: $type),
        );
    }

    private function getSingleBanner(string $type): ?Model
    {
        return $this->bannerService->findBy(params: $this->bannerFilters(type: $type), relations: ['storage']);
    }

    /** @return array<string, mixed> */
    private function bannerFilters(string $type): array
    {
        return [
            'banner_type' => $type,
            'published' => 1,
            'theme' => theme_root_path(),
            'business_module' => BusinessModule::RETAIL,
        ];
    }

    private function getTopVendors(): Collection
    {
        return $this->shopService
            ->getCachedTopVendorRail(
                limit: self::TOP_VENDOR_LIMIT,
                productSample: self::VENDOR_PRODUCT_SAMPLE,
                sellerOrderCounts: $this->orderDailySummaryService->getSellerOrderCountResolver(),
            )
            ->prepend($this->getInHouseShop());
    }

    private function getInHouseShop(): Model
    {
        $shop = getInHouseShopConfig();
        $figures = $this->shopService->getCachedShopFigures(
            shop: $shop,
            ownerProductFigures: $this->productService->getActiveOwnerFigureResolver(),
            orderCount: $this->orderDailySummaryService->getOrderCountResolver(),
        );
        $sampleProductIds = $figures['products_count'] === 0 ? [] : $this->productService->getRandomActiveIds(
            limit: self::VENDOR_PRODUCT_SAMPLE,
            filters: ['added_by_user' => ProductRetailService::ADDED_BY_ADMIN],
        );

        $shop->products_count = $figures['products_count'];
        $shop->coupon_list = $this->getInHouseShopCoupons();
        $shop->review_count = $figures['rating_count'];
        $shop->total_rating = $figures['rating_count'];
        $shop->average_rating = $figures['average_rating'];
        $shop->positive_review = $figures['positive_percentage'];
        $shop->orders_count = $figures['orders_count'];
        $shop->products = $sampleProductIds === []
            ? []
            : $this->productService->getList(
                dataLimit: 'all',
                relations: [ProductRetailService::RETAIL_DETAIL_RELATION],
                filters: [
                    ProductRetailService::FILTER_ACTIVE => true,
                    'id' => $sampleProductIds,
                ],
            )->toArray();

        return $shop;
    }

    private function getInHouseShopCoupons(): Collection
    {
        $filters = [
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'coupon_bearer' => CouponService::BEARER_INHOUSE,
            'status' => 1,
            CouponService::FILTER_RUNNING => true,
        ];

        $freeDeliveryCoupons = $this->couponService->getList(
            dataLimit: self::IN_HOUSE_COUPON_SAMPLE,
            filters: [...$filters, 'coupon_type' => CouponService::TYPE_FREE_DELIVERY],
        )->getCollection();

        return $freeDeliveryCoupons->isNotEmpty()
            ? $freeDeliveryCoupons
            : $this->couponService->getList(dataLimit: self::IN_HOUSE_COUPON_SAMPLE, filters: $filters)->getCollection();
    }

    private function personalize(Collection $homeCategories, array $lists, array &$flashDeal, Collection $featuredDealProducts): void
    {
        if (! $this->recommendationService->isActive()) {
            return;
        }

        $flashDealProducts = $flashDeal['flashDealProducts'] ?? null;

        $this->recommendationService->prime(array_merge(
            ...array_map(static fn ($list): array => $list->pluck('id')->all(), $lists),
            ...[
                $flashDealProducts?->pluck('id')->all() ?? [],
                $featuredDealProducts->pluck('id')->all(),
                $this->getHomeCategoryProductIds(homeCategories: $homeCategories),
            ],
        ));

        foreach ($lists as &$list) {
            $list = $this->recommendationService->reorder($list);
        }

        if ($flashDealProducts !== null && $flashDealProducts->isNotEmpty()) {
            $flashDeal['flashDealProducts'] = $this->recommendationService->reorder($flashDealProducts);
        }

        $this->personalizeHomeCategories(homeCategories: $homeCategories);
    }
}
