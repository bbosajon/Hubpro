<?php

namespace App\Builder;

use App\Enums\BusinessModule;
use App\Enums\UserType;
use App\Events\CheckoutOrdersPlacingEvent;
use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Customer\PaymentController;
use App\Models\OfflinePaymentMethod;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\CartShippingService;
use App\Services\New\CustomerService;
use App\Services\New\OfflinePaymentMethodService;
use App\Services\New\OrderService;
use App\Services\New\ShippingAddressService;
use App\Services\New\ShippingMethodService;
use App\Services\New\ShippingTypeService;
use App\Services\New\ShopService;
use App\Traits\OrderPlacementSessionTrait;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Builder\app\Contracts\CheckoutProvider as CheckoutProviderContract;
use Modules\Builder\app\Contracts\CouponProvider;
use Modules\Builder\app\Contracts\PaymentMethodProvider;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Builder\app\ValueObjects\Storefront\CheckoutQuoteDTO;
use Modules\Builder\app\ValueObjects\Storefront\CheckoutSnapshotDTO;
use Modules\Builder\app\ValueObjects\StorefrontScope;
use Modules\TaxModule\app\Traits\VatTaxManagement;
use Throwable;

class CheckoutProvider implements CheckoutProviderContract
{
    use OrderPlacementSessionTrait;
    use VatTaxManagement;

    private const TIP_PRESETS = [];

    public function __construct(
        private StorefrontContext $context,
        private PaymentMethodProvider $paymentMethods,
        private CouponProvider $coupons,
        private ShopService $shopService,
        private CartService $cartService,
        private CustomerService $customerService,
        private CartShippingService $cartShippingService,
        private ShippingTypeService $shippingTypeService,
        private ShippingMethodService $shippingMethodService,
        private ShippingAddressService $shippingAddressService,
        private OfflinePaymentMethodService $offlinePaymentMethodService,
        private OrderService $orderService,
    ) {}

    public function snapshot(?StorefrontScope $scope, ?int $customerId): CheckoutSnapshotDTO
    {
        $shop = $scope?->subTenantId ? $this->shopService->find(id: $scope->subTenantId) : null;

        $walletEnabled = (bool) config('builder.wallet_features_enabled', false) && (int) getWebConfig(name: 'wallet_status') === 1;
        $walletBalance = $customerId ? $this->money((float) ($this->customerService->find(id: $customerId)?->wallet_balance ?? 0)) : 0.0;

        $hasPhysical = $this->cartHasPhysical($this->scopeCartToVendor($scope));

        $freeDeliveryOver = $this->freeDeliveryThreshold($shop);

        return CheckoutSnapshotDTO::fromArray([
            'store' => [
                'id' => (int) ($shop->id ?? 0),
                'name' => $shop->name ?? getWebConfig(name: 'company_name'),
                'open' => $this->storeOpen($shop),
                'minOrder' => $this->money((float) (getWebConfig(name: 'minimum_order_amount') ?? 0)),
                'freeDeliveryOver' => $freeDeliveryOver === null ? null : $this->money($freeDeliveryOver),
            ],
            'deliveryTypes' => [
                'delivery' => true,
                'pickup' => false,
                'schedule' => false,
                'scheduleSlotDuration' => 0,
            ],
            'paymentMethods' => [
                'cod' => ['enabled' => $hasPhysical && (int) getWebConfig(name: 'cash_on_delivery') === 1, 'allowChangeAmount' => true],
                'offline' => ['enabled' => $hasPhysical && (int) (getWebConfig(name: 'offline_payment')['status'] ?? 0) === 1, 'methods' => $this->offlineMethods()],
                'gateways' => $this->gatewayMethods(),
                'partial' => ['enabled' => false, 'method' => null],
                'wallet' => ['enabled' => $walletEnabled, 'balance' => $walletBalance],
            ],
            'features' => [
                'tipsEnabled' => false,
                'additionalCharge' => ['enabled' => false, 'name' => '', 'amount' => 0.0],
                'extraPackaging' => ['enabled' => false, 'fee' => 0.0],
                'taxIncluded' => (int) getWebConfig(name: 'tax_included') === 1,
            ],
            'tipPresets' => self::TIP_PRESETS,
            'mostTipped' => null,
            'scheduleSlots' => [],
        ]);
    }

