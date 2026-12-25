<?php

namespace App\Http\Controllers\Admin\Product;

use App\Contracts\BusinessModuleServiceResolver;
use App\Enums\BusinessModule;
use App\Exports\CustomerReviewListExport;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Product\ReviewReplyRequest;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use App\Services\New\ReviewModalDataBuilder;
use App\Services\New\ReviewReplyMapBuilder;
use App\Services\New\ReviewReplyService;
use App\Services\New\ReviewService;
use App\Services\New\ShopService;
use App\Traits\BusinessModuleScopeTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewController extends BaseController
{
    use BusinessModuleScopeTrait;

    private const LIST_RELATIONS = ['product.seller.shop', 'customer', 'replies', 'order.details'];

    private const EXPORT_RELATIONS = ['product.seller.shop', 'customer'];

    private const PRODUCT_PICKER_RELATIONS = ['category', 'brand', 'seller.shop'];

    private const PRODUCT_SEARCH_LIMIT = 20;

    private const VENDOR_CARD_LIMIT = 20;

    private const CUSTOMER_OPTION_ALL = 'all';

    private const WALKING_CUSTOMER_ID = 0;

    private const IN_HOUSE_VENDOR_ID = '0';

    private const RETAIL_VIEW_VENDOR_OWNER = 'vendor';

    private const EXPORT_FILE_NAME = 'Customer-Review-List.xlsx';

    private const EXPORT_ALL_PRODUCTS = 'all_products';

    private const EXPORT_ALL_CUSTOMERS = 'all_customers';

    private const BUSINESS_MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    private const RETAIL_SERVICES = [
        ReviewService::class => ReviewService::class,
        ProductService::class => ProductRetailService::class,
        OrderService::class => OrderService::class,
    ];

    private const UNFILTERED_LIST_FILTERS = [
        'delivery_man_id' => null,
        ReviewService::FILTER_INCLUDE_INACTIVE => true,
    ];

    /** @var array<string, array<string, mixed>> */
    private array $moduleListFilters = [];

    /** @var array<string, object|null> */
    private array $moduleServices = [];

    public function __construct(
        private readonly CustomerService $customerService,
        private readonly ReviewModalDataBuilder $reviewModalDataBuilder,
        private readonly ReviewReplyService $reviewReplyService,
        private readonly ShopService $shopService,
        private readonly BusinessModuleServiceResolver $businessModuleServiceResolver,
        private readonly ReviewReplyMapBuilder $reviewReplyMapBuilder,
    ) {}

    protected function businessModuleAllowList(): array
    {
        return array_values(array_filter(
            self::BUSINESS_MODULES,
            fn (string $module): bool => $this->moduleService(module: $module, service: ReviewService::class) !== null,
        ));
    }

    public function index(?Request $request, ?string $type = null): View
    {
        $module = $this->resolveModule($request->route('business_module'));
        $productService = $this->productService($module);
        $vendorShopPage = $this->vendorShopCards(module: $module);

        $reviews = $this->reviewService($module)->getList(
            dataLimit: getWebConfig(name: 'pagination_limit'),
            relations: self::LIST_RELATIONS,
            filters: $this->listFilters(request: $request, module: $module),
            sortBy: ReviewService::SORT_NEWEST_ID,
        )->appends($request->query());

        return view('admin-views.reviews.list', [
            'reviews' => $reviews,
            'reviewModalData' => $this->reviewModalDataBuilder->build(reviews: $reviews),
            'ownReplies' => $this->reviewReplyMapBuilder->build(reviews: $reviews, repliedBy: ReviewReplyService::ADDED_BY_ADMIN),
            'productViewUrls' => $this->getProductViewUrls(reviews: $reviews, module: $module),
            'products' => $productService->getReviewedOptions(
                searchValue: $request['searchValue'],
                limit: (int) getWebConfig(name: 'pagination_limit'),
                relations: self::PRODUCT_PICKER_RELATIONS,
            ),
            'shopList' => $this->shopService->prependInHouseShop(
                vendors: $vendorShopPage->getCollection(),
                inHouseShop: $this->inHouseShopCard($module),
            ),
            'hasMoreVendors' => $vendorShopPage->hasMorePages(),
            'nextVendorPage' => 2,
            'product' => $productService->find(id: $this->nullIfBlank($request['product_id']), relations: []),
            'vendor' => $this->findVendorShop($this->nullIfBlank($request['vendor_id'])),
            'from' => $request['from'],
            'to' => $request['to'],
            'customer_id' => $request['customer_id'],
            'vendor_id' => $request['vendor_id'],
            'product_id' => $request['product_id'],
            'status' => $request['status'],
            'searchValue' => $request['searchValue'],
            'selectedCustomer' => $this->selectedCustomerOption($request['customer_id']),
            'hasActiveFilter' => $this->hasReviewListFilter($request),
            'businessModuleTabs' => $this->businessModuleTabs(),
            'activeBusinessModule' => $module,
        ]);
    }

    public function searchVendor(Request $request): JsonResponse
    {
        $module = $this->resolveModule($request->route('business_module'));
        $page = max(1, (int) $request['page']);
        $vendorShopPage = $this->vendorShopCards(module: $module, searchValue: $request['searchValue'], page: $page);
        $vendorShops = $vendorShopPage->getCollection();

        $shopList = $page === 1 && $this->matchesInHouseShopName($request['searchValue'])
            ? $this->shopService->prependInHouseShop(vendors: $vendorShops, inHouseShop: $this->inHouseShopCard($module))
            : $vendorShops;

        return response()->json([
            'result' => view('admin-views.reviews._review-vendors', [
                'shopList' => $shopList,
                'hasMoreVendors' => $vendorShopPage->hasMorePages(),
                'nextVendorPage' => $page + 1,
            ])->render(),
            'count' => count($shopList),
            'hasMore' => $vendorShopPage->hasMorePages(),
        ]);
    }

    public function updateStatus(Request $request): RedirectResponse|JsonResponse
    {
        $module = $this->resolveModule($request->route('business_module'));

        $this->reviewService($module)->updateStatus(id: $request['id'], status: (bool) ($request['status'] ?? 0));

        if ($request->ajax()) {
            return response()->json([
                'status' => 1,
                'message' => translate('Review status updated.'),
            ]);
        }

        ToastMagic::success(translate('Review status updated'));

        return back();
    }

    public function exportList(Request $request): BinaryFileResponse|RedirectResponse
    {
        $module = $this->resolveModule($request->route('business_module'));
        $productService = $this->productService($module);
        $product = $productService->find(id: $this->nullIfBlank($request['product_id']), relations: []);
        $customer = $this->findFilteredCustomer($request['customer_id']);

        return Excel::download(new CustomerReviewListExport([
            'data-from' => 'admin',
            'business_module' => $this->moduleLabel($module),
            'reviews' => $this->reviewService($module)->getList(
                dataLimit: 'all',
                relations: self::EXPORT_RELATIONS,
                filters: $this->listFilters(request: $request, module: $module),
                sortBy: ReviewService::SORT_NEWEST_ID,
            ),
            'product_name' => $product?->name ?? self::EXPORT_ALL_PRODUCTS,
            'customer_name' => $customer ?? self::EXPORT_ALL_CUSTOMERS,
            'from' => $request['from'],
            'to' => $request['to'],
            'status' => $request['status'],
            'key' => $request['searchValue'],
        ]), self::EXPORT_FILE_NAME);
    }

    public function getCustomerList(Request $request): JsonResponse
    {
        return response()->json($this->customerOptions(searchValue: $request['searchValue']));
    }

    public function search(Request $request): JsonResponse
    {
        $products = $this->productService($this->resolveModule($request->route('business_module')))->getList(
            searchValue: $request['name'],
            dataLimit: self::PRODUCT_SEARCH_LIMIT,
            relations: self::PRODUCT_PICKER_RELATIONS,
            filters: [ProductService::FILTER_ACTIVE => true],
        );

        return response()->json([
            'result' => view('admin-views.partials._search-product', compact('products'))->render(),
        ]);
    }

    public function addReviewReply(ReviewReplyRequest $request): RedirectResponse
    {
        $review = $this->reviewService($this->resolveModule($request->route('business_module')))->findForInHouse(id: (int) $request['review_id']);
        abort_if($review === null, 404);

        $this->reviewReplyService->updateBy(
            params: [
                'review_id' => $review->id,
                'added_by' => ReviewReplyService::ADDED_BY_ADMIN,
            ],
            data: ['added_by_id' => auth('admin')->id(), 'reply_text' => $request['reply_text']],
        );

        return back();
    }

    private function reviewService(string $module): ReviewService
    {
        return $this->moduleService(module: $module, service: ReviewService::class);
    }

    private function productService(string $module): ProductService
    {
        return $this->moduleService(module: $module, service: ProductService::class);
    }

    private function orderService(string $module): OrderService
    {
        return $this->moduleService(module: $module, service: OrderService::class);
    }

    private function moduleService(string $module, string $service): ?object
    {
        $key = $module.':'.$service;

        if (! array_key_exists($key, $this->moduleServices)) {
            $this->moduleServices[$key] = $module === BusinessModule::RETAIL
                ? app(self::RETAIL_SERVICES[$service])
                : $this->businessModuleServiceResolver->resolve(businessModule: $module, service: $service);
        }

        return $this->moduleServices[$key];
    }

    /** @return array<int, string> */
    private function getProductViewUrls(LengthAwarePaginator $reviews, string $module): array
    {
        $urls = [];

        foreach ($reviews as $review) {
            if ($review->product !== null) {
                $urls[$review->id] = $this->getProductViewUrl(product: $review->product, module: $module);
            }
        }

        return $urls;
    }

    private function getProductViewUrl(Model $product, string $module): string
    {
        if ($module === BusinessModule::WHOLESALE) {
            return route('admin.wholesale.products.view.overview', ['id' => $product->id]);
        }

        return route('admin.retail.products.view', [
            'addedBy' => $product->added_by === ProductService::ADDED_BY_SELLER ? self::RETAIL_VIEW_VENDOR_OWNER : ProductService::OWNER_IN_HOUSE,
            'id' => $product->id,
        ]);
    }

    private function moduleLabel(string $module): string
    {
        return match ($module) {
            BusinessModule::WHOLESALE => translate('Wholesale'),
            BusinessModule::AUCTION => translate('Auction'),
            default => translate('Retail'),
        };
    }

    /** @return array<string, array{label: string, url: string, count: ?int}> */
    private function businessModuleTabs(): array
    {
        $tabs = [];

        foreach (array_keys($this->getAvailableModules()) as $moduleKey) {
            $tabs[$moduleKey] = [
                'label' => $this->moduleLabel($moduleKey),
                'url' => route('admin.people.reviews.list', ['business_module' => $moduleKey]),
                'count' => $this->reviewService($moduleKey)->getCachedCount(filters: self::UNFILTERED_LIST_FILTERS),
            ];
        }

        return $tabs;
    }

    private function listFilters(?Request $request, string $module): array
    {
        return $this->moduleListFilters[$module] ??= $this->buildListFilters($request, $this->productService($module));
    }

    private function buildListFilters(?Request $request, ProductService $productService): array
    {
        $searchValue = $this->nullIfBlank($request['searchValue']);
        $vendorId = $this->nullIfBlank($request['vendor_id']);

        return [
            ...$this->columnFilters($request),
            ...$this->dateFilters($request),
            ...($searchValue === null
                ? $this->vendorFilters(productService: $productService, vendorId: $vendorId)
                : $this->searchFilters(
                    productService: $productService,
                    searchValue: $searchValue,
                    vendorId: $vendorId,
                )),
            ReviewService::FILTER_INCLUDE_INACTIVE => true,
        ];
    }

    private function columnFilters(?Request $request): array
    {
        $filters = ['delivery_man_id' => null];
        $productId = $this->nullIfBlank($request['product_id']);
        $customerId = $this->nullIfBlank($request['customer_id']);
        $status = $this->nullIfBlank($request['status']);

        if ($productId !== null) {
            $filters['product_id'] = $productId;
        }

        if ($customerId !== null && $customerId !== self::CUSTOMER_OPTION_ALL) {
            $filters['customer_id'] = $customerId;
        }

        if ($status !== null) {
            $filters['status'] = $status;
        }

        return $filters;
    }

    private function dateFilters(?Request $request): array
    {
        $filters = [];
        $dateFrom = $this->nullIfBlank($request['from']);
        $dateTo = $this->nullIfBlank($request['to']);

        if ($dateFrom !== null) {
            $filters[ReviewService::FILTER_DATE_FROM] = $dateFrom;
        }

        if ($dateTo !== null) {
            $filters[ReviewService::FILTER_DATE_TO] = $dateTo;
        }

        return $filters;
    }

    private function vendorFilters(ProductService $productService, ?string $vendorId): array
    {
        return $vendorId === null
            ? []
            : [ReviewService::FILTER_MATCHING_PRODUCT_IDS => $productService->getIds(
                filters: $this->vendorProductOwnership($vendorId),
            )];
    }

    private function searchFilters(ProductService $productService, string $searchValue, ?string $vendorId): array
    {
        return [
            ReviewService::FILTER_MATCHING_PRODUCT_IDS => $productService->getIds(
                filters: $vendorId === null ? [] : $this->vendorProductOwnership($vendorId),
                searchValue: $searchValue,
            ),
            ReviewService::FILTER_MATCHING_CUSTOMER_IDS => $this->customerService->getIdQueryMatchingAnyNameWord(
                searchValue: $searchValue,
            ),
        ];
    }

    private function vendorProductOwnership(string $vendorId): array
    {
        return $vendorId === self::IN_HOUSE_VENDOR_ID
            ? ['added_by' => ProductService::ADDED_BY_IN_HOUSE]
            : ['added_by' => ProductService::ADDED_BY_SELLER, 'seller_id' => $vendorId];
    }

    private function vendorShopCards(string $module, ?string $searchValue = null, int $page = 1): LengthAwarePaginator
    {
        $vendorShops = $this->shopService->getList(
            searchValue: $searchValue,
            dataLimit: self::VENDOR_CARD_LIMIT,
            page: $page,
            filters: ['author_type' => ShopService::AUTHOR_TYPE_VENDOR],
        );

        $this->shopService->attachSellerRatings(
            shops: $vendorShops->getCollection(),
            ratingsBySeller: $this->reviewService($module)->getRatingBreakdownBySellers(
                sellerIds: $vendorShops->getCollection()->pluck('seller_id')->map(fn (mixed $id): int => (int) $id)->all(),
            ),
        );

        return $vendorShops;
    }

    private function inHouseShopCard(string $module): Model
    {
        $ratings = $this->reviewService($module)->getCachedStarRatingSummary(filters: [
            ReviewService::FILTER_PRODUCT_OWNER => ['added_by' => ProductService::ADDED_BY_ADMIN],
        ]);
        $inHouseShop = getInHouseShopConfig();

        $inHouseShop->products_count = $this->productService($module)->getCachedActiveCountsByOwners(sellerIds: [], includeInHouse: true)[ProductService::OWNER_IN_HOUSE] ?? 0;
        $inHouseShop->review_count = $ratings['rating_count'];
        $inHouseShop->average_rating = $ratings['average_rating'];
        $inHouseShop->positive_review = $ratings['positive_percentage'];
        $inHouseShop->orders_count = $this->orderService($module)->getCachedCountsBySellers(sellerIds: [], includeInHouse: true)[OrderService::OWNER_IN_HOUSE] ?? 0;
        $inHouseShop->is_vacation_mode_now = checkVendorAbility(type: 'inhouse', status: 'vacation_status') ? 1 : 0;

        return $inHouseShop;
    }

    private function matchesInHouseShopName(?string $searchValue): bool
    {
        return $searchValue === null
            || str_contains(strtolower(getInHouseShopConfig(key: 'name')), strtolower($searchValue));
    }

    private function findVendorShop(?string $vendorId): ?Model
    {
        return $vendorId === null || $vendorId === self::IN_HOUSE_VENDOR_ID
            ? null
            : $this->shopService->findBy(params: [
                'seller_id' => $vendorId,
                'author_type' => ShopService::AUTHOR_TYPE_VENDOR,
            ]);
    }

    private function findFilteredCustomer(mixed $customerId): ?Model
    {
        $customerId = $this->nullIfBlank($customerId);

        return $customerId === null || $customerId === self::CUSTOMER_OPTION_ALL
            ? null
            : $this->customerService->find(id: $customerId, relations: []);
    }

    private function customerOptions(?string $searchValue = null, int|string $dataLimit = DEFAULT_DATA_LIMIT): array
    {
        $customers = $this->customerService->getNameOptions(searchValue: $searchValue, dataLimit: $dataLimit)
            ->filter(fn (Model $customer): bool => $customer->id != self::WALKING_CUSTOMER_ID)
            ->values()
            ->toArray();

        array_unshift($customers, ['id' => self::CUSTOMER_OPTION_ALL, 'text' => translate('All Customer')]);

        return $customers;
    }

    private function selectedCustomerOption(mixed $customerId): ?array
    {
        $customer = $this->findFilteredCustomer($customerId);

        return $customer === null
            ? null
            : ['id' => $customer->id, 'text' => trim($customer->f_name.' '.$customer->l_name)];
    }

    private function hasReviewListFilter(Request $request): bool
    {
        return (bool) array_filter([
            $request['product_id'],
            $request['vendor_id'],
            $request['customer_id'] === self::CUSTOMER_OPTION_ALL ? null : $request['customer_id'],
            $request['status'],
            $request['from'],
            $request['to'],
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function nullIfBlank(mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }
}
