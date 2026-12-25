<?php

namespace App\Listeners;

use App\Events\AppCacheWarmRequestedEvent;
use App\Http\Controllers\Web\v6\HomeController;
use App\Http\Controllers\Web\v6\VendorController;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\ShopService;
use App\View\Composers\Web\HeaderComposer;
use Illuminate\Database\Eloquent\Model;

class StorefrontCacheWarmListener
{
    private const BUSINESS_MODE_SETTING = 'business_mode';

    private const BUSINESS_MODE_SINGLE = 'single';

    private const HOME_PRIORITY_SECTION_LIMITS = [
        ProductRetailService::SECTION_FEATURED => HomeController::FEATURED_LIMIT,
        ProductRetailService::SECTION_TOP_RATED => HomeController::RATED_LIMIT,
        ProductRetailService::SECTION_BEST_SELLING => HomeController::RATED_LIMIT,
        ProductRetailService::SECTION_NEW_ARRIVAL => HomeController::NEW_ARRIVAL_LIMIT,
    ];

    public function __construct(
        private readonly ProductRetailService $productService,
        private readonly CategoryService $categoryService,
        private readonly BrandService $brandService,
        private readonly ShopService $shopService,
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly StockClearanceProductService $stockClearanceProductService,
        private readonly AuthorService $authorService,
        private readonly PublishingHouseService $publishingHouseService,
    ) {}

    public function handle(AppCacheWarmRequestedEvent $event): void
    {
        $event->addWarmer(name: 'storefront.menus', warm: fn () => $this->warmMenus());
        $event->addWarmer(name: 'storefront.home-sections', warm: fn () => $this->warmHomeSections());
        $event->addWarmer(name: 'storefront.shop-figures', warm: fn () => $this->warmShopFigures());
        $event->addWarmer(name: 'storefront.vendor-directory', warm: fn () => $this->warmVendorDirectory());
        $event->addWarmer(name: 'storefront.product-list-totals', warm: fn () => $this->warmProductListTotals());
    }

    private function warmMenus(): void
    {
        $categoryCounts = $this->productService->getActiveCategoryCountResolver();
        $brandCounts = $this->productService->getActiveBrandCountResolver();

        $this->categoryService->getCachedMenuRoots(productCounts: $categoryCounts);
        $this->categoryService->getFindWhatYouNeedPage(page: 1, productCounts: $categoryCounts);
        $this->categoryService->getCachedHeaderList(limit: HeaderComposer::CATEGORY_LIMIT, productCounts: $categoryCounts);
        $this->categoryService->getCachedHomeList();
        $this->categoryService->getCachedFacetBranches(productCounts: $categoryCounts);
        $this->brandService->getCachedActiveList(productCounts: $brandCounts, limit: HomeController::BRAND_LIMIT);
        $this->brandService->getCachedMenuList(limit: HeaderComposer::BRAND_LIMIT, productCounts: $brandCounts);
        $this->brandService->getCachedFacetList(productCounts: $brandCounts);
        $this->authorService->getCachedFacetRowsRankedByProducts();
        $this->publishingHouseService->getCachedListRankedByProducts();
        $this->publishingHouseService->getCachedFacetRowsRankedByProducts();
        $this->productService->getCachedDiscountedCount(
            clearanceProductIds: $this->stockClearanceProductService->getProductIds(running: true),
        );
    }

    private function warmHomeSections(): void
    {
        $this->categoryService->getCachedHomeCategorySectionIds(productLimit: CategoryService::HOME_PRODUCT_LIMIT);

        foreach (self::HOME_PRIORITY_SECTION_LIMITS as $section => $limit) {
            $this->productService->getCachedPrioritySectionList(section: $section, dataLimit: $limit, relations: []);
        }

        $this->productService->getCachedPrioritySectionList(
            section: ProductRetailService::SECTION_CLEARANCE,
            dataLimit: HomeController::CLEARANCE_LIMIT,
            productIds: $this->stockClearanceProductService->getProductIds(shownInHomepage: true),
            relations: [],
        );
        $this->productService->getCachedSectionList(section: ProductRetailService::SECTION_LATEST, dataLimit: HomeController::LATEST_LIMIT);
        $this->productService->getCachedFeaturedDealList(locale: getDefaultLanguage());
        $this->productService->getCachedRandomDiscountedProduct();
    }

    private function warmShopFigures(): void
    {
        $this->getCachedShopFigures(shop: getInHouseShopConfig());

        $topVendors = $this->shopService->getCachedTopVendorRail(
            limit: HomeController::TOP_VENDOR_LIMIT,
            productSample: HomeController::VENDOR_PRODUCT_SAMPLE,
            sellerOrderCounts: $this->orderDailySummaryService->getSellerOrderCountResolver(),
        );

        $topVendors->each(fn (Model $shop): array => $this->getCachedShopFigures(shop: $shop));
    }

    private function warmProductListTotals(): void
    {
        $this->productService->getStorefrontList(dataLimit: 1);
        $this->productService->getSectionList(section: ProductRetailService::SECTION_FILTER, dataLimit: 1);
    }

    private function warmVendorDirectory(): void
    {
        if (getWebConfig(name: self::BUSINESS_MODE_SETTING) === self::BUSINESS_MODE_SINGLE) {
            return;
        }

        $inHouseShop = getInHouseShopConfig();
        $figures = $this->getCachedShopFigures(shop: $inHouseShop);
        $inHouseShop->products_count = $figures['products_count'];
        $inHouseShop->average_rating = $figures['average_rating'] ?? 0;

        $this->shopService->getCachedVendorDirectory(
            shopName: null,
            orderBy: null,
            inHouseShop: $inHouseShop,
            perPage: VendorController::PAGE_SIZE,
            sellerOrderCounts: $this->orderDailySummaryService->getSellerOrderCountResolver(),
        );
    }

    /** @return array<string, mixed> */
    private function getCachedShopFigures(?Model $shop): array
    {
        return $this->shopService->getCachedShopFigures(
            shop: $shop,
            ownerProductFigures: $this->productService->getActiveOwnerFigureResolver(),
            orderCount: $this->orderDailySummaryService->getOrderCountResolver(),
        );
    }
}