    public function quote(?StorefrontScope $scope, ?int $customerId, array $state): CheckoutQuoteDTO
    {
        $cartType = $this->scopeCartToVendor($scope);
        $carts = $this->refreshedCartItems(cartType: $cartType);

        $itemPrice = 0.0;
        $itemDiscount = 0.0;
        foreach ($carts as $cart) {
            $itemPrice += (float) $cart['price'] * (int) $cart['quantity'];
            $itemDiscount += (float) $cart['discount'] * (int) $cart['quantity'];
        }

        $this->ensureOrderWiseShippingSelected($cartType);
        $deliveryFee = (float) $this->cartService->getShippingCost(
            customerId: $this->shopperCustomerId(),
            guestId: $this->shopperGuestId(),
            type: $this->cartListType(cartType: $cartType),
        );
        $subtotalAfterDiscount = max(0.0, $itemPrice - $itemDiscount);

        [$couponCode, $couponTitle, $couponDiscount, $couponError, $couponFreeDelivery] = $this->resolveCoupon($state, $customerId, $scope, $subtotalAfterDiscount);

        if ($couponFreeDelivery) {
            $deliveryFee = 0.0;
        }

        $freeDelivery = $this->freeDeliveryState($cartType);
        $thresholdFreeDelivery = ! $couponFreeDelivery && $freeDelivery['shippingSaved'] > 0;
        if ($thresholdFreeDelivery) {
            $deliveryFee = max(0.0, $deliveryFee - $freeDelivery['shippingSaved']);
        }

        [$tax, $deliveryFeeTax, $taxIncluded] = $this->calculateTax($carts, $couponDiscount, $deliveryFee);

        $total = max(0.0, $subtotalAfterDiscount - $couponDiscount + $tax + $deliveryFeeTax + $deliveryFee);

        $minOrder = $this->minOrderState($cartType);
        $minQty = $this->minQtyState();

        return CheckoutQuoteDTO::fromArray([
            'itemPrice' => $this->money($itemPrice),
            'itemDiscount' => $this->money($itemDiscount),
            'couponCode' => $couponCode,
            'couponTitle' => $couponTitle,
            'couponDiscount' => $this->money($couponDiscount),
            'couponError' => $couponError,
            'tax' => $this->money($tax),
            'deliveryFeeTax' => $this->money($deliveryFeeTax),
            'taxIncluded' => $taxIncluded,
            'taxEnabled' => $this->taxEnabled(),
            'deliveryFee' => $this->money($deliveryFee),
            'deliveryFeeNote' => null,
            'additionalCharge' => 0.0,
            'dmTip' => 0.0,
            'extraPackaging' => 0.0,
            'distance' => null,
            'total' => $this->money($total),
            'cashback' => null,
            'freeDelivery' => [
                'active' => $deliveryFee <= 0,
                'reason' => $couponFreeDelivery ? 'coupon' : ($thresholdFreeDelivery ? 'threshold' : null),
                'enabled' => $freeDelivery['status'],
                'threshold' => $this->money($freeDelivery['threshold']),
                'amountNeeded' => $this->money($freeDelivery['amountNeeded']),
                'progress' => $freeDelivery['progress'],
                'qualified' => $thresholdFreeDelivery,
            ],
            'minOrder' => [
                'enabled' => $minOrder['status'],
                'met' => $minOrder['met'],
                'threshold' => $this->money($minOrder['threshold']),
                'current' => $this->money($minOrder['current']),
                'amountNeeded' => $this->money($minOrder['amountNeeded']),
                'progress' => $minOrder['progress'],
            ],
            'minQty' => [
                'met' => $minQty['met'],
                'message' => $minQty['message'],
            ],
        ]);
    }

    /** @return array{status:bool,threshold:float,amountNeeded:float,progress:int,shippingSaved:float} */
    private function freeDeliveryState(?string $cartType): array
    {
        $empty = ['status' => false, 'threshold' => 0.0, 'amountNeeded' => 0.0, 'progress' => 0, 'shippingSaved' => 0.0];

        if ((int) (getWebConfig(name: 'free_delivery_status') ?? 0) !== 1) {
            return $empty;
        }

        $groupIds = $this->cartGroupIds(cartType: $cartType);
        if ($groupIds === []) {
            return $empty;
        }

        $configured = false;
        $threshold = 0.0;
        $amountNeeded = 0.0;
        $shippingSaved = 0.0;
        $progress = 100;

        foreach ($groupIds as $groupId) {
            $group = $this->cartService->withoutPersistingRefresh(fn (): array => $this->cartService->getGroupFreeDeliveryOrderAmount(
                customerId: $this->shopperCustomerId(),
                sessionGuestId: $this->shopperGuestId(),
                requestGuestId: $this->shopperGuestId(),
                cartGroupId: (string) $groupId,
            ));
            if ((int) ($group['status'] ?? 0) !== 1) {
                continue;
            }

            $configured = true;
            $threshold = max($threshold, (float) ($group['amount'] ?? 0));
            $amountNeeded += max(0.0, (float) ($group['amount_need'] ?? 0));
            $shippingSaved += (float) ($group['shipping_cost_saved'] ?? 0);
            $progress = min($progress, (int) ($group['percentage'] ?? 0));
        }

        if (! $configured) {
            return $empty;
        }

        return [
            'status' => true,
            'threshold' => $threshold,
            'amountNeeded' => $amountNeeded,
            'progress' => $progress,
            'shippingSaved' => $shippingSaved,
        ];
    }

