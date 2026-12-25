<?php

namespace App\Http\Controllers\Vendor\POS;

use App\Enums\BusinessModule;
use App\Events\DigitalProductDownloadEvent;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\Shared\Pos\HoldOrder\CancelRequest;
use App\Http\Requests\Vendor\Pos\Order\PlaceRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\DigitalProductVariationService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\Pos\PosCartService;
use App\Services\New\Pos\PosHoldOrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\Promotion\PromotionAttributionResolver;
use App\Services\New\StorageService;
use App\Services\New\VendorService;
use App\Services\OrderDetailsService;
use App\Utils\CartManager;
use App\Utils\OrderManager;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Traits\VatTaxManagement;
use Throwable;

class POSOrderController extends PosBaseController
{
    use VatTaxManagement;

    public function __construct(
        ProductRetailService $retailProductService,
        CustomerService $customerService,
        PosHoldOrderService $posHoldOrderService,
        private readonly OrderDetailService $orderDetailService,
        private readonly VendorService $vendorService,
        private readonly DigitalProductVariationService $digitalProductVariationService,
        private readonly StorageService $storageService,
        private readonly OrderDetailsService $orderDetailsService,
        private readonly OrderService $orderService,
        private readonly PromotionAttributionResolver $promotionAttributionResolver,
        private readonly BusinessSettingService $businessSettingService,
    ) {
        parent::__construct(retailProductService: $retailProductService, customerService: $customerService, posHoldOrderService: $posHoldOrderService);
    }

    public function index(?Request $request, ?string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        return $this->getOrderDetails(id: $type);
    }

    public function getOrderDetails(string $id): View|RedirectResponse
    {
        $vendorId = $this->getVendorId();
        if (! $this->vendorService->isPosEnabled(vendorId: $vendorId)) {
            ToastMagic::warning(translate('Access denied!!'));

            return redirect()->back();
        }
        $order = $this->orderService->findForSeller(id: $id, sellerId: $vendorId, relations: ['details', 'shipping', 'seller']);
        abort_if($order === null, 404);

        $previousOrder = $this->orderService->getList(
            dataLimit: 1,
            filters: [
                'seller_id' => $vendorId,
                'seller_is' => OrderService::SELLER_IS_SELLER,
                OrderService::FILTER_ID_BEFORE => $id,
            ],
            sortBy: OrderService::SORT_NEWEST,
        )->first();
        $nextOrder = $this->orderService->getList(
            dataLimit: 1,
            filters: [
                'seller_id' => $vendorId,
                'seller_is' => OrderService::SELLER_IS_SELLER,
                OrderService::FILTER_ID_AFTER => $id,
            ],
            sortBy: OrderService::SORT_OLDEST,
        )->first();
        $totalDelivered = $this->orderService->count(filters: [
            'seller_is' => $order['seller_is'],
            'seller_id' => $order['seller_id'],
            'order_status' => OrderService::STATUS_DELIVERED,
        ]);
        $orderCount = $this->orderService->count(filters: ['customer_id' => $order['customer_id']]);

        return view('vendor-views.pos.order.order-details', compact('order', 'previousOrder', 'nextOrder', 'totalDelivered', 'orderCount'));
    }

