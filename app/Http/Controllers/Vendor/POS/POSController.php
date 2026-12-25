<?php

namespace App\Http\Controllers\Vendor\POS;

use App\Http\Requests\Shared\Pos\Coupon\ApplyRequest;
use App\Http\Requests\Shared\Pos\Customer\ChangeRequest;
use App\Http\Requests\Shared\Pos\Discount\UpdateRequest;
use App\Http\Requests\Shared\Pos\Product\QuickViewRequest;
use App\Services\New\AuthorService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\CouponService;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryZipCodeService;
use App\Services\New\OrderService;
use App\Services\New\Pos\PosHoldOrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use App\Traits\CommonTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class POSController extends PosBaseController
{
    use CommonTrait;

    private const CUSTOMER_OPTION_LIMIT = 20;

    private const FILTER_BRAND_PREVIEW_ROWS = 9;

    private const COUPON_STATUS_SUCCESS = 'success';

    private const COUPON_STATUS_INVALID = 'coupon_invalid';

    private const COUPON_STATUS_AMOUNT_LOW = 'amount_low';

    private const COUPON_STATUS_CART_EMPTY = 'cart_empty';

    private const EXTRA_DISCOUNT_STATUS_SUCCESS = 'success';

    private const EXTRA_DISCOUNT_STATUS_AMOUNT_LOW = 'amount_low';

    private const EXTRA_DISCOUNT_STATUS_CART_EMPTY = 'empty';

    private function posProductFilters(array $filter, array $whereIn): array
    {
        return array_filter([
            ...$whereIn,
            'added_by' => $filter['added_by'] ?? null,
            'seller_id' => $filter['seller_id'] ?? null,
            'product_type' => $filter['product_type'] ?? ($whereIn['product_type'] ?? null),
            'filter_category_ids' => $filter['filter_category_ids'] ?? [],
            'filter_sub_category_ids' => $filter['filter_sub_category_ids'] ?? [],
            'filter_sub_sub_category_ids' => $filter['filter_sub_sub_category_ids'] ?? [],
            ProductRetailService::FILTER_ACTIVE => true,
        ], static fn ($value) => $value !== null && $value !== '' && $value !== []);
    }

    private function posSearchFilters(Request $request): array
    {
        return [
            'status' => 1,
            'filter_sort_by' => $request['filter_sort_by'] ?? ProductRetailService::SORT_LATEST,
            'filter_category_ids' => $request['filter_category_ids'] ?? [],
            'filter_sub_category_ids' => $request['filter_sub_category_ids'] ?? [],
            'filter_sub_sub_category_ids' => $request['filter_sub_sub_category_ids'] ?? [],
        ];
    }

    private function posWhereInFilters(Request $request): array
    {
        return array_filter([
            'brand_id' => array_values($request['filter_brand_ids'] ?? []),
            'shop_id' => array_values($request['filter_shop_ids'] ?? []),
            'product_type' => array_values($request['filter_product_types'] ?? []),
            'status' => array_values($request['product_status'] ?? []),
        ]);
    }

    public function __construct(
        private readonly AuthorService $authorService,
        private readonly VendorService $vendorService,
        private readonly BrandService $brandService,
        private readonly CategoryService $categoryService,
        ProductRetailService $retailProductService,
        CustomerService $customerService,
        PosHoldOrderService $posHoldOrderService,
        private readonly ShopService $shopService,
        private readonly CouponService $couponService,
        private readonly OrderService $orderService,
        private readonly DeliveryZipCodeService $deliveryZipCodeService,
        private readonly PublishingHouseService $publishingHouseService,
    ) {
        parent::__construct(retailProductService: $retailProductService, customerService: $customerService, posHoldOrderService: $posHoldOrderService);
    }

    public function index(?Request $request, ?string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        $vendorId = $this->getVendorId();
        if (! $this->vendorService->isPosEnabled(vendorId: $vendorId)) {
            ToastMagic::warning(translate('Access denied!!'));

            return redirect()->route('vendor.retail.dashboard.index');
        }
        $filterWhereIn = $this->posWhereInFilters($request);
        $productType = $request->input('product_type', 'physical');
        $shop = $this->shopService->findBy(params: ['id' => $vendorId]);
        $filter = $this->posSearchFilters($request);
        $filter['added_by'] = 'seller';
        $filter['seller_id'] = $vendorId;
        $searchValue = $request['searchValue'] ?? null;
        if (! empty($searchValue)) {
            $allSearchResults = $this->retailProductService->getList(searchValue: $searchValue, dataLimit: getWebConfig('pagination_limit'), filters: $this->posProductFilters($filter, $filterWhereIn), sortBy: $filter['filter_sort_by'] ?? null);
            if ($allSearchResults->count() > 0) {
                $firstProductType = $allSearchResults->first()?->product_type;
                if (! $request->has('product_type')) {
                    $productType = $firstProductType;
                } else {
                    $hasResultsInRequestedType = $allSearchResults->contains('product_type', $productType);
                    if (! $hasResultsInRequestedType) {
                        $productType = $firstProductType;
                    }
                }
            }
        }
        $products = $this->getPosProductList(request: $request, productType: $productType ?? 'physical', vendorId: $vendorId);
        $this->posHoldOrderService->registerCart(cartId: $this->posHoldOrderService->generateWalkInCartId());
        $this->releaseCartOfDeletedCustomer();
        $cartId = $this->posHoldOrderService->getCurrentCartId();
        $selectedCustomer = $this->selectedCustomer();
        $summaryData = array_merge($this->posHoldOrderService->getSummaryData(), $this->getCurrentCustomerSummary());
        $cartItems = $this->getCartSummary(cartId: $cartId);
        $order = $this->orderService->findBy(params: ['id' => $this->posHoldOrderService->getLastOrderId()]);
        $totalHoldOrder = $summaryData['totalHoldOrders'];
        $countries = getWebConfig(name: 'delivery_country_restriction') ? $this->get_delivery_country_array() : COUNTRIES;
        $zipCodes = getWebConfig(name: 'delivery_zip_code_area_restriction') ? $this->deliveryZipCodeService->getList(dataLimit: 'all') : 0;
        $productCounts = $this->posHoldOrderService->getProductCounts();

        $productBrands = $this->brandService->getList(
            dataLimit: self::FILTER_BRAND_PREVIEW_ROWS,
            page: 1,
            sortBy: BrandService::SORT_NEWEST_ID,
        )->getCollection();

        $productCategories = $this->categoryService->getFilterTree(
            expandedIds: [...(array) $request['filter_category_ids'], ...(array) $request['filter_sub_category_ids']],
            sortBy: CategoryService::SORT_NEWEST_ID,
        );

        return view('vendor-views.pos.index', compact(
            'products',
            'cartId',
            'selectedCustomer',
            'shop',
            'searchValue',
            'summaryData',
            'cartItems',
            'order',
            'totalHoldOrder',
            'countries',
            'zipCodes',
            'productType',
            'productCounts',
            'productBrands',
            'productCategories',
        ));
    }

    private function getPosProductList(Request $request, string $productType, int $vendorId): LengthAwarePaginator
    {
        $filter = $this->posSearchFilters($request);
        $filter['added_by'] = 'seller';
        $filter['seller_id'] = $vendorId;
        $filter['product_type'] = $productType;

        return $this->retailProductService->getList(
            searchValue: $request['searchValue'] ?? null,
            dataLimit: getWebConfig('pagination_limit'),
            relations: ['clearanceSale' => fn ($query) => $query->active()],
            filters: $this->posProductFilters($filter, $this->posWhereInFilters($request)),
            sortBy: $filter['filter_sort_by'],
        );
    }

    public function getProductListView(Request $request): JsonResponse
    {
        $products = $this->getPosProductList(request: $request, productType: $request['product_type'] ?? 'physical', vendorId: $this->getVendorId());

        return response()->json([
            'view' => view('vendor-views.pos.partials._product-list', compact('products'))->render(),
            'hasMorePages' => $products->hasMorePages(),
            'productCounts' => $this->posHoldOrderService->getProductCounts(),
        ]);
    }

    public function getCategoryChildOptions(Request $request): JsonResponse
    {
        $children = $this->categoryService->getFilterChildren(parentIds: [(int) $request['parent_id']]);

        return response()->json($children->map(fn (Model $category): array => [
            'id' => $category->id,
            'text' => $category->name,
            'has_children' => $category->sub_category_count > 0,
        ])->values());
    }

    public function getCustomerOptions(Request $request): JsonResponse
    {
        $customers = $this->customerService->getNameOptions(
            searchValue: $request['searchValue'],
            excludesWalkingCustomer: true,
            dataLimit: self::CUSTOMER_OPTION_LIMIT,
            orderedFromSellerId: $this->getVendorId(),
            exactIdentity: $request['searchValue'],
        );

        return response()->json(
            $customers->map(fn ($customer): array => ['id' => $customer->id, 'text' => $customer->text])->values()->all(),
        );
    }

    private function selectedCustomer(): ?array
    {
        $customerId = $this->posHoldOrderService->getCurrentCustomerId();
        $customer = $customerId === PosHoldOrderService::WALK_IN_CUSTOMER_ID ? null : $this->customerService->find(id: $customerId);

        return $customer === null ? null : ['id' => $customer->id, 'name' => trim($customer->f_name.' '.$customer->l_name)];
    }

    public function changeCustomer(ChangeRequest $request): JsonResponse
    {
        $previousCustomerId = $this->posHoldOrderService->getCurrentCustomerId();
        $customerChanges = $this->posHoldOrderService->switchCustomerCart(
            cartId: $this->posHoldOrderService->getCustomerCartId(customerId: (int) $request->validated('user_id')),
        );

        $cartId = $this->posHoldOrderService->getCurrentCartId();
        $summaryData = array_merge($this->posHoldOrderService->getSummaryData(), $this->getCurrentCustomerSummary());
        $cartItems = $this->getCartSummary(cartId: $cartId);

        return response()->json([
            'view' => view('vendor-views.pos.partials._vendor-pos-customer-info', compact('summaryData', 'cartItems'))->render(),
            'cart_view' => view('vendor-views.pos.partials._cart', compact('cartId', 'cartItems'))->render(),
            'totalHoldOrders' => $this->posHoldOrderService->getTotalHoldOrders(),
            'holdNotices' => $this->customerChangeHoldNotices(customerChanges: $customerChanges, previousCustomerId: $previousCustomerId),
            'adjustmentNotices' => $this->customerChangeAdjustmentNotices(customerChanges: $customerChanges),
        ]);
    }

    public function updateDiscount(UpdateRequest $request): JsonResponse
    {
        $cartId = $this->posHoldOrderService->getCurrentCartId();

        if (! $this->posHoldOrderService->hasCartLines(cartId: $cartId)) {
            return $this->extraDiscountResponse(cartId: $cartId, status: self::EXTRA_DISCOUNT_STATUS_CART_EMPTY);
        }

        $extraDiscount = $this->posHoldOrderService->applyExtraDiscount(
            cartId: $cartId,
            type: $request->validated('type'),
            discount: (float) $request->validated('discount'),
        );

        return $extraDiscount === null
            ? $this->extraDiscountResponse(cartId: $cartId, status: self::EXTRA_DISCOUNT_STATUS_AMOUNT_LOW)
            : $this->extraDiscountResponse(cartId: $cartId, status: self::EXTRA_DISCOUNT_STATUS_SUCCESS, extraDiscount: $extraDiscount);
    }

    public function removeDiscount(): JsonResponse
    {
        $cartId = $this->posHoldOrderService->getCurrentCartId();
        $this->posHoldOrderService->removeExtraDiscount(cartId: $cartId);

        return $this->extraDiscountResponse(cartId: $cartId, status: self::EXTRA_DISCOUNT_STATUS_SUCCESS);
    }

    private function extraDiscountResponse(string $cartId, string $status, float $extraDiscount = 0): JsonResponse
    {
        $cartItems = $this->getCartSummary(cartId: $cartId);

        return response()->json([
            'extraDiscountAmount' => $extraDiscount,
            'extraDiscount' => $status,
            'view' => view('vendor-views.pos.partials._cart', compact('cartId', 'cartItems'))->render(),
        ]);
    }

    public function getCouponDiscount(ApplyRequest $request): JsonResponse
    {
        $cartId = $this->posHoldOrderService->getCurrentCartId();

        if (! $this->posHoldOrderService->hasCartLines(cartId: $cartId)) {
            return $this->couponDiscountResponse(cartId: $cartId, status: self::COUPON_STATUS_CART_EMPTY);
        }

        $cart = $this->posHoldOrderService->getCurrentCartItems();
        $customerId = $this->posHoldOrderService->getCurrentCustomerId();
        $couponCode = $request->validated('coupon_code');
        ['totalProductPrice' => $totalProductPrice, 'productDiscount' => $productDiscount] = $this->posHoldOrderService->getLinePriceTotals(cart: $cart);
        $couponResult = $this->couponService->calculateVendorPosCouponDiscount(
            couponCode: $couponCode,
            sellerId: $this->getVendorId(),
            customerId: $customerId,
            customerCouponUsageCount: $customerId === CouponService::CUSTOMER_ALL ? 0 : $this->orderService->count(filters: ['customer_type' => OrderService::CUSTOMER_TYPE_CUSTOMER, 'coupon_code' => $couponCode, 'customer_id' => $customerId]),
            totalProductPrice: (float) $totalProductPrice,
            productDiscount: (float) $productDiscount,
            extraDiscount: (float) ($cart['ext_discount'] ?? 0),
            extraDiscountType: isset($cart['ext_discount_type'], $cart['ext_discount']) ? $cart['ext_discount_type'] : null,
        );

        if ($couponResult['reason'] !== null) {
            return $this->couponDiscountResponse(
                cartId: $cartId,
                status: $couponResult['reason'] === CouponService::REASON_EXCEEDS_ORDER_TOTAL ? self::COUPON_STATUS_AMOUNT_LOW : self::COUPON_STATUS_INVALID,
            );
        }

        $coupon = $couponResult['coupon'];
        $this->posHoldOrderService->saveCoupon(cartId: $cartId, coupon: $coupon, couponCode: $coupon['code'], couponDiscount: (float) $couponResult['discount']);

        return $this->couponDiscountResponse(cartId: $cartId, status: self::COUPON_STATUS_SUCCESS);
    }

    private function couponDiscountResponse(string $cartId, string $status): JsonResponse
    {
        $cartItems = $this->getCartSummary(cartId: $cartId);

        return response()->json([
            'coupon' => $status,
            'view' => view('vendor-views.pos.partials._cart', compact('cartId', 'cartItems'))->render(),
        ]);
    }

    public function getQuickView(QuickViewRequest $request): JsonResponse
    {
        $product = $this->findVendorProduct(
            id: $request['product_id'],
            relations: ['brand', 'category', 'rating', 'tags', 'digitalVariation', 'digitalProductAuthors.author', 'clearanceSale' => fn ($query) => $query->active()],
            withCount: ['reviews'],
        );
        abort_if($product === null, 404);
        $productSubtotal = $this->getCartSummary(cartId: $this->posHoldOrderService->getCurrentCartId())['productSubtotal'];
        $productAuthorIds = $this->retailProductService->getAuthorsInfo(product: $product)['ids'];
        $digitalProductAuthors = $this->authorService->getList(dataLimit: 'all');
        $productPublishingHouseIds = $this->retailProductService->getPublishingHouseInfo(product: $product)['ids'];
        $publishingHouseRepo = $this->publishingHouseService->getList(dataLimit: 'all');

        $quickView = $this->quickViewDisplayData(
            product: $product,
            digitalProductAuthors: $digitalProductAuthors,
            productAuthorIds: $productAuthorIds,
            publishingHouseRepo: $publishingHouseRepo,
            productPublishingHouseIds: $productPublishingHouseIds,
        );

        return response()->json([
            'success' => 1,
            'view' => view('vendor-views.pos.partials._quick-view', array_merge(
                compact('product', 'digitalProductAuthors', 'productAuthorIds', 'productPublishingHouseIds', 'publishingHouseRepo', 'productSubtotal'),
                $quickView,
            ))->render(),
        ]);
    }

    private function quickViewDisplayData(mixed $product, mixed $digitalProductAuthors, array $productAuthorIds, mixed $publishingHouseRepo, array $productPublishingHouseIds): array
    {
        $variations = json_decode($product->retailDetail?->variation ?? '[]', true) ?? [];
        $hasVariations = is_array($variations) && count($variations) > 0;
        $allVariationsOutOfStock = false;

        if ($hasVariations) {
            $currentStock = $variations[0]['qty'] ?? 0;
            $allVariationsOutOfStock = collect($variations)->every(fn ($variation) => empty($variation['qty']));
        } else {
            $currentStock = max(0, $product->current_stock);
        }

        $isDigital = $product->product_type === 'digital';
        $imageSources = (! $isDigital && ! empty($product->retailDetail?->color_image) && count($product->color_images_full_url) > 0)
            ? $product->color_images_full_url
            : $product->images_full_url;

        return [
            'currentStock' => $currentStock,
            'isDigital' => $isDigital,
            'isOutOfStock' => ($hasVariations && $allVariationsOutOfStock) || $currentStock < 1,
            'imageSources' => collect($imageSources)->map(fn ($photo): array => [
                'url' => getStorageImages(path: isset($photo['image_name']) ? $photo['image_name'] : $photo, type: 'backend-product'),
                'color' => $photo['color'] ?? '',
            ])->all(),
            'selectedAuthorNames' => collect($digitalProductAuthors)->whereIn('id', $productAuthorIds)->pluck('name')->toArray(),
            'selectedPublisherNames' => collect($publishingHouseRepo)->whereIn('id', $productPublishingHouseIds)->pluck('name')->toArray(),
        ];
    }

    public function getSearchedProductsView(Request $request): JsonResponse
    {
        $products = $this->retailProductService->getList(
            searchValue: $request['name'],
            dataLimit: ProductRetailService::SEARCH_RESULT_LIMIT,
            page: 1,
            relations: ['category', 'brand', 'clearanceSale' => fn ($query) => $query->active()],
            filters: [
                'added_by' => ProductRetailService::ADDED_BY_SELLER,
                'seller_id' => $this->getVendorId(),
                'status' => 1,
                ProductRetailService::FILTER_ACTIVE => true,
            ],
        );

        $data = [
            'count' => $products->count(),
            'result' => view('shared.pos._search-product', compact('products'))->render(),
        ];
        if ($products->count() > 0) {
            $data += ['id' => $products[0]->id];
        }

        return response()->json($data);
    }
}