    /** @return array{status:bool,threshold:float,current:float,amountNeeded:float,progress:int,met:bool} */
    private function minOrderState(?string $cartType): array
    {
        $empty = ['status' => false, 'threshold' => 0.0, 'current' => 0.0, 'amountNeeded' => 0.0, 'progress' => 100, 'met' => true];

        if ((int) (getWebConfig(name: 'minimum_order_amount_status') ?? 0) !== 1) {
            return $empty;
        }

        $groupIds = $this->cartGroupIds(cartType: $cartType);
        if ($groupIds === []) {
            return $empty;
        }

        $inhouseMin = (float) (getWebConfig(name: 'minimum_order_amount') ?? 0);
        $bySeller = (int) (getWebConfig(name: 'minimum_order_amount_by_seller') ?? 0) === 1;

        $configured = false;
        $threshold = 0.0;
        $current = 0.0;
        $amountNeeded = 0.0;
        $progress = 100;

        foreach ($groupIds as $groupId) {
            $firstItem = $this->cartService->findBy(params: ['cart_group_id' => $groupId, 'is_checked' => 1], relations: ['seller']);
            if (! $firstItem) {
                continue;
            }

            $groupMin = $firstItem->seller_is === 'admin'
                ? $inhouseMin
                : ($bySeller ? (float) ($firstItem->seller->minimum_order_amount ?? 0) : 0.0);
            if ($groupMin <= 0) {
                continue;
            }

            $groupGrandTotal = (float) $this->cartService->getCartGrandTotal(
                customerId: $this->shopperCustomerId(),
                sessionGuestId: $this->shopperGuestId(),
                requestGuestId: $this->shopperGuestId(),
                cartGroupId: (string) $groupId,
                type: CartService::TYPE_CHECKED,
            );
            $shipping = (float) $this->cartService->getShippingCost(
                customerId: $this->shopperCustomerId(),
                guestId: $this->shopperGuestId(),
                cartGroupId: (string) $groupId,
                type: CartService::TYPE_CHECKED,
            );
            $groupAmount = max(0.0, $groupGrandTotal - $shipping);

            $configured = true;
            $threshold = max($threshold, $groupMin);
            $current += $groupAmount;
            $amountNeeded += max(0.0, $groupMin - $groupAmount);
            $progress = min($progress, (int) min(100, floor($groupAmount / $groupMin * 100)));
        }

        if (! $configured) {
            return $empty;
        }

        return [
            'status' => true,
            'threshold' => $threshold,
            'current' => $current,
            'amountNeeded' => $amountNeeded,
            'progress' => $progress,
            'met' => $amountNeeded <= 0,
        ];
    }

    /** @return array{met:bool,message:?string} */
    private function minQtyState(): array
    {
        $message = $this->minimumQuantityBlocker(customerId: $this->shopperCustomerId(), guestId: $this->shopperGuestId());

        return [
            'met' => $message === null,
            'message' => $message,
        ];
    }

    private function orderRuleBlocker(?int $customerId, ?int $guestId): ?string
    {
        $minimumAmount = $this->cartService->verifyCartListMinimumOrderAmount(
            customerId: $customerId,
            sessionGuestId: $guestId,
            requestGuestId: $guestId,
        );

        if ($minimumAmount['status'] == CartService::STATUS_FAILED) {
            $messages = array_map(
                fn (array $reason): string => translate('The minimum order amount for :shop is :amount', [
                    'amount' => webCurrencyConverter(amount: $reason['minimum_order_amount']),
                    'shop' => $reason['shop_name'],
                ]),
                $minimumAmount['reasons'],
            );

            return $messages !== [] ? implode(' ', $messages) : translate('Please complete minimum Order Amount');
        }

        return $this->minimumQuantityBlocker(customerId: $customerId, guestId: $guestId);
    }

    private function minimumQuantityBlocker(?int $customerId, ?int $guestId): ?string
    {
        $stockAvailability = $this->cartService->validateStockAvailability(
            customerId: $customerId,
            sessionGuestId: $guestId,
            requestGuestId: $guestId,
        );

        if ($stockAvailability['status'] != CartService::STATUS_FAILED) {
            return null;
        }

        return translate('The product :product requires a minimum quantity of :quantity', [
            'product' => $stockAvailability['product_name'],
            'quantity' => $stockAvailability['minimum_order_qty'],
        ]);
    }

    private function cartListType(?string $cartType): ?string
    {
        return $cartType === CartService::TYPE_CHECKED ? CartService::TYPE_CHECKED : null;
    }

    private function refreshedCartItems(?string $cartType): Collection
    {
        return $this->cartService->getRefreshedCartItemList(
            customerId: $this->shopperCustomerId(),
            sessionGuestId: $this->shopperGuestId(),
            requestGuestId: $this->shopperGuestId(),
            type: $this->cartListType(cartType: $cartType),
        );
    }

    private function cartGroupIds(?string $cartType): array
    {
        return $this->cartService->getCartGroupIds(
            customerId: $this->shopperCustomerId(),
            guestId: $this->shopperGuestId(),
            type: $this->cartListType(cartType: $cartType),
        );
    }

    private function physicalCartFilters(?string $cartType, array $cartGroupIds): array
    {
        return [
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            CartService::FILTER_ACTIVE_PRODUCT => true,
            'cart_group_id' => $cartGroupIds,
            ...($cartType === CartService::TYPE_CHECKED ? ['is_checked' => 1] : []),
        ];
    }

    private function shopperCustomerId(): ?int
    {
        return $this->context->shopperIsGuestFlag() === 1 ? null : $this->context->getShopperId();
    }

    private function shopperGuestId(): ?int
    {
        return $this->context->shopperIsGuestFlag() === 1 ? $this->context->getShopperId() : null;
    }