    public function placeOrder(PlaceRequest $request): JsonResponse
    {
        $vendorId = $this->getVendorId();
        if (! $this->vendorService->isPosEnabled(vendorId: $vendorId)) {
            return $this->orderPlacementFailure(message: translate('Access denied!!'));
        }

        $cartId = $this->posHoldOrderService->findCurrentCartId();
        $cart = $this->posHoldOrderService->getCart(cartId: $cartId);

        if ($this->posHoldOrderService->getUniqueCartLines(cart: $cart)->isEmpty()) {
            return $this->orderPlacementFailure(message: translate('Cart empty warning'));
        }

        $userId = $this->posHoldOrderService->getCurrentCustomerId();
        $hasDigitalProduct = $this->posHoldOrderService->hasDigitalProduct(cartId: $cartId);
        if ($userId == PosCartService::WALK_IN_CUSTOMER_ID && $hasDigitalProduct) {
            return response()->json(['checkProductTypeForWalkingCustomer' => true, 'message' => translate('To order a digital product, kindly fill up the customer form')]);
        }

        $products = $this->getCartProducts(cartIds: [$cartId]);
        $paymentType = (string) $request['type'];
        $cartSummary = $this->getCartSummary(cartId: $cartId, products: $products);
        $payableAmount = $cartSummary['payableAmount'];
        $paidAmount = $paymentType == PosCartService::PAYMENT_TYPE_CASH ? (float) ($request['paid_amount'] ?? 0) : $payableAmount;

        $rejection = $this->posHoldOrderService->getOrderPlacementRejection(
            payableAmount: $payableAmount,
            postedAmount: (float) $request['amount'],
            paymentType: $paymentType,
            paidAmount: $paidAmount,
            customerId: $userId,
            isWalletEnabled: $this->isWalletEnabled(),
        );
        if ($rejection !== null) {
            return $this->orderPlacementFailure(
                message: $this->getOrderPlacementRejectionMessage(rejection: $rejection),
                cartView: $rejection === PosCartService::PLACEMENT_REJECTED_CART_CHANGED ? $this->renderCartView(cartId: $cartId, cartItems: $cartSummary) : null,
            );
        }

        $cartLines = $this->posHoldOrderService->getCustomerCartLines(cart: $cart, customerId: $userId);
        $orderLines = $this->getOrderLines(cartId: $cartId, cart: $cart, cartLines: $cartLines, products: $products, userId: $userId);
        $this->posHoldOrderService->detachCart(cartId: $cartId);

        $stockShortage = null;
        try {
            $orderId = DB::transaction(function () use ($cart, $orderLines, $payableAmount, $cartSummary, $paidAmount, $paymentType, $userId, $vendorId, &$stockShortage): int {
                $orderId = $this->orderService->createPosOrder(
                    cart: $cart,
                    amount: $payableAmount,
                    totalTaxAmount: $cartSummary['totalTax'],
                    paidAmount: $paidAmount,
                    paymentType: $paymentType,
                    addedBy: 'seller',
                    userId: $userId,
                    sellerId: $vendorId,
                );

                foreach ($orderLines as $orderLine) {
                    if (! $this->retailProductService->deductPosStockIfAvailable(product: $orderLine['product'], variant: $orderLine['item']['variant'], quantity: $orderLine['item']['quantity'])) {
                        $stockShortage = $orderLine;
                        throw new InsufficientStockException;
                    }
                    $this->createOrderLine(orderId: $orderId, orderLine: $orderLine);
                }

                return $orderId;
            }, attempts: 2);
        } catch (InsufficientStockException) {
            $this->posHoldOrderService->restoreCart(cartId: $cartId, cart: $cart);

            return $this->orderPlacementFailure(message: translate('Only :count left of :product', [
                'count' => $this->retailProductService->getPosAvailableStock(productId: (int) $stockShortage['product']['id'], variant: $stockShortage['item']['variant']),
                'product' => $stockShortage['product']['name'],
            ]));
        } catch (Throwable $exception) {
            $this->posHoldOrderService->restoreCart(cartId: $cartId, cart: $cart);

            throw $exception;
        }

        if ($hasDigitalProduct) {
            $this->sendDigitalProductDownloadMail(orderId: $orderId);
        }

        $this->posHoldOrderService->rememberLastOrder(orderId: $orderId);
        $this->posHoldOrderService->openNewWalkInCart();
        ToastMagic::success(translate('Order placed successfully'));

        return response()->json();
    }

    private function orderPlacementFailure(string $message, ?string $cartView = null): JsonResponse
    {
        return response()->json(array_filter(['status' => 'error', 'message' => $message, 'view' => $cartView], static fn (?string $value): bool => $value !== null));
    }

    private function renderCartView(string $cartId, array $cartItems): string
    {
        return view('vendor-views.pos.partials._cart', compact('cartId', 'cartItems'))->render();
    }

    private function getOrderPlacementRejectionMessage(string $rejection): string
    {
        return match ($rejection) {
            PosCartService::PLACEMENT_REJECTED_CART_CHANGED => translate('The cart changed. Review the total and place the order again.'),
            PosCartService::PLACEMENT_REJECTED_ZERO_AMOUNT => translate('Order amount cannot be zero. Please enter a valid amount.'),
            PosCartService::PLACEMENT_REJECTED_WALLET_WITHOUT_CUSTOMER => translate('Select a customer to pay by wallet'),
            PosCartService::PLACEMENT_REJECTED_PAID_AMOUNT_SHORT => translate('Paid amount is less than total amount'),
            PosCartService::PLACEMENT_REJECTED_WALLET_DISABLED => translate('Wallet payment is turned off'),
            PosCartService::PLACEMENT_REJECTED_WALLET_BALANCE_SHORT => translate('Insufficient wallet balance'),
            PosCartService::PLACEMENT_REJECTED_WALLET_DEBIT_FAILED => translate('The wallet payment could not be completed. Please try again.'),
        };
    }

    private function isWalletEnabled(): bool
    {
        return (int) $this->businessSettingService->getValueByType(type: BusinessSettingService::WALLET_STATUS, default: 0) === 1;
    }

    private function getOrderLines(string $cartId, mixed $cart, SupportCollection $cartLines, SupportCollection $products, int $userId): array
    {
        $totalDiscountedPrice = $this->posHoldOrderService->getCartDiscountedTotal(cart: $cart, products: $products, customerId: $userId);

        $orderLines = [];
        foreach ($cartLines as $item) {
            $product = $products->firstWhere('id', $item['id']);
            if (! $product) {
                continue;
            }

            $orderLines[] = [
                'item' => $item,
                'product' => $product,
                'price' => $this->prepareDigitalProductForOrder(product: $product, item: $item),
                'appliedTaxAmount' => $this->posHoldOrderService->calculateLineSubtotal(
                    product: $product,
                    cartItem: $item,
                    totalDiscountedPrice: $totalDiscountedPrice,
                    cartId: $cartId,
                )['appliedTaxAmount'],
            ];
        }

        return $orderLines;
    }

