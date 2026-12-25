<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Enums\BusinessModule;
use App\Enums\UserType;
use App\Events\CustomerRegistrationEvent;
use App\Events\DigitalProductDownloadEvent;
use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Vendor\Pos\CustomerStoreRequest;
use App\Http\Requests\Vendor\Pos\OrderPlaceRequest;
use App\Http\Requests\Vendor\Pos\TaxAmountRequest;
use App\Http\Resources\V6\Customer\CategoryResource;
use App\Http\Resources\V6\Vendor\CustomerResource;
use App\Http\Resources\V6\Vendor\OrderResource;
use App\Http\Resources\V6\Vendor\PosProductResource;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\BusinessSettingService;
use App\Services\New\CartService;
use App\Services\New\CategoryService;
use App\Services\New\ColorService;
use App\Services\New\CouponService;
use App\Services\New\CustomerService;
use App\Services\New\DigitalProductVariationService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\OrderTaxService;
use App\Services\New\Pos\PosCartService;
use App\Services\New\ProductRetailService;
use App\Services\New\Promotion\PromotionAttributionResolver;
use App\Services\New\StorageService;
use App\Utils\Helpers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class PosController extends BaseApiController
{
    private const GENERATED_PASSWORD_LENGTH = 32;

    private const NO_CATEGORY = 0;

    private const SNAPSHOT_SELLER_SECRET_ATTRIBUTES = [
        'password', 'auth_token', 'remember_token', 'cm_firebase_token', 'cm_firebase_token_web',
        'bank_name', 'branch', 'account_no', 'holder_name',
    ];

    public function __construct(
        private readonly CustomerService $customerService,
        private readonly PasswordResetService $passwordResetService,
        private readonly CategoryService $categoryService,
        private readonly ProductRetailService $productService,
        private readonly ColorService $colorService,
        private readonly CartService $cartService,
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly DigitalProductVariationService $digitalProductVariationService,
        private readonly StorageService $storageService,
        private readonly OrderTaxService $orderTaxService,
        private readonly PromotionAttributionResolver $promotionAttributionResolver,
        private readonly PosCartService $posCartService,
        private readonly CouponService $couponService,
    ) {}

    #[ApiDoc(
        summary: 'Search customers for the POS counter',
        tag: 'POS',
        query: [
            'search' => 'nullable|string',
            'limit' => 'nullable|string',
            'offset' => 'nullable|integer',
            'include_walking_customer' => 'nullable|boolean',
        ],
        status: [401, 403],
        guard: 'seller',
    )]
    public function getCustomers(Request $request): JsonResponse
    {
        $args = ['search' => $request->query('search')];
        ['limit' => $limit, 'offset' => $offset] = $this->listArgsAllowingAll(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);

        $customers = $this->customerService->getList(
            searchValue: $args['search'],
            dataLimit: $limit,
            page: $offset,
            filters: [
                CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => ! $request->boolean('include_walking_customer'),
                CustomerService::FILTER_INCLUDE_WALKING_CUSTOMER => $request->boolean('include_walking_customer'),
                CustomerService::FILTER_ORDERED_FROM_SELLER => (int) $request->attributes->get('seller')->id,
                CustomerService::FILTER_EXACT_IDENTITY => $args['search'],
            ],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => CustomerResource::collection($customers),
                'params' => $this->paramsFormatter($args),
                'pagination' => $this->paginateFormatter($customers),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Register a customer from the POS counter',
        description: 'Creates the customer with an unguessable password and issues a reset token, so the welcome mail is the only way in.',
        tag: 'POS',
        status: [401, 403, 422],
        guard: 'seller',
    )]
    public function storeCustomer(CustomerStoreRequest $request): JsonResponse
    {
        $customer = DB::transaction(function () use ($request) {
            $customer = $this->customerService->create(data: $request->validated() + [
                'password' => Str::random(self::GENERATED_PASSWORD_LENGTH),
            ]);

            $this->passwordResetService->create(data: [
                'identity' => $request['phone'],
                'user_type' => UserType::CUSTOMER,
            ]);

            return $customer;
        });

        event(new CustomerRegistrationEvent(email: $request['email'], data: $this->welcomeMailData($request)));

        return $this->responseFormatter(
            config: config('response.customer_added_successfully'),
            content: ['data' => new CustomerResource($customer)],
        );
    }

    #[ApiDoc(
        summary: 'Retail category tree for the POS counter',
        description: 'Top-level categories by priority, each with its sub and sub-sub categories.',
        tag: 'POS',
        status: [401, 403],
        guard: 'seller',
    )]
    public function getCategories(): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => CategoryResource::collection($this->categoryService->getTree())->resolve()],
        );
    }

    #[ApiDoc(
        summary: 'Active products of the authenticated seller for the POS counter',
        description: 'category_ids accepts a list or a JSON string of category, sub category or sub-sub category ids; 0 means every category. search matches every word of the product name.',
        tag: 'POS',
        query: [
            'search' => 'nullable|string',
            'category_ids' => 'nullable|string',
            'limit' => 'nullable|integer',
            'offset' => 'nullable|integer',
        ],
        status: [401, 403],
        guard: 'seller',
    )]
    public function getProducts(Request $request): JsonResponse
    {
        $args = $request->only(['search', 'category_ids', 'limit', 'offset']);

        $listArgs = $this->listArgs(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);

        $products = $this->productService->getPosList(
            sellerId: (int) $request->attributes->get('seller')->id,
            categoryIds: $this->categoryIds($args['category_ids'] ?? null),
            searchValue: $args['search'] ?? null,
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
            relations: ['retailDetail'],
        );

        $this->withFormattedColors(products: $products->getCollection()->all());

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => PosProductResource::collection($products->getCollection())->resolve(),
                'params' => $this->paramsFormatter($args),
                'pagination' => $this->paginateFormatter($products),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Find a product of the authenticated seller by its barcode',
        tag: 'POS',
        query: [
            'code' => 'required|string',
        ],
        status: [401, 403, 404],
        guard: 'seller',
    )]
    public function findProductByBarcode(Request $request): JsonResponse
    {
        $code = (string) $request->query('code', '');

        $product = $code === '' ? null : $this->productService->findSellerProductBy(
            sellerId: (int) $request->attributes->get('seller')->id,
            filters: ['code' => $code],
            relations: ['clearanceSale' => fn ($query) => $query->active()->with(['setup'])],
            withCount: ['reviews'],
        );

        if ($product === null) {
            return $this->notFoundResponse(errorCode: 'product', message: translate('Product not found'));
        }

        $this->withFormattedColors(products: [$product]);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => PosProductResource::make($product)->resolve()],
        );
    }

    #[ApiDoc(
        summary: 'Calculate the tax, coupon share and extra discount share of each POS basket line',
        description: 'Returns the posted basket with total_tax_amount and modified_cart, which is posted back when placing the order. Every product must belong to the authenticated seller.',
        tag: 'POS',
        status: [401, 403, 404, 422],
        guard: 'seller',
    )]
    public function calculateTax(TaxAmountRequest $request): JsonResponse
    {
        $data = $request->validated();
        $cartItems = $request->cartItems();

        if ($cartItems === []) {
            return $this->responseFormatter(config: config('response.data_fetched'), content: ['data' => $data]);
        }

        $products = $this->productService->getPosTaxProducts(
            sellerId: (int) $request->attributes->get('seller')->id,
            productIds: $request->cartProductIds(),
        );

        if ($products->count() !== count($request->cartProductIds())) {
            return $this->notFoundResponse(errorCode: 'product', message: translate('Product not found'));
        }

        $taxedCart = $this->cartService->calculatePosCartTax(
            cartItems: $cartItems,
            products: $products,
            couponDiscountAmount: $data['coupon_discount_amount'] ?? null,
            extraDiscount: $data['extra_discount'] ?? null,
            extraDiscountType: $data['extra_discount_type'] ?? null,
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => [
                ...$data,
                'total_tax_amount' => $taxedCart['total_tax_amount'],
                'modified_cart' => $taxedCart['modified_cart']->map(fn (array $cartItem): array => $this->taxedCartItemData($cartItem))->values()->all(),
            ]],
        );
    }

    #[ApiDoc(
        summary: 'Place a POS order for the authenticated seller',
        description: 'modified_cart is the basket returned by tax-amount. Prices, discounts, tax and the total are recalculated from the catalogue; a basket whose total no longer matches is refused with pos_order_cart_changed_409. coupon_code is checked like the vendor panel POS (a running, active seller-borne discount coupon of this seller or of every seller, the customer, the usage limit, the minimum purchase) and its discount is recalculated from the catalogue; coupon_discount_amount is ignored. An unusable coupon is refused with coupon_unusable_422, coupon_customer_mismatch_422, coupon_limit_reached_422, coupon_min_purchase_not_met_422 or coupon_exceeds_order_total_422. Wallet is not accepted as a payment method and is refused with a 422 (payment_method); a cash paid_amount below the total is refused. The stock deduction, order lines and order share one transaction. Every product must belong to the authenticated seller. Denied when POS is off for the business or for the seller. Optional Idempotency-Key header (8 to 128 letters, digits or - _ : .): a retry with the same key and body replays the first successful response with an Idempotent-Replayed header instead of repeating the write; the same key with a different body is refused with idempotency_key_reused_422, a key still in flight with idempotency_request_in_progress_409 and a malformed key with idempotency_key_invalid_400. Concurrent calls by the same caller are serialised.',
        tag: 'POS',
        status: [400, 401, 403, 409, 422],
        guard: 'seller',
    )]
    public function placeOrder(OrderPlaceRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $cartItems = $request->modifiedCartItems();
        $products = $this->productService->getPosTaxProducts(
            sellerId: $sellerId,
            productIds: $request->cartProductIds(),
            relations: ['retailDetail'],
            withCount: ['reviews'],
        );

        $missingProductId = collect($request->cartProductIds())->diff($products->pluck('id')->map(static fn ($id): int => (int) $id))->first();

        if ($missingProductId !== null) {
            return $this->productUnavailableResponse(productName: null);
        }

        $hasDigitalProduct = $products->contains(static fn (Model $product): bool => $product->product_type === ProductRetailService::PRODUCT_TYPE_DIGITAL);

        if ($request->isWalkingCustomer() && $hasDigitalProduct) {
            return $this->responseFormatter(config: config('response.pos_order_digital_product_requires_customer'));
        }

        $coupon = null;
        $couponDiscount = 0.0;

        if ($request->couponCode() !== null) {
            $couponResult = $this->calculateCouponDiscount(request: $request, sellerId: $sellerId, cartItems: $cartItems, products: $products);

            if ($couponResult['reason'] !== null) {
                return $this->responseFormatter(config: config($this->couponRejectionConfigKey(reason: $couponResult['reason'])));
            }

            $coupon = $couponResult['coupon'];
            $couponDiscount = $couponResult['discount'];
        }

        $taxedCart = $this->cartService->calculatePosCartTax(
            cartItems: $cartItems,
            products: $products,
            couponDiscountAmount: $couponDiscount,
            extraDiscount: $request->extraDiscount(),
            extraDiscountType: $request->validated('extra_discount_type'),
        );
        $orderLines = $taxedCart['modified_cart']->values()->all();
        $payableAmount = (float) $this->orderService->calculatePosCartTotal(modifiedCart: $orderLines);
        $paymentMethod = $request->paymentMethod();
        $paidAmount = $paymentMethod === PosCartService::PAYMENT_TYPE_CASH && $request->paidAmount() !== null
            ? (float) currencyConverter(amount: $request->paidAmount())
            : $payableAmount;

        $rejection = $this->posCartService->getOrderPlacementRejection(
            payableAmount: $payableAmount,
            postedAmount: (float) $this->orderService->calculatePosCartTotal(modifiedCart: $cartItems),
            paymentType: $paymentMethod,
            paidAmount: $paidAmount,
            customerId: $request->customerId(),
            isWalletEnabled: (int) $this->businessSettingService->getValueByType(type: BusinessSettingService::WALLET_STATUS) === 1,
        );

        if ($rejection !== null) {
            return $this->responseFormatter(config: config($this->placementRejectionConfigKey(rejection: $rejection)));
        }

        $lineProducts = array_map(static fn (array $orderLine): Model => $products->firstWhere('id', $orderLine['id']), $orderLines);
        $shortProduct = null;

        try {
            $orderId = DB::transaction(function () use ($request, $sellerId, $payableAmount, $paidAmount, $taxedCart, $orderLines, $lineProducts, $coupon, $couponDiscount, &$shortProduct): int {
                $orderId = $this->orderService->createSellerAppPosOrder(
                    sellerId: $sellerId,
                    input: [
                        ...$request->orderInput(),
                        'total_tax_amount' => $taxedCart['total_tax_amount'],
                        'coupon_code' => $coupon?->code,
                        'coupon_discount_amount' => $couponDiscount,
                    ],
                    orderAmount: $payableAmount,
                    paidAmount: $paidAmount,
                );

                foreach ($orderLines as $index => $orderLine) {
                    if (! $this->productService->deductPosStockIfAvailable(product: $lineProducts[$index], variant: $orderLine['variant'], quantity: (int) $orderLine['quantity'])) {
                        $shortProduct = $lineProducts[$index];
                        throw new InsufficientStockException;
                    }

                    $this->createOrderLine(orderId: $orderId, cartItem: $orderLine, product: $lineProducts[$index]);
                }

                $this->orderTaxService->createPosOrderTaxes(orderId: $orderId, cartItems: $orderLines, products: $lineProducts);
                $this->productService->refreshAggregates(productIds: array_map(static fn (Model $product): int => (int) $product->id, $lineProducts));

                return $orderId;
            });
        } catch (InsufficientStockException) {
            return $this->productUnavailableResponse(productName: $shortProduct?->name);
        }

        if ($hasDigitalProduct) {
            $this->dispatchDigitalProductDownloadMail(orderId: $orderId);
        }

        return $this->responseFormatter(config: config('response.pos_order_placed'), content: ['data' => ['order_id' => $orderId]]);
    }

    #[ApiDoc(
        summary: 'Invoice data of a POS order of the authenticated seller',
        description: 'Denied when POS is off for the business or for the seller.',
        tag: 'POS',
        status: [401, 403, 404],
        guard: 'seller',
    )]
    public function getInvoice(Request $request, int $id): JsonResponse
    {
        $seller = $request->attributes->get('seller');

        $order = $this->orderService->findForSeller(id: $id, sellerId: (int) $seller->id, relations: ['details', 'shipping']);

        if ($order === null) {
            return $this->notFoundResponse(errorCode: 'order', message: translate('Order not found'));
        }

        foreach ($order->details as $detail) {
            $detail->setAttribute('product_details', $this->invoiceProductDetails(productDetails: $detail->getRawOriginal('product_details')));
        }

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => OrderResource::make($this->orderService->withResolvedBillingAddress(orders: $order))->resolve()],
        );
    }

    private function welcomeMailData(CustomerStoreRequest $request): array
    {
        $companyName = (string) getWebConfig(name: 'company_name');

        return [
            'userName' => $request['f_name'],
            'userType' => UserType::CUSTOMER,
            'templateName' => 'registration-from-pos',
            'subject' => translate('Customer Registration Successfully Completed'),
            'title' => translate('Welcome to').' '.$companyName.'!',
            'resetPassword' => route('customer.auth.recover-password'),
            'message' => translate('Reset your password using this phone number to sign in').': '.$request['phone'],
        ];
    }

    private function categoryIds(mixed $categoryIds): array
    {
        $decoded = is_string($categoryIds) ? json_decode($categoryIds, true) : $categoryIds;

        if ($decoded === null || $decoded == self::NO_CATEGORY) {
            return [];
        }

        return array_values(array_map('intval', array_filter((array) $decoded, 'is_numeric')));
    }

    private function withFormattedColors(array $products): void
    {
        $colorNames = $this->colorService->getCachedNameMap();

        foreach ($products as $product) {
            $product->setAttribute('colors_formatted', $this->productService->getFormattedColors(product: $product, colorNames: $colorNames));
        }
    }

    private function taxedCartItemData(array $cartItem): array
    {
        $category = $cartItem['category'];

        return [
            'id' => $cartItem['id'],
            'price' => $cartItem['price'],
            'discounted_price' => $cartItem['discounted_price'],
            'discount' => $cartItem['discount'],
            'discount_type' => $cartItem['discount_type'],
            'quantity' => $cartItem['quantity'],
            'variant' => $cartItem['variant'],
            'variant_key' => $cartItem['variant_key'],
            'digital_variation_price' => $cartItem['digital_variation_price'],
            'variation' => $cartItem['variation'],
            'taxVats' => $this->taxVatData(taxVats: $cartItem['taxVats']),
            'category' => $category === null ? null : [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'icon' => $category->icon,
                'icon_full_url' => $category->icon_full_url,
                'parent_id' => $category->parent_id,
                'position' => $category->position,
                'business_module' => $category->business_module,
                'home_status' => $category->home_status,
                'priority' => $category->priority,
                'created_at' => $category->created_at,
                'updated_at' => $category->updated_at,
                'tax_vats' => $this->taxVatData(taxVats: $category->relationLoaded('taxVats') ? $category->taxVats : null),
            ],
            'coupon_discount' => $cartItem['coupon_discount'],
            'extra_discount' => $cartItem['extra_discount'],
            'applied_tax_amount' => $cartItem['applied_tax_amount'],
        ];
    }

    private function taxVatData(?iterable $taxVats): array
    {
        return collect($taxVats ?? [])->map(static fn ($taxVat): array => [
            'id' => $taxVat->id,
            'taxable_type' => $taxVat->taxable_type,
            'taxable_id' => $taxVat->taxable_id,
            'tax_id' => $taxVat->tax_id,
            'system_tax_setup_id' => $taxVat->system_tax_setup_id,
            'tax_for' => $taxVat->tax_for,
            'created_at' => $taxVat->created_at,
            'updated_at' => $taxVat->updated_at,
            'tax' => $taxVat->tax === null ? null : [
                'id' => $taxVat->tax->id,
                'name' => $taxVat->tax->name,
                'tax_rate' => $taxVat->tax->tax_rate,
                'country_code' => $taxVat->tax->country_code,
                'business_module' => $taxVat->tax->business_module,
                'is_default' => $taxVat->tax->is_default,
                'is_active' => $taxVat->tax->is_active,
            ],
        ])->values()->all();
    }

    /** @return array{reason: ?string, coupon: ?Model, discount: float} */
    private function calculateCouponDiscount(OrderPlaceRequest $request, int $sellerId, array $cartItems, Collection $products): array
    {
        $pricedCart = $this->cartService->calculatePosCartTax(
            cartItems: $cartItems,
            products: $products,
            couponDiscountAmount: 0,
            extraDiscount: 0,
            extraDiscountType: null,
        );
        $linePrices = $this->posCartService->getLinePriceTotals(cart: $pricedCart['modified_cart']->all());
        $customerId = $request->customerId();

        return $this->couponService->calculateVendorPosCouponDiscount(
            couponCode: $request->couponCode(),
            sellerId: $sellerId,
            customerId: $customerId,
            customerCouponUsageCount: $customerId === CouponService::CUSTOMER_ALL ? 0 : $this->orderService->count(filters: [
                'customer_id' => $customerId,
                'customer_type' => OrderService::CUSTOMER_TYPE_CUSTOMER,
                'coupon_code' => $request->couponCode(),
            ]),
            totalProductPrice: (float) $linePrices['totalProductPrice'],
            productDiscount: (float) $linePrices['productDiscount'],
            extraDiscount: $request->extraDiscount(),
            extraDiscountType: $request->validated('extra_discount_type'),
        );
    }

    private function couponRejectionConfigKey(string $reason): string
    {
        return match ($reason) {
            CouponService::REASON_CUSTOMER_NOT_ELIGIBLE => 'response.coupon_customer_mismatch',
            CouponService::REASON_USAGE_LIMIT_REACHED => 'response.coupon_limit_reached',
            CouponService::REASON_MINIMUM_PURCHASE_NOT_REACHED => 'response.coupon_min_purchase_not_met',
            CouponService::REASON_EXCEEDS_ORDER_TOTAL => 'response.coupon_exceeds_order_total',
            default => 'response.coupon_unusable',
        };
    }

    private function placementRejectionConfigKey(string $rejection): string
    {
        return match ($rejection) {
            PosCartService::PLACEMENT_REJECTED_CART_CHANGED => 'response.pos_order_cart_changed',
            PosCartService::PLACEMENT_REJECTED_ZERO_AMOUNT => 'response.pos_order_zero_amount',
            PosCartService::PLACEMENT_REJECTED_WALLET_DISABLED => 'response.pos_order_wallet_disabled',
            PosCartService::PLACEMENT_REJECTED_WALLET_WITHOUT_CUSTOMER => 'response.pos_order_wallet_requires_customer',
            PosCartService::PLACEMENT_REJECTED_PAID_AMOUNT_SHORT => 'response.pos_order_paid_amount_short',
            default => 'response.pos_order_wallet_insufficient_balance',
        };
    }

    private function productUnavailableResponse(?string $productName): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.pos_order_product_unavailable'),
            errors: [['error_code' => 'product', 'message' => trim(($productName ?? '').' '.translate('Not available for order place'))]],
        );
    }

    private function createOrderLine(int $orderId, array $cartItem, Model $product): void
    {
        $digitalVariation = null;
        $variationStorage = null;

        if ($product->product_type === ProductRetailService::PRODUCT_TYPE_DIGITAL && ! empty($cartItem['variant_key'])) {
            $digitalVariation = $this->digitalProductVariationService->findBy(
                params: ['product_id' => $cartItem['id'], 'variant_key' => $cartItem['variant_key']],
                relations: ['storage'],
            );
            $variationStorage = $digitalVariation === null ? null : $this->storageService->findBy(params: [
                'data_id' => $digitalVariation->id,
                'data_type' => StorageService::DATA_TYPE_DIGITAL_PRODUCT_VARIATION,
            ]);
        }

        $snapshot = $this->orderDetailService->buildPosProductSnapshot(
            cartItem: $cartItem,
            product: $product,
            digitalVariation: $digitalVariation,
            variationStorage: $variationStorage,
        );

        $this->orderDetailService->createPosOrderLine(
            orderId: $orderId,
            cartItem: $cartItem,
            productSnapshot: $snapshot['product'],
            variant: $snapshot['variant'],
            sellerId: $product->user_id,
            withoutSellerSecrets: true,
            attribution: $this->promotionAttributionResolver->attributionForLine(productId: (int) $cartItem['id'], product: $product, unitPrice: (float) $cartItem['price'], businessModule: BusinessModule::RETAIL, discountPerUnit: (float) $cartItem['discount']),
        );
    }

    private function dispatchDigitalProductDownloadMail(int $orderId): void
    {
        $order = $this->orderService->find(id: $orderId, relations: ['details.productAllStatus', 'customer']);

        if ($order?->customer === null) {
            return;
        }

        event(new DigitalProductDownloadEvent(email: $order->customer['email'], data: [
            'userName' => $order->customer->f_name,
            'userType' => UserType::CUSTOMER,
            'templateName' => 'digital-product-download',
            'order' => $order,
            'subject' => translate('Download Digital Product'),
            'title' => translate('Congratulations').'!',
            'emailId' => $order->customer['email'],
        ]));
    }

    private function invoiceProductDetails(?string $productDetails): ?array
    {
        $formatted = Helpers::product_data_formatting(json_decode((string) $productDetails, true));

        if (! is_array($formatted)) {
            return null;
        }

        if (is_array($formatted['seller'] ?? null)) {
            $formatted['seller'] = array_diff_key($formatted['seller'], array_flip(self::SNAPSHOT_SELLER_SECRET_ATTRIBUTES));
        }

        return $formatted;
    }

    private function notFoundResponse(string $errorCode, string $message): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.data_not_found'),
            errors: [['error_code' => $errorCode, 'message' => $message]],
        );
    }
}