    public function placeOrder(?StorefrontScope $scope, ?int $customerId, array $state): array
    {
        $isGuest = $this->context->isGuest();
        $shopperId = $this->context->getShopperId();
        $isGuestFlag = $this->context->shopperIsGuestFlag();

        if ($isGuest && (int) getWebConfig(name: 'guest_checkout') !== 1) {
            return $this->fail('auth', translate('Sign in required') ?: 'Please sign in to place an order.');
        }
        if (! $shopperId) {
            return $this->fail('auth', translate('Sign in required') ?: 'Please sign in to place an order.');
        }

        if ($isGuestFlag === 1) {
            session(['guest_id' => $shopperId]);
            request()->merge(['is_guest' => 1, 'guest_id' => $shopperId]);
        }

        if ($this->orderService->isPlacementLockNodeLocal()) {
            return $this->placementInProgressFailure();
        }

        try {
            $lock = Cache::store(config('cache.lock_store'))->lock('storefront:place-order:'.$isGuestFlag.'-'.$shopperId, 20);
            $acquired = $lock->get();
        } catch (Throwable $exception) {
            report($exception);

            return $this->placementInProgressFailure();
        }
        if (! $acquired) {
            return $this->placementInProgressFailure();
        }

        try {
            return $this->runPlaceOrder($scope, $shopperId, $isGuestFlag, $state);
        } finally {
            $lock->release();
        }
    }

    private function placementInProgressFailure(): array
    {
        return $this->fail('order', translate('Order placement in progress') ?: 'Your order is already being placed — please wait a moment.');
    }

    private function runPlaceOrder(?StorefrontScope $scope, int $shopperId, int $isGuestFlag, array $state): array
    {
        $cartType = $this->scopeCartToVendor($scope);

        $carts = $this->cartService->getList(
            dataLimit: 'all',
            filters: [
                'customer_id' => $shopperId,
                'is_guest' => $isGuestFlag,
                ...($cartType === CartService::TYPE_CHECKED ? ['is_checked' => 1] : []),
            ],
        );
        if ($carts->isEmpty()) {
            return $this->fail('cart', translate('Your cart is empty') ?: 'Your cart is empty.');
        }

        $this->ensureOrderWiseShippingSelected($cartType);

        if ($this->unavailableShippingShops($cartType) !== []) {
            return $this->fail('order', translate('No shipping method available for this shop please contact the vendor') ?: 'This shop currently has no shipping method available. Please contact the vendor.');
        }

        $customerId = $isGuestFlag === 1 ? null : $shopperId;
        $guestId = $isGuestFlag === 1 ? $shopperId : null;

        if (! $this->hasEnoughStock(customerId: $customerId, guestId: $guestId)) {
            return $this->fail('cart', translate('The following items in your cart are currently out of stock'));
        }

        if ($blocker = $this->orderRuleBlocker(customerId: $customerId, guestId: $guestId)) {
            return $this->fail('order', $blocker);
        }

        $addressId = $this->resolveAddressId($shopperId, $isGuestFlag, $state);
        if (! $addressId) {
            return $this->fail('address', translate('Please update address information') ?: 'Please add a delivery address.');
        }
        session(['address_id' => $addressId, 'billing_address_id' => $addressId]);

        $method = strtolower((string) ($state['paymentMethod'] ?? 'cash_on_delivery'));

        if (! $carts->contains(fn ($cart) => $cart->product_type === 'physical')
            && in_array($method, ['cash_on_delivery', 'cod', 'offline_payment'], true)) {
            return $this->fail('payment', translate('Digital products must be paid online') ?: 'Digital products must be paid with a digital payment method.');
        }

        if ($this->isDigitalGateway($method)) {
            return $this->digitalPaymentRedirect($scope, $shopperId, $isGuestFlag, $state, $method);
        }

        if ($this->quote(scope: $scope, customerId: $customerId, state: $state)->total <= 0) {
            return $this->fail('order', translate('Check minimum order amount requirement') ?: 'Check the minimum order amount requirement.');
        }

        $paymentData = $this->paymentData($method, $state);
        if (isset($paymentData['error'])) {
            return $paymentData['error'];
        }

        $customer = $customerId === null ? null : $this->customerService->find(id: $customerId);
        if ($customerId !== null && $customer === null) {
            return $this->fail('auth', translate('Sign in required') ?: 'Please sign in to place an order.');
        }

        $this->scopeCartToVendor($scope);

        try {
            $placement = $this->placeCheckoutOrders(
                customer: $customer,
                guestId: $guestId,
                orderCustomer: ['id' => $shopperId, 'is_guest' => $isGuestFlag],
                orderData: array_merge([
                    'coupon_code' => $state['couponCode'] ?? session('coupon_code'),
                    'address_id' => $addressId,
                    'billing_address_id' => $addressId,
                    'transaction_ref' => '',
                ], $paymentData),
            );
        } catch (InsufficientStockException) {
            return $this->fail('cart', translate('The following items in your cart are currently out of stock'));
        } catch (LockTimeoutException) {
            return $this->placementInProgressFailure();
        } catch (Throwable $exception) {
            Log::warning('Storefront order placement failed', ['customer_id' => $shopperId, 'is_guest' => $isGuestFlag, 'error' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]);

            return $this->fail('order', translate('Could not place the order') ?: 'Could not place the order.');
        }

        $this->applyPlacementSession(placement: $placement);

        $orderId = (int) ($placement['order_ids'][0] ?? 0);
        if ($orderId <= 0) {
            return $this->fail('order', translate('Could not place the order') ?: 'Could not place the order.');
        }

        $contactPhone = $this->orderContactPhone(orderId: $orderId);
        $orderTokens = $isGuestFlag === 1 ? $this->guestOrderTokens(orderIds: $placement['order_ids']) : [];

        return [
            'success' => true,
            'orderId' => $orderId,
            'paymentRedirect' => null,
            'message' => translate('Order placed successfully') ?: 'Order placed successfully.',
            'total' => $this->money($this->orderService->getOrderAmountTotal(ids: $placement['order_ids'])),
            'contactPhone' => $contactPhone,
            'orderToken' => $orderTokens[$orderId] ?? null,
            'orderTokens' => $orderTokens,
        ];
    }

