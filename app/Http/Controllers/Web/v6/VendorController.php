<?php

namespace App\Http\Controllers\Web\v6;

use App\Enums\StorefrontFilterOption;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Vendor\ListRequest;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use App\Services\New\RobotsMetaContentService;
use App\Services\New\ShopService;
use App\View\Composers\Web\ProductFilterSidebarComposer;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection as SupportCollection;

class VendorController extends Controller
{
    private const BUSINESS_MODE_SETTING = 'business_mode';

    private const BUSINESS_MODE_SINGLE = 'single';

    public const PAGE_SIZE = 12;

    private const IN_HOUSE_ABILITY_TYPE = 'inhouse';

    private const THEMES_WITHOUT_DIRECTORY_FILTERS = ['theme_aster'];

    /** @var array<int, string> */
    private const IN_HOUSE_PRODUCT_FILTERS = [
        'brand_id',
        'category_id',
        'sub_category_id',
        'sub_sub_category_id',
        'product_type',
        'publishing_house_id',
        'author_id',
    ];

    public function __construct(
        private readonly ShopService $shopService,
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly CategoryService $categoryService,
        private readonly BrandService $brandService,
        private readonly ProductRetailService $productService,
        private readonly ReviewService $reviewService,
        private readonly RobotsMetaContentService $robotsMetaContentService,
        private readonly AuthorService $authorService,
    ) {}

    public function index(ListRequest $request): View|RedirectResponse
    {
        $robotsMetaContentData = $this->robotsMetaContentService->findByPageNameOrDefault(
            pageName: RobotsMetaContentService::PAGE_NAME_VENDORS,
        );

        if (getWebConfig(name: self::BUSINESS_MODE_SETTING) === self::BUSINESS_MODE_SINGLE) {
            ToastMagic::warning(translate('Access denied').' !!');

            return back();
        }

        $vendorsList = $this->shopService->getCachedVendorDirectory(
            shopName: $request['shop_name'],
            orderBy: $request['order_by'],
            inHouseShop: $this->getInHouseShop($request),
            perPage: self::PAGE_SIZE,
            sellerOrderCounts: $this->orderDailySummaryService->getSellerOrderCountResolver(),
            page: max(1, (int) $request->query('page', 1)),
        );

        return view(themeViewName(key: 'all_stores_page'), [
            'vendorsList' => $vendorsList->withQueryString(),
            'order_by' => $request['order_by'],
            'robotsMetaContentData' => $robotsMetaContentData,
            ...$this->getDirectoryFilters(request: $request),
        ]);
    }

    /** @return array<string, mixed> */
    private function getDirectoryFilters(ListRequest $request): array
    {
        $linkData = [
            ProductFilterSidebarComposer::DATA_LINK_MODE => StorefrontFilterOption::LINK_VENDORS,
            ProductFilterSidebarComposer::DATA_OPTIONS_URL => route('products.filter-options'),
        ];

        if (in_array(theme_root_path(), self::THEMES_WITHOUT_DIRECTORY_FILTERS, true)) {
            return ['activeBrands' => new SupportCollection, 'categories' => new SupportCollection, 'digitalProductAuthors' => new SupportCollection, ...$linkData];
        }

        return [
            ...$this->getSidebarBrands(request: $request),
            'categories' => $this->categoryService->getCachedFacetBranches(
                selectedIds: $request->selectedCategoryIds(),
                productCounts: $this->productService->getActiveCategoryCountResolver(),
            ),
            'digitalProductAuthors' => $request['product_type'] === ProductRetailService::PRODUCT_TYPE_DIGITAL ? $this->getAuthorFacetRows() : new SupportCollection,
            ...$linkData,
        ];
    }

    /** @return array<string, mixed> */
    private function getSidebarBrands(ListRequest $request): array
    {
        if ($request->filled('brand_id')) {
            return ['activeBrands' => $this->brandService->getCachedFacetList(productCounts: $this->productService->getActiveBrandCountResolver())];
        }

        $head = $this->brandService->getCachedFacetListHead(limit: StorefrontFilterOption::PAGE_SIZE, productCounts: $this->productService->getActiveBrandCountResolver());

        return ['activeBrands' => $head['rows'], ProductFilterSidebarComposer::DATA_BRAND_TOTAL => $head['total']];
    }

    private function getAuthorFacetRows(): SupportCollection
    {
        return $this->authorService->getCachedFacetRowsRankedByProducts(
            unattachedProductCount: $this->productService->count(filters: [
                ProductRetailService::FILTER_ACTIVE => true,
                ProductRetailService::FILTER_EXCLUDE_IDS => $this->authorService->getAttachedProductIdQuery(),
                'product_type' => ProductRetailService::PRODUCT_TYPE_DIGITAL,
            ]),
        );
    }

    private function getInHouseShop(ListRequest $request): ?Model
    {
        $shopName = $request['shop_name'];

        if ($shopName && ! str_contains(strtolower(getInHouseShopConfig(key: 'name')), strtolower($shopName))) {
            return null;
        }

        $shop = getInHouseShopConfig();
        $figures = $this->shopService->getCachedShopFigures(
            shop: $shop,
            ownerProductFigures: $this->productService->getActiveOwnerFigureResolver(),
            orderCount: $this->orderDailySummaryService->getOrderCountResolver(),
        );
        $productFilters = $this->inHouseProductFilters($request);

        if ($productFilters !== []) {
            $inHouseFilters = ['added_by_user' => ProductRetailService::ADDED_BY_ADMIN, ...$productFilters];
            $productCount = $this->productService->countActive(filters: $inHouseFilters);

            if ($productCount === 0) {
                return null;
            }

            $figures = [
                ...$figures,
                ...$this->reviewService->getRatingBreakdownForProducts(productIds: $this->productService->getActiveIdQuery(filters: $inHouseFilters)),
                'products_count' => $productCount,
            ];
        }

        $shop->products_count = $figures['products_count'];
        $shop->review_count = $figures['rating_count'];
        $shop->average_rating = $figures['average_rating'] ?? 0;
        $shop->positive_review = $figures['positive_percentage'];
        $shop->orders_count = $figures['orders_count'];
        $shop->is_vacation_mode_now = checkVendorAbility(type: self::IN_HOUSE_ABILITY_TYPE, status: 'vacation_status');

        return $shop;
    }

    /** @return array<string, mixed> */
    private function inHouseProductFilters(ListRequest $request): array
    {
        $filters = [];

        foreach (self::IN_HOUSE_PRODUCT_FILTERS as $key) {
            if (! empty($request[$key])) {
                $filters[$key] = $request[$key];
            }
        }

        return $filters;
    }
}
