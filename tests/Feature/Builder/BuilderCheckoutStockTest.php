<?php

namespace Tests\Feature\Builder;

use App\Builder\CheckoutProvider;
use App\Builder\OrderActionsProvider;
use App\Enums\BusinessModule;
use App\Events\OrderPlacedEvent;
use App\Models\Cart;
use App\Models\Color;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\CartShippingService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShippingTypeService;
use App\Utils\CartManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Builder\app\Contracts\CheckoutProvider as CheckoutProviderContract;
use Modules\Builder\app\Contracts\OrderActionsProvider as OrderActionsProviderContract;
use Modules\Builder\app\Contracts\PaymentMethodProvider;
use Modules\Builder\app\Services\StorefrontContext;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BuilderCheckoutStockTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_SUBTOTAL = 1000;

    private const CANCEL_REASON = 'Builder cancel characterization';

    private const BROKEN_LOCK_STORE = 'builder_broken_lock';

    protected function setUp(): void
    {
        parent::setUp();

        CartManager::resetCartRequestCache();
        Event::fake([OrderPlacedEvent::class]);
    }

    protected function tearDown(): void
    {
        CartManager::resetCartRequestCache();

        parent::tearDown();
    }

    public function test_the_contracts_resolve_to_the_host_adapters(): void
    {
        $this->assertInstanceOf(CheckoutProvider::class, $this->app->make(CheckoutProviderContract::class));
        $this->assertInstanceOf(OrderActionsProvider::class, $this->app->make(OrderActionsProviderContract::class));
    }

    public function test_cash_on_delivery_places_the_order_and_decrements_the_simple_stock(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $quantity = $this->orderQuantity(product: $product);
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($result['success'] ?? false, $this->failureMessage(result: $result));
        $order = Order::query()->find($result['orderId']);

        $this->assertNotNull($order);
        $this->assertSame((int) $customer->id, (int) $order->customer_id);
        $this->assertSame(OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, $order->payment_method);
        $this->assertSame(OrderService::STATUS_PENDING, $order->order_status);
        $this->assertSame($quantity, (int) OrderDetail::query()->where(['order_id' => $order->id, 'product_id' => $product->id])->sum('qty'));
        $this->assertSame($stockBefore - $quantity, $this->currentStock(productId: $product->id));
    }

    public function test_cash_on_delivery_decrements_the_variation_stock(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        [$product, $colorCode, $variantType] = $this->variationProduct();
        $quantity = $this->orderQuantity(product: $product);
        $stockBefore = (int) $product->current_stock;
        $variationStockBefore = $this->variationStock(productId: $product->id, variantType: $variantType);

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity, colorCode: $colorCode, variantType: $variantType);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($result['success'] ?? false, $this->failureMessage(result: $result));
        $this->assertSame($quantity, (int) OrderDetail::query()->where(['order_id' => $result['orderId'], 'product_id' => $product->id, 'variant' => $variantType])->sum('qty'));
        $this->assertSame($stockBefore - $quantity, $this->currentStock(productId: $product->id));
        $this->assertSame($variationStockBefore - $quantity, $this->variationStock(productId: $product->id, variantType: $variantType));
    }

    public function test_the_placed_order_reports_the_total_of_the_placed_orders(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $latestOrderIdBefore = (int) Order::query()->max('id');

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($result['success'] ?? false, $this->failureMessage(result: $result));
        $placedOrderTotal = (float) Order::query()->where('customer_id', $customer->id)->where('id', '>', $latestOrderIdBefore)->sum('order_amount');

        $this->assertGreaterThan(0, $placedOrderTotal);
        $this->assertGreaterThan(0, (float) $result['total']);
        $this->assertSame(0, Cart::query()->where(['customer_id' => $customer->id, 'product_id' => $product->id, 'business_module' => BusinessModule::RETAIL])->count());
        $this->assertEqualsWithDelta((float) webCurrencyConverterOnlyDigit(amount: $placedOrderTotal), (float) $result['total'], 0.01);
    }

    public function test_a_failing_lock_store_refuses_the_placement_instead_of_placing_unlocked(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $ordersBefore = $this->orderCount(customer: $customer);

        Cache::extend(self::BROKEN_LOCK_STORE, fn () => Cache::repository(new class extends ArrayStore
        {
            public function lock($name, $seconds = 0, $owner = null)
            {
                throw new RuntimeException('Lock store unavailable');
            }
        }));
        config([
            'cache.stores.'.self::BROKEN_LOCK_STORE => ['driver' => self::BROKEN_LOCK_STORE],
            'cache.lock_store' => self::BROKEN_LOCK_STORE,
        ]);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertFalse($result['success'] ?? true, 'The Builder checkout placed an order without its placement lock.');
        $this->assertSame(translate('Order placement in progress'), $this->failureMessage(result: $result));
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));
    }

    public function test_a_placement_lock_timeout_reports_the_placement_in_progress(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $ordersBefore = $this->orderCount(customer: $customer);

        config(['app.multi_node' => true, 'cache.lock_store' => 'array']);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertFalse($result['success'] ?? true, 'The Builder checkout placed an order the listener refused to lock.');
        $this->assertSame(translate('Order placement in progress'), $this->failureMessage(result: $result));
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
    }

    public function test_a_node_local_lock_store_on_multi_node_refuses_the_placement_before_it_starts(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $ordersBefore = $this->orderCount(customer: $customer);
        session()->forget(['address_id', 'billing_address_id']);

        config(['app.multi_node' => true, 'cache.lock_store' => 'array']);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertFalse($result['success'] ?? true, 'The Builder checkout started a placement its lock store cannot guard across nodes.');
        $this->assertSame(translate('Order placement in progress'), $this->failureMessage(result: $result));
        $this->assertNull(session('address_id'), 'The Builder checkout prepared the placement before refusing it.');
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
    }

    public function test_a_node_local_lock_store_on_multi_node_refuses_the_digital_payment_start_without_a_payment_request(): void
    {
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $gatewayKey = $this->digitalGatewayKey();

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $paymentRequestCount = DB::table('payment_requests')->count();

        config(['app.multi_node' => true, 'cache.lock_store' => 'array']);

        $result = $this->placeThroughBuilder(customer: $customer, state: ['paymentMethod' => $gatewayKey]);

        $this->assertFalse($result['success'] ?? true, 'The Builder checkout started a digital payment its lock store cannot guard across nodes.');
        $this->assertSame(translate('Order placement in progress'), $this->failureMessage(result: $result));
        $this->assertNull($result['paymentRedirect'] ?? null);
        $this->assertSame($paymentRequestCount, DB::table('payment_requests')->count());
    }

    public function test_cash_on_delivery_returns_the_shipping_address_phone_for_the_confirmation(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($result['success'] ?? false, $this->failureMessage(result: $result));
        $this->assertNotNull($result['contactPhone'] ?? null, 'The Builder COD confirmation has no contact phone.');
        $this->assertSame((string) $this->addressFor(customer: $customer)->phone, $result['contactPhone']);
    }

    public function test_sequential_stock_restores_accumulate_through_an_atomic_increment(): void
    {
        [$product, , $variantType] = $this->variationProduct();
        $quantity = 2;
        $stockBefore = $this->currentStock(productId: $product->id);
        $variationStockBefore = $this->variationStock(productId: $product->id, variantType: $variantType);
        $orderDetail = ['is_stock_decreased' => 1, 'product_id' => $product->id, 'qty' => $quantity, 'variant' => $variantType];
        $productService = $this->app->make(ProductRetailService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $firstRestore = $productService->updateStockForOrderDetail(orderDetail: $orderDetail, status: OrderService::STATUS_CANCELED);
        $secondRestore = $productService->updateStockForOrderDetail(orderDetail: $orderDetail, status: OrderService::STATUS_CANCELED);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(['is_stock_decreased' => 0, 'delivery_status' => OrderService::STATUS_CANCELED], $firstRestore);
        $this->assertSame($firstRestore, $secondRestore);
        $this->assertSame($stockBefore + 2 * $quantity, $this->currentStock(productId: $product->id));
        $this->assertSame($variationStockBefore + 2 * $quantity, $this->variationStock(productId: $product->id, variantType: $variantType));
        $this->assertCount(2, array_filter($queries, static fn (string $query): bool => str_contains($query, 'update `products` set `current_stock` = COALESCE(current_stock, 0) + '.$quantity)));
        $this->assertCount(2, array_filter($queries, static fn (string $query): bool => str_contains($query, 'from `products_retail`') && str_ends_with($query, 'for update')));
    }

    public function test_a_stock_shortfall_found_inside_the_placement_rolls_the_order_back(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $quantity = $this->orderQuantity(product: $product);
        $remainingStock = $quantity - 1;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity);
        Product::query()->whereKey($product->id)->update(['current_stock' => $remainingStock]);
        $ordersBefore = $this->orderCount(customer: $customer);

        $this->app->instance(CartService::class, new class($this->app->make(Cart::class), $this->app->make(ShippingTypeService::class), $this->app->make(CartShippingService::class)) extends CartService
        {
            public function hasEnoughStock(iterable $cartItems): bool
            {
                return true;
            }
        });

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertFalse($result['success'] ?? true, 'The Builder checkout placed an order for more units than were in stock.');
        $this->assertSame(translate('The following items in your cart are currently out of stock'), $this->failureMessage(result: $result));
        $this->assertSame($remainingStock, $this->currentStock(productId: $product->id));
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
    }

    public function test_offline_payment_places_the_order_and_decrements_the_stock(): void
    {
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $quantity = $this->orderQuantity(product: $product);
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity);

        $result = $this->placeThroughBuilder(customer: $customer, state: [
            'paymentMethod' => OrderService::PAYMENT_METHOD_OFFLINE,
            'offlinePayment' => ['customerNote' => 'Builder offline fixture'],
        ]);

        $this->assertTrue($result['success'] ?? false, $this->failureMessage(result: $result));
        $order = Order::query()->find($result['orderId']);

        $this->assertSame(OrderService::PAYMENT_METHOD_OFFLINE, $order->payment_method);
        $this->assertSame(OrderService::PAYMENT_STATUS_UNPAID, $order->payment_status);
        $this->assertSame($stockBefore - $quantity, $this->currentStock(productId: $product->id));
    }

    public function test_a_quantity_beyond_the_simple_stock_never_drives_the_stock_below_zero(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $quantity = $this->orderQuantity(product: $product);
        $remainingStock = $quantity - 1;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity);
        Product::query()->whereKey($product->id)->update(['current_stock' => $remainingStock]);
        $ordersBefore = $this->orderCount(customer: $customer);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertGreaterThanOrEqual(0, $this->currentStock(productId: $product->id), 'The Builder checkout drove the product stock below zero.');
        $this->assertFalse($result['success'] ?? false, 'The Builder checkout placed an order for more units than were in stock.');
        $this->assertSame($remainingStock, $this->currentStock(productId: $product->id));
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
    }

    public function test_a_quantity_beyond_the_variation_stock_never_drives_the_variation_below_zero(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        [$product, $colorCode, $variantType] = $this->variationProduct();
        $quantity = $this->orderQuantity(product: $product);
        $remainingVariationStock = $quantity - 1;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity, colorCode: $colorCode, variantType: $variantType);
        $this->setVariationStock(productId: $product->id, variantType: $variantType, quantity: $remainingVariationStock);
        $stockBefore = $this->currentStock(productId: $product->id);
        $ordersBefore = $this->orderCount(customer: $customer);

        $result = $this->placeThroughBuilder(customer: $customer);

        $this->assertGreaterThanOrEqual(0, $this->variationStock(productId: $product->id, variantType: $variantType), 'The Builder checkout drove the variation stock below zero.');
        $this->assertFalse($result['success'] ?? false, 'The Builder checkout placed an order for more units than the variation had in stock.');
        $this->assertSame($remainingVariationStock, $this->variationStock(productId: $product->id, variantType: $variantType));
        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));
        $this->assertSame($ordersBefore, $this->orderCount(customer: $customer));
    }

    public function test_cancel_restores_the_simple_stock_exactly_once(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $placed = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($placed['success'] ?? false, $this->failureMessage(result: $placed));

        $orderActions = $this->app->make(OrderActionsProviderContract::class);
        $firstCancel = $orderActions->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertTrue($firstCancel['success'] ?? false, (string) ($firstCancel['error'] ?? 'cancel failed'));
        $this->assertSame(OrderService::STATUS_CANCELED, Order::query()->whereKey($placed['orderId'])->value('order_status'));
        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));

        $secondCancel = $orderActions->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertFalse($secondCancel['success'] ?? false, 'A cancelled order was cancelled a second time.');
        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));
    }

    public function test_cancel_restores_the_variation_stock_exactly_once(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        [$product, $colorCode, $variantType] = $this->variationProduct();
        $stockBefore = (int) $product->current_stock;
        $variationStockBefore = $this->variationStock(productId: $product->id, variantType: $variantType);

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product), colorCode: $colorCode, variantType: $variantType);
        $placed = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($placed['success'] ?? false, $this->failureMessage(result: $placed));

        $orderActions = $this->app->make(OrderActionsProviderContract::class);
        $orderActions->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);
        $orderActions->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));
        $this->assertSame($variationStockBefore, $this->variationStock(productId: $product->id, variantType: $variantType));
    }

    public function test_a_cancel_working_from_a_stale_pending_read_changes_nothing(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $placed = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($placed['success'] ?? false, $this->failureMessage(result: $placed));
        $stalePendingOrder = Order::query()->find($placed['orderId']);

        $firstCancel = $this->app->make(OrderActionsProviderContract::class)
            ->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertTrue($firstCancel['success'] ?? false, (string) ($firstCancel['error'] ?? 'cancel failed'));

        $staleOrderService = new class($this->app->make(Order::class)) extends OrderService
        {
            public ?Model $staleOrder = null;

            public function findForStorefrontOwner(int|string $id, ?int $customerId, ?string $guestPhone, ?int $sellerId = null, array $relations = []): ?Model
            {
                return $this->staleOrder;
            }
        };
        $staleOrderService->staleOrder = $stalePendingOrder;
        $this->app->instance(OrderService::class, $staleOrderService);

        $secondCancel = $this->app->make(OrderActionsProvider::class)
            ->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertFalse($secondCancel['success'] ?? true, 'A cancel acting on a stale pending read cancelled the order again.');
        $this->assertSame($stockBefore, $this->currentStock(productId: $product->id));
        $this->assertSame(1, OrderStatusHistory::query()->where(['order_id' => $placed['orderId'], 'status' => OrderService::STATUS_CANCELED])->count());
    }

    public function test_a_cancel_failing_at_the_status_update_leaves_the_stock_and_status_unchanged(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();
        $quantity = $this->orderQuantity(product: $product);
        $stockBefore = (int) $product->current_stock;

        $this->seedCart(customer: $customer, product: $product, quantity: $quantity);
        $placed = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($placed['success'] ?? false, $this->failureMessage(result: $placed));

        $this->app->instance(OrderService::class, new class($this->app->make(Order::class)) extends OrderService
        {
            public function update(mixed $id, array $data): ?Model
            {
                throw new RuntimeException('Order status update failed');
            }
        });

        $cancel = $this->app->make(OrderActionsProvider::class)
            ->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertFalse($cancel['success'] ?? true, 'A cancel whose status update failed reported success.');
        $this->assertSame(translate('Could not cancel the order'), (string) ($cancel['error'] ?? ''));
        $this->assertSame(OrderService::STATUS_PENDING, Order::query()->whereKey($placed['orderId'])->value('order_status'));
        $this->assertSame($stockBefore - $quantity, $this->currentStock(productId: $product->id));
        $this->assertSame(1, (int) OrderDetail::query()->where('order_id', $placed['orderId'])->min('is_stock_decreased'));
        $this->assertSame(0, OrderStatusHistory::query()->where(['order_id' => $placed['orderId'], 'status' => OrderService::STATUS_CANCELED])->count());
    }

    public function test_cancel_records_one_canceled_status_history_row_with_the_customer_as_actor(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $product = $this->simpleProduct();

        $this->seedCart(customer: $customer, product: $product, quantity: $this->orderQuantity(product: $product));
        $placed = $this->placeThroughBuilder(customer: $customer);

        $this->assertTrue($placed['success'] ?? false, $this->failureMessage(result: $placed));

        $cancel = $this->app->make(OrderActionsProviderContract::class)
            ->cancel(scope: null, orderId: $placed['orderId'], customerId: (int) $customer->id, guestPhone: null, reason: self::CANCEL_REASON);

        $this->assertTrue($cancel['success'] ?? false, (string) ($cancel['error'] ?? 'cancel failed'));

        $canceledHistories = OrderStatusHistory::query()
            ->where(['order_id' => $placed['orderId'], 'status' => OrderService::STATUS_CANCELED])
            ->get();

        $this->assertCount(1, $canceledHistories);
        $this->assertSame((int) $customer->id, (int) $canceledHistories->first()->user_id);
        $this->assertSame(OrderStatusHistoryService::USER_TYPE_CUSTOMER, $canceledHistories->first()->user_type);
    }

    private function placeThroughBuilder(User $customer, array $state = []): array
    {
        $address = $this->addressFor(customer: $customer);

        $this->actingAs($customer, 'customer');
        $this->app->make(StorefrontContext::class)->setShopper(userId: (int) $customer->id, guestId: null);

        return $this->app->make(CheckoutProviderContract::class)->placeOrder(
            scope: null,
            customerId: (int) $customer->id,
            state: [...['paymentMethod' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY], ...$state, 'addressId' => $address->id],
        );
    }

    private function failureMessage(array $result): string
    {
        return (string) ($result['errors'][0]['message'] ?? $result['message'] ?? 'placeOrder failed');
    }

    private function seedCart(User $customer, Model $product, int $quantity, ?string $colorCode = null, ?string $variantType = null): void
    {
        $payload = ['id' => $product->id, 'quantity' => $quantity];

        if ($colorCode !== null) {
            $payload['color'] = $colorCode;
        }

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.add'), $payload)
            ->assertOk();

        $cart = Cart::query()
            ->where(['customer_id' => $customer->id, 'product_id' => $product->id, 'business_module' => BusinessModule::RETAIL])
            ->first();

        if ($cart === null || (int) $cart->quantity !== $quantity || ($variantType !== null && $cart->variant !== $variantType)) {
            $this->markTestSkipped('The retail product could not be added to the cart on this fixture.');
        }

        $this->selectShippingMethod(customer: $customer, product: $product, cartGroupId: (string) $cart->cart_group_id);

        CartManager::resetCartRequestCache();
    }

    private function selectShippingMethod(User $customer, Model $product, string $cartGroupId): void
    {
        $isOrderWise = ShippingType::query()
            ->where(['seller_id' => (int) $product->user_id, 'context' => BusinessModule::RETAIL])
            ->value('shipping_type') === 'order_wise';

        if (! $isOrderWise) {
            return;
        }

        $method = ShippingMethod::query()
            ->where(['creator_id' => (int) $product->user_id, 'creator_type' => 'seller', 'status' => 1, 'context' => BusinessModule::RETAIL])
            ->first();

        if ($method === null) {
            $this->markTestSkipped('The retail seller has no active order-wise shipping method on this fixture.');
        }

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertOk();
    }

    private function simpleProduct(): Model
    {
        $product = $this->physicalRetailProducts()
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->whereRaw('current_stock * unit_price >= ?', [self::ORDER_SUBTOTAL * 2])
            ->orderBy('id')
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail physical product without variations.');
        }

        return $product;
    }

    /** @return array{0: Model, 1: string, 2: string} */
    private function variationProduct(): array
    {
        $candidates = $this->physicalRetailProducts()
            ->whereNotNull('colors')
            ->where('colors', '!=', '[]')
            ->orderBy('id')
            ->get();

        foreach ($candidates as $product) {
            $quantity = $this->orderQuantity(product: $product);

            foreach ((array) json_decode((string) $product->colors, true) as $colorCode) {
                $colorName = Color::query()->where('code', $colorCode)->value('name');
                $variationStock = $colorName === null ? null : $this->variationStock(productId: $product->id, variantType: str_replace(' ', '', (string) $colorName));

                if ($variationStock !== null && $variationStock >= $quantity && (int) $product->current_stock >= $quantity) {
                    return [$product, (string) $colorCode, str_replace(' ', '', (string) $colorName)];
                }
            }
        }

        $this->markTestSkipped('Test database has no active retail colour-variation product with enough variation stock.');
    }

    private function physicalRetailProducts(): Builder
    {
        return Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->whereColumn('current_stock', '>=', 'minimum_order_qty')
            ->where('minimum_order_qty', '>', 0)
            ->where('unit_price', '>', 0);
    }

    private function orderQuantity(Model $product): int
    {
        return max(2, (int) $product->minimum_order_qty, (int) ceil(self::ORDER_SUBTOTAL / (float) $product->unit_price));
    }

    private function currentStock(int $productId): int
    {
        return (int) Product::query()->whereKey($productId)->value('current_stock');
    }

    private function variationStock(int $productId, string $variantType): ?int
    {
        foreach ($this->variations(productId: $productId) as $variation) {
            if (($variation['type'] ?? null) === $variantType) {
                return (int) $variation['qty'];
            }
        }

        return null;
    }

    private function setVariationStock(int $productId, string $variantType, int $quantity): void
    {
        $variations = array_map(
            static fn (array $variation): array => ($variation['type'] ?? null) === $variantType ? [...$variation, 'qty' => $quantity] : $variation,
            $this->variations(productId: $productId),
        );

        DB::table('products_retail')->where('product_id', $productId)->update(['variation' => json_encode($variations)]);
    }

    /** @return array<int, array<string, mixed>> */
    private function variations(int $productId): array
    {
        $variations = json_decode((string) DB::table('products_retail')->where('product_id', $productId)->value('variation'), true);

        return is_array($variations) ? $variations : [];
    }

    private function orderCount(User $customer): int
    {
        return Order::query()->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])->count();
    }

    private function customer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer.');
        }

        Cart::query()->where('customer_id', $customer->id)->delete();

        if (blank($customer->phone)) {
            $customer->forceFill(['phone' => '01700000000'])->save();
        }

        return $customer;
    }

    private function addressFor(User $customer): ShippingAddress
    {
        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }

        return ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Builder stock fixture'],
            [
                'address_type' => 'home',
                'address' => 'Builder road 2',
                'city' => 'Dhaka',
                'zip' => '1200',
                'phone' => '01700000000',
                'country' => 'Bangladesh',
                'latitude' => '23.8',
                'longitude' => '90.4',
                'is_billing' => 0,
            ],
        );
    }

    private function digitalGatewayKey(): string
    {
        $gateways = $this->app->make(PaymentMethodProvider::class)->digitalPaymentMethods();

        if ((int) getWebConfig(name: 'digital_payment') !== 1 || $gateways === []) {
            $this->markTestSkipped('Test database has no active digital payment gateway.');
        }

        return strtolower((string) $gateways[0]['key']);
    }

    private function requireCashOnDelivery(): void
    {
        $setting = getWebConfig(name: 'cash_on_delivery');

        if (! (is_array($setting) ? (int) ($setting['status'] ?? 0) === 1 : (bool) $setting)) {
            $this->markTestSkipped('Test database has cash_on_delivery turned off.');
        }
    }
}