    /**
     * @param  array<int, int|string>  $orderIds
     * @return array<int, string>
     */
    private function guestOrderTokens(array $orderIds): array
    {
        $tokens = [];

        foreach ($orderIds as $orderId) {
            $phone = $this->orderContactPhone(orderId: (int) $orderId);

            if ($phone !== null) {
                $tokens[(int) $orderId] = app(GuestOrderLinkSigner::class)->sign(orderId: (int) $orderId, phone: $phone);
            }
        }

        return $tokens;
    }

    private function hasEnoughStock(?int $customerId, ?int $guestId): bool
    {
        return $this->cartService->hasEnoughStock(cartItems: $this->cartService->getRefreshedCartItemList(
            customerId: $customerId,
            sessionGuestId: $guestId,
            requestGuestId: $guestId,
            type: CartService::TYPE_CHECKED,
        ));
    }

    /**
     * @param  array{id: int, is_guest: int}  $orderCustomer
     * @param  array<string, mixed>  $orderData
     * @return array{order_ids: array<int, int>, forget_session_keys: array<int, string>, coupon_session: array<string, mixed>|null}
     */
    private function placeCheckoutOrders(?User $customer, ?int $guestId, array $orderCustomer, array $orderData): array
    {
        $placing = new CheckoutOrdersPlacingEvent(
            customer: $customer,
            requestGuestId: $guestId,
            orderCustomer: $orderCustomer,
            orderData: $orderData,
            checkoutSession: [
                'guest_id' => $guestId,
                'coupon_code' => $orderData['coupon_code'],
                'address_id' => $orderData['address_id'],
                'billing_address_id' => $orderData['billing_address_id'],
                'order_note' => session('order_note'),
            ],
        );

        event($placing);

        return $placing->placement;
    }

    private function taxEnabled(): bool
    {
        $setup = self::getTaxSystemType()['SystemTaxVat'] ?? null;

        return getCheckAddonPublishedStatus('TaxModule') && $setup && (int) ($setup->is_active ?? 0) === 1;
    }

    /** @return array{0: float, 1: float, 2: bool} */
    private function calculateTax(iterable $carts, float $couponDiscount, float $deliveryFee): array
    {
        $taxConfig = self::getTaxSystemType();
        if (! empty($taxConfig['is_included'])) {
            return [0.0, 0.0, true];
        }

        $totalDiscountedPrice = 0.0;
        $applicableShippingAmount = 0.0;
        foreach ($carts as $cart) {
            if (! $cart->product) {
                continue;
            }
            $line = ((float) $cart['price'] - (float) $cart['discount']) * (int) $cart['quantity'];
            $totalDiscountedPrice += $line;
            if (($cart->product->product_type ?? 'physical') !== 'digital') {
                $applicableShippingAmount += $line;
            }
        }

        $tax = 0.0;
        $deliveryFeeTax = 0.0;
        foreach ($carts as $cart) {
            if (! $cart->product) {
                continue;
            }
            $line = ((float) $cart['price'] - (float) $cart['discount']) * (int) $cart['quantity'];
            $couponAllocation = $totalDiscountedPrice > 0 ? ($couponDiscount * $line) / $totalDiscountedPrice : 0.0;

            $tax += (float) $this->cartService->getAppliedTaxAmount(
                product: $cart->product,
                taxConfig: $taxConfig,
                totalDiscountedPrice: $line,
                appliedDiscountedAmount: $couponAllocation,
            );

            if (($cart->product->product_type ?? 'physical') !== 'digital') {
                $deliveryFeeTax += (float) $this->cartService->getAppliedShippingTaxAmount(
                    taxConfig: $taxConfig,
                    totalShippingCost: $deliveryFee,
                    totalDiscountedPrice: $line,
                    applicableShippingAmount: $applicableShippingAmount,
                );
            }
        }

        return [max(0.0, $tax), max(0.0, $deliveryFeeTax), false];
    }

    private function ensureOrderWiseShippingSelected(?string $cartType): void
    {
        if (! config('builder.order_wise_shipping_auto_select', false)) {
            return;
        }

        foreach ($this->orderWiseGroups($cartType) as $group) {
            if ($this->cartShippingService->exists(params: ['cart_group_id' => $group['id']])) {
                continue;
            }

            $method = $group['methods']->sortBy('cost')->first();
            if ($method) {
                $this->persistCartShipping((string) $group['id'], $method);
            }
        }
    }