    private function prepareDigitalProductForOrder(object $product, array $item): float
    {
        $price = $item['price'];

        $digitalProductVariation = $this->digitalProductVariationService->findBy(params: ['product_id' => $item['id'], 'variant_key' => $item['variant']], relations: ['storage']);
        if ($product['product_type'] == PosCartService::PRODUCT_TYPE_DIGITAL && $digitalProductVariation) {
            $price = $digitalProductVariation['price'];

            if ($product->retailDetail?->digital_product_type == 'ready_product') {
                $getStoragePath = $this->storageService->findBy(params: [
                    'data_id' => $digitalProductVariation['id'],
                    'data_type' => "App\Models\DigitalProductVariation",
                ]);
                $product['digital_file_ready'] = $digitalProductVariation['file'];
                $product['storage_path'] = $getStoragePath ? $getStoragePath['value'] : 'public';
            }
        } elseif ($product->retailDetail?->digital_product_type == 'ready_product' && ! empty($product->retailDetail?->digital_file_ready)) {
            $product['storage_path'] = $product->retailDetail?->digital_file_ready_storage_type ?? 'public';
        }

        return (float) $price;
    }

    private function createOrderLine(int $orderId, array $orderLine): void
    {
        $item = $orderLine['item'];
        $product = $orderLine['product'];
        $appliedTaxAmount = $orderLine['appliedTaxAmount'];

        $this->orderDetailService->create(data: $this->orderDetailsService->getPOSOrderDetailsData(
            orderId: $orderId, item: $item,
            product: $product, price: $orderLine['price'], tax: $appliedTaxAmount
        ) + $this->promotionAttributionResolver->attributionForLine(productId: (int) $item['id'], product: $product, unitPrice: (float) $orderLine['price'], businessModule: BusinessModule::RETAIL, discountPerUnit: (float) $item['discount']));

        $taxConfig = self::getTaxSystemType();
        $appliedTaxIds = CartManager::getAppliedTaxIds(product: $product, taxConfig: $taxConfig);
        $appliedTaxRate = collect($appliedTaxIds)->sum('tax_rate');
        $finalAmount = ($item['price'] - $item['discount']) * $item['quantity'];

        foreach ($appliedTaxIds as $taxItem) {
            OrderManager::getAddOrderTaxDetails(
                systemTaxVat: $taxConfig['SystemTaxVat'],
                taxRate: $taxItem,
                orderId: $orderId,
                data: [
                    'tax_amount' => ($appliedTaxAmount > 0 && $appliedTaxRate > 0) ? ($appliedTaxAmount * $taxItem['tax_rate']) / $appliedTaxRate : 0,
                    'before_tax_amount' => $finalAmount,
                    'after_tax_amount' => $finalAmount + $appliedTaxAmount,
                    'quantity' => $item['quantity'],
                    'seller_id' => $product['user_id'],
                    'seller_type' => $product['added_by'],
                ]
            );
        }
    }

    private function sendDigitalProductDownloadMail(int $orderId): void
    {
        $order = $this->orderService->findBy(params: ['id' => $orderId], relations: ['details.productAllStatus']);
        $data = [
            'userName' => $order?->customer?->f_name ?? '',
            'userType' => 'customer',
            'templateName' => 'digital-product-download',
            'order' => $order,
            'subject' => translate('Download Digital Product'),
            'title' => translate('Congratulations').'!',
            'emailId' => $order->customer['email'],
        ];
        event(new DigitalProductDownloadEvent(email: $order->customer['email'], data: $data));
    }

    public function cancelOrder(CancelRequest $request): JsonResponse
    {
        $this->posHoldOrderService->cancelHeldCart(cartId: $request['cart_id']);
        $totalHoldOrders = $this->posHoldOrderService->getTotalHoldOrders();
        $cartItems = $this->getHoldOrderList();

        return response()->json([
            'message' => translate('Held order cancelled'),
            'status' => 'success',
            'totalHoldOrders' => $totalHoldOrders,
            'view' => view('vendor-views.pos.partials._view-hold-orders', compact('totalHoldOrders', 'cartItems'))->render(),
        ]);
    }

    public function getAllHoldOrdersView(Request $request): JsonResponse
    {
        $totalHoldOrders = $this->posHoldOrderService->getTotalHoldOrders();
        $cartItems = $this->getHoldOrderList();
        if (! empty($request['customer'])) {
            $searchValue = strtolower($request['customer']);
            $cartItems = collect($cartItems)->filter(fn ($item) => str_contains(strtolower($item['customerName']), $searchValue))->all();
        }

        return response()->json([
            'flag' => 'inactive',
            'totalHoldOrders' => $totalHoldOrders,
            'view' => view('vendor-views.pos.partials._view-hold-orders', compact('totalHoldOrders', 'cartItems'))->render(),
        ]);
    }
}