    public function shippingMethods(?StorefrontScope $scope, ?int $customerId): array
    {
        if (! config('builder.order_wise_shipping_auto_select', false)) {
            return ['enabled' => false, 'groups' => []];
        }

        $cartType = $this->scopeCartToVendor($scope);
        $this->ensureOrderWiseShippingSelected($cartType);

        $groups = [];
        foreach ($this->orderWiseGroups($cartType) as $group) {
            if ($group['methods']->isEmpty()) {
                continue;
            }

            $selectedId = $this->cartShippingService->findBy(params: ['cart_group_id' => $group['id']])?->shipping_method_id;

            $groups[] = [
                'id' => (string) $group['id'],
                'shop' => $group['shop'],
                'selectedId' => $selectedId ? (int) $selectedId : null,
                'methods' => $group['methods']->sortBy('cost')->values()->map(fn ($method) => [
                    'id' => (int) $method->id,
                    'title' => (string) $method->title,
                    'cost' => (float) webCurrencyConverterOnlyDigit(amount: (float) $method->cost),
                    'duration' => $method->duration ? (string) $method->duration : null,
                ])->all(),
            ];
        }

        return ['enabled' => $groups !== [], 'groups' => $groups];
    }

    private function unavailableShippingShops(?string $cartType): array
    {
        if (! config('builder.order_wise_shipping_auto_select', false)) {
            return [];
        }

        $shops = [];
        foreach ($this->orderWiseGroups($cartType) as $group) {
            if ($group['methods']->isEmpty()) {
                $shops[] = $group['shop'];
            }
        }

        return $shops;
    }

    public function selectShippingMethod(?StorefrontScope $scope, ?int $customerId, string $cartGroupId, int $shippingMethodId): array
    {
        $cartType = $this->scopeCartToVendor($scope);

        $group = collect($this->orderWiseGroups($cartType))->firstWhere('id', $cartGroupId);
        if (! $group) {
            return ['success' => false, 'error' => translate('Shipping Not Available for this Shop') ?: 'Shipping is not available for this group.'];
        }

        $method = $group['methods']->firstWhere('id', $shippingMethodId);
        if (! $method) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Selected shipping method not found.'];
        }

        $this->persistCartShipping($cartGroupId, $method);

        return ['success' => true];
    }

    /** @return array<int, array{id: mixed, shop: string, methods: Collection}> */
    private function orderWiseGroups(?string $cartType): array
    {
        $shippingMethodConfig = getWebConfig(name: 'shipping_method');

        $cartItems = $this->cartService->getList(
            dataLimit: 'all',
            filters: $this->physicalCartFilters(cartType: $cartType, cartGroupIds: $this->cartGroupIds(cartType: $cartType)),
            sortBy: CartService::SORT_OLDEST,
        );

        $groups = [];
        foreach ($cartItems->groupBy('cart_group_id') as $cartGroupId => $groupItems) {
            $first = $groupItems->first();

            if ($shippingMethodConfig === ShippingTypeService::SHIPPING_METHOD_INHOUSE || $first?->seller_is === CartService::SELLER_IS_ADMIN) {
                $shippingType = $this->shippingTypeService->resolveTypeForSeller(sellerId: ShippingTypeService::ADMIN_SELLER_ID);
                $methods = $shippingType === ShippingTypeService::TYPE_ORDER_WISE
                    ? $this->shippingMethodService->getActiveMethodsForSeller(sellerId: ShippingTypeService::ADMIN_SELLER_ID, sellerIs: ShippingMethodService::CREATOR_ADMIN)
                    : collect();
            } else {
                $shippingType = $this->shippingTypeService->resolveTypeForSeller(sellerId: $first?->seller_id);
                $methods = $shippingType === ShippingTypeService::TYPE_ORDER_WISE
                    ? $this->shippingMethodService->getActiveMethodsForSeller(sellerId: $first?->seller_id, sellerIs: ShippingMethodService::CREATOR_SELLER)
                    : collect();
            }

            if ($shippingType !== ShippingTypeService::TYPE_ORDER_WISE) {
                continue;
            }

            $groups[] = [
                'id' => $cartGroupId,
                'shop' => $this->groupShopName($first),
                'methods' => $methods,
            ];
        }

        return $groups;
    }

    private function groupShopName($cartItem): string
    {
        if (($cartItem?->seller_is ?? null) === 'admin') {
            return getWebConfig(name: 'company_name') ?: 'In-House';
        }

        return $this->shopService->findBy(params: ['seller_id' => $cartItem?->seller_id])?->name
            ?? (translate('Shop') ?: 'Shop');
    }

    private function persistCartShipping(string $cartGroupId, $method): void
    {
        $this->cartShippingService->saveForCartGroup(cartGroupId: $cartGroupId, shippingMethodId: $method->id, shippingCost: $method->cost);
    }

    private function cartHasPhysical(?string $cartType): bool
    {
        $groupIds = $this->cartGroupIds(cartType: $cartType);
        if ($groupIds === []) {
            return false;
        }

        return $this->cartService->count(filters: $this->physicalCartFilters(cartType: $cartType, cartGroupIds: $groupIds)) > 0;
    }

    private function scopeCartToVendor(?StorefrontScope $scope): string
    {
        $vendorId = $scope?->tenantId;
        $shopperId = $this->context->getShopperId();

        if (! $vendorId || $shopperId === null) {
            return 'all';
        }

        $isGuest = $this->context->shopperIsGuestFlag();

        $this->cartService->updateWhere(params: ['customer_id' => $shopperId, 'is_guest' => $isGuest], data: ['is_checked' => 0]);
        $this->cartService->updateWhere(
            params: ['customer_id' => $shopperId, 'is_guest' => $isGuest, 'seller_id' => $vendorId, 'seller_is' => CartService::SELLER_IS_SELLER],
            data: ['is_checked' => 1],
        );

        return CartService::TYPE_CHECKED;
    }

    private function paymentData(string $method, array $state): array
    {
        if (in_array($method, ['cash_on_delivery', 'cod'], true)) {
            return [
                'order_status' => 'pending',
                'payment_method' => 'cash_on_delivery',
                'payment_status' => 'unpaid',
                'bring_change_amount' => $state['bringChange'] ?? 0,
                'bring_change_amount_currency' => session('currency_code'),
            ];
        }

        if ($method === 'offline_payment') {
            $offline = (array) ($state['offlinePayment'] ?? []);
            $info = [];
            if (! empty($offline['methodId'])) {
                $info['method_id'] = $offline['methodId'];
                $info['method_name'] = $offline['methodName'] ?? '';
                foreach ((array) ($offline['fields'] ?? []) as $field => $value) {
                    $info[$field] = $value;
                }
            }

            return [
                'order_status' => 'pending',
                'payment_method' => 'offline_payment',
                'payment_status' => 'unpaid',
                'payment_note' => $offline['customerNote'] ?? null,
                'offline_payment_info' => $info,
            ];
        }

        return ['error' => $this->fail('payment', translate('This payment method is currently unavailable') ?: 'This payment method is currently unavailable.')];
    }

    private function isDigitalGateway(string $method): bool
    {
        if ((int) getWebConfig(name: 'digital_payment') !== 1) {
            return false;
        }

        foreach ($this->paymentMethods->digitalPaymentMethods() as $gateway) {
            if (strtolower((string) $gateway['key']) === $method) {
                return true;
            }
        }

        return false;
    }

    private function digitalPaymentRedirect(?StorefrontScope $scope, int $customerId, int $isGuestFlag, array $state, string $method): array
    {
        $subtotal = 0.0;
        foreach ($this->refreshedCartItems(cartType: $this->scopeCartToVendor($scope)) as $cart) {
            $subtotal += ((float) $cart['price'] - (float) $cart['discount']) * (int) $cart['quantity'];
        }

        [$couponCode, , $couponDiscount, $couponError] = $this->resolveCoupon($state, $customerId, $scope, max(0.0, $subtotal));
        if ($couponError) {
            $couponCode = null;
            $couponDiscount = 0.0;
        }

        session([
            'coupon_code' => $couponCode,
            'coupon_discount' => $couponDiscount,
            'order_note' => $state['instructions'] ?? null,
        ]);

        $request = request();
        $request->merge([
            'payment_method' => $method,
            'payment_platform' => 'web',
            'payment_request_from' => 'web',
            'payment_mode' => 'web',
            'is_guest' => $isGuestFlag,
            'guest_id' => $isGuestFlag ? $customerId : 0,
            'current_currency_code' => session('currency_code'),
            'external_redirect_link' => route('storefront.digital_payment_result'),
        ]);

        $redirect = app(PaymentController::class)->getCustomerPaymentRequest($request);

        if (! is_string($redirect) || trim($redirect) === '') {
            return $this->fail('payment', translate('This payment method is currently unavailable') ?: 'This payment method is currently unavailable.');
        }

        return [
            'success' => true,
            'orderId' => 0,
            'paymentRedirect' => $this->paymentUrlOnHostDomain($redirect),
        ];
    }

    private function paymentUrlOnHostDomain(string $url): string
    {
        $hostDomain = config('app.host_domain');
        if (empty($hostDomain)) {
            return $url;
        }

        $parts = parse_url($url) ?: [];
        if (($parts['host'] ?? null) === $hostDomain) {
            return $url;
        }

        $scheme = $parts['scheme'] ?? (request()->isSecure() ? 'https' : 'http');
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$hostDomain.$path.$query;
    }

    private function storeOpen(?Shop $shop): bool
    {
        if (! $shop) {
            return true;
        }

        return ! $this->shopService->isTemporarilyClosed(shop: $shop, businessModule: BusinessModule::RETAIL)
            && ! $this->shopService->isOnVacationNow(shop: $shop, businessModule: BusinessModule::RETAIL);
    }

    private function freeDeliveryThreshold(?Shop $shop): ?float
    {
        if (! $this->cartService->isFreeDeliveryEnabled()) {
            return null;
        }

        $isInHouse = $shop === null || $shop->author_type === UserType::ADMIN;
        $threshold = $this->cartService->getFreeDeliveryThreshold(
            isInHouse: $isInHouse,
            seller: $isInHouse ? null : $shop->seller,
        );

        return $threshold['status'] === 1 ? $threshold['amount'] : null;
    }

    private function offlineMethods(): array
    {
        if ((int) (getWebConfig(name: 'offline_payment')['status'] ?? 0) !== 1) {
            return [];
        }

        return $this->offlinePaymentMethodService
            ->getList(dataLimit: 'all', filters: ['status' => OfflinePaymentMethodService::STATUS_ACTIVE])
            ->map(fn (OfflinePaymentMethod $method) => [
                'id' => $method->id,
                'name' => $method->method_name,
                'fields' => $method->method_fields ?? [],
                'informations' => $method->method_informations ?? [],
            ])
            ->values()
            ->all();
    }

    private function gatewayMethods(): array
    {
        if ((int) getWebConfig(name: 'digital_payment') !== 1) {
            return [];
        }

        return array_map(fn (array $method) => [
            'key' => $method['key'],
            'title' => $method['label'],
            'imageUrl' => $method['image'],
        ], $this->paymentMethods->digitalPaymentMethods());
    }

    private function resolveCoupon(array $state, ?int $customerId, ?StorefrontScope $scope, float $subtotal): array
    {
        $code = trim((string) ($state['couponCode'] ?? ''));
        if ($code === '') {
            return [null, null, 0.0, null, false];
        }

        $result = $this->coupons->validate($code, $customerId, $scope, $subtotal);
        if (! ($result['ok'] ?? false)) {
            return [$code, null, 0.0, $result['error'] ?? (translate('Invalid coupon') ?: 'Invalid coupon.'), false];
        }

        return [$result['code'], $result['title'] ?? null, (float) ($result['discount'] ?? 0), null, (bool) ($result['freeDelivery'] ?? false)];
    }

    private function resolveAddressId(int $customerId, int $isGuestFlag, array $state): ?int
    {
        $addressId = $state['addressId'] ?? null;
        if ($addressId && $this->shippingAddressService->exists(params: ['id' => $addressId, 'customer_id' => $customerId, 'is_guest' => $isGuestFlag])) {
            return (int) $addressId;
        }

        if ($isGuestFlag === 1) {
            return $this->createGuestAddress($customerId, $state);
        }

        $latest = $this->shippingAddressService
            ->getList(dataLimit: 'all', filters: ['customer_id' => $customerId, 'is_guest' => 0], sortBy: ShippingAddressService::SORT_LATEST)
            ->first()?->id;

        return $latest ? (int) $latest : null;
    }

    private function createGuestAddress(int $guestId, array $state): ?int
    {
        $name = trim((string) ($state['contactName'] ?? ''));
        $phone = trim((string) ($state['contactPhone'] ?? ''));
        $email = trim((string) ($state['contactEmail'] ?? ''));
        $address = trim((string) ($state['address'] ?? ''));

        if ($name === '' || $phone === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $address === '') {
            return null;
        }

        return $this->shippingAddressService->createCheckoutAddress(columns: [
            'customer_id' => $guestId,
            'is_guest' => 1,
            'contact_person_name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address_type' => $state['addressType'] ?? 'Delivery',
            'address' => $address,
            'latitude' => $state['lat'] ?? null,
            'longitude' => $state['lng'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function fail(string $code, string $message): array
    {
        return ['success' => false, 'errors' => [['code' => $code, 'message' => $message]]];
    }

    private function money(float|int|null $amount): float
    {
        return (float) webCurrencyConverterOnlyDigit(amount: (float) ($amount ?? 0));
    }

    public function resolveDigitalPaymentReturn(array $query): array
    {
        $raw = $query['order_ids'] ?? null;
        if (! $raw) {
            return ['orderId' => null, 'phone' => null, 'orderToken' => null];
        }

        $decoded = json_decode(base64_decode(str_replace(' ', '+', (string) $raw)) ?: '[]', true);
        $orderId = is_array($decoded) ? (int) ($decoded[0] ?? 0) : 0;
        if ($orderId <= 0) {
            return ['orderId' => null, 'phone' => null, 'orderToken' => null];
        }

        if (! $this->isGatewayReturnVerified(orderId: $orderId, gatewayToken: $query['token'] ?? null)) {
            return ['orderId' => $orderId, 'phone' => null, 'orderToken' => null];
        }

        $order = $this->orderService->find(id: $orderId);
        $phone = $this->orderContactPhone(orderId: $orderId);

        return [
            'orderId' => $orderId,
            'phone' => $phone,
            'orderToken' => $order !== null && (int) $order->is_guest === 1 && $phone !== null
                ? app(GuestOrderLinkSigner::class)->sign(orderId: $orderId, phone: $phone)
                : null,
        ];
    }

    private function isGatewayReturnVerified(int $orderId, mixed $gatewayToken): bool
    {
        if (! is_string($gatewayToken) || $gatewayToken === '') {
            return false;
        }

        parse_str(str_replace('&&', '&', (string) base64_decode(str_replace(' ', '+', $gatewayToken), true)), $parts);
        $transactionReference = $parts['transaction_reference'] ?? null;

        if (! is_string($transactionReference) || $transactionReference === '') {
            return false;
        }

        $order = $this->orderService->find(id: $orderId);

        return $order !== null && hash_equals((string) $order->transaction_ref, $transactionReference);
    }

    private function orderContactPhone(int $orderId): ?string
    {
        $address = $this->orderService->find(id: $orderId)?->shipping_address_data;
        $address = is_string($address) ? json_decode($address, true) : (array) $address;

        $phone = $address['phone'] ?? $address['contact_person_number'] ?? null;

        return $phone === null ? null : (string) $phone;
    }
}
