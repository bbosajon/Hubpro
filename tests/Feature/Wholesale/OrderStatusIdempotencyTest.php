<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Events\OrderStatusEvent;
use App\Models\BusinessSetting;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderTransactionService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Enums\OrderActor;
use Modules\Wholesale\app\Enums\OrderBlocker;
use Modules\Wholesale\app\Services\OrderService;
use Modules\Wholesale\app\Services\OrderStatusService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class OrderStatusIdempotencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ADMIN_ACTOR_ID = 0;

    private const CURRENT_STOCK = 50;

    private const VARIANT = 'Blue-Small';

    private const VARIANT_STOCK = 30;

    private const LINE_QUANTITY = 4;

    private const ORDER_AMOUNT = 100;

    private const DELIVERYMAN_CHARGE = 10;

    private const REFERRAL_EARNING_RATE = 20;

    private int $nextOrderId = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        Event::fake([OrderStatusEvent::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_delivery_committed_after_the_status_read_is_not_settled_again(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller);
        $this->createDetail(order: $order, product: $this->createStockedProduct(), isStockDecreased: 1);
        $commissionGivenBefore = $this->commissionGiven(seller: $seller);
        $this->commitStatusBeforeLock(order: $order, orderColumns: [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        $result = $this->changeStatusAsAdmin(order: $order, orderStatus: OrderService::STATUS_DELIVERED);

        $this->assertNull($result['blocker']);
        $this->assertSame(OrderService::STATUS_DELIVERED, $result['order']->order_status);
        $this->assertSame(0, DB::table('order_transactions')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_status_histories')->where('order_id', $order->id)->count());
        $this->assertEqualsWithDelta($commissionGivenBefore, $this->commissionGiven(seller: $seller), 0.001);
    }

    public function test_a_cancel_committed_after_the_status_read_is_not_applied_again(): void
    {
        $product = $this->createStockedProduct();
        $order = $this->createOrder(seller: $this->approvedSeller(), attributes: ['order_status' => OrderService::STATUS_PROCESSING]);
        $detail = $this->createDetail(order: $order, product: $product, isStockDecreased: 1);

        $firstResult = $this->changeStatusAsAdmin(order: $order, orderStatus: OrderService::STATUS_CANCELED);
        $notificationsAfterFirstCancel = Event::dispatched(OrderStatusEvent::class)->count();
        DB::table('orders')->where('id', $order->id)->update(['order_status' => OrderService::STATUS_PROCESSING]);
        $this->commitStatusBeforeLock(order: $order, orderColumns: ['order_status' => OrderService::STATUS_CANCELED]);
        $secondResult = $this->changeStatusAsAdmin(order: $order, orderStatus: OrderService::STATUS_CANCELED);

        $this->assertNull($firstResult['blocker']);
        $this->assertNull($secondResult['blocker']);
        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(0, (int) $detail->refresh()->is_stock_decreased);
        $this->assertStock(product: $product, currentStock: self::CURRENT_STOCK + self::LINE_QUANTITY, variantStock: self::VARIANT_STOCK + self::LINE_QUANTITY);
        $this->assertSame(1, DB::table('order_status_histories')->where(['order_id' => $order->id, 'status' => OrderService::STATUS_CANCELED])->count());
        $this->assertGreaterThan(0, $notificationsAfterFirstCancel);
        Event::assertDispatchedTimes(OrderStatusEvent::class, $notificationsAfterFirstCancel);
    }

    public function test_delivering_again_is_refused_when_any_transaction_row_is_disbursed(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, attributes: ['order_status' => OrderService::STATUS_CANCELED]);
        $this->createDetail(order: $order, product: $this->createStockedProduct(), isStockDecreased: 0);
        $this->createTransaction(order: $order, status: OrderTransactionService::STATUS_RETURNED);
        $this->createTransaction(order: $order, status: OrderTransactionService::STATUS_DISBURSE);
        $commissionGivenBefore = $this->commissionGiven(seller: $seller);

        $result = $this->changeStatusAsAdmin(order: $order, orderStatus: OrderService::STATUS_DELIVERED);

        $this->assertSame(OrderBlocker::ALREADY_DELIVERED, $result['blocker']);
        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(2, DB::table('order_transactions')->where('order_id', $order->id)->count());
        $this->assertEqualsWithDelta($commissionGivenBefore, $this->commissionGiven(seller: $seller), 0.001);
    }

    public function test_the_status_lock_keeps_the_vendor_scope(): void
    {
        $sellers = $this->approvedSellers(count: 2);
        $order = $this->createOrder(seller: $sellers[0]);

        $this->assertSame($order->id, app(OrderService::class)->lockForActor(orderId: $order->id, sellerId: $sellers[0]->id)?->id);
        $this->assertSame($order->id, app(OrderService::class)->lockForActor(orderId: $order->id, sellerId: null)?->id);
        $this->assertNull(app(OrderService::class)->lockForActor(orderId: $order->id, sellerId: $sellers[1]->id));
    }

    public function test_redelivering_a_returned_order_does_not_credit_the_delivery_man_again(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createOrder(seller: $this->approvedSeller(), attributes: [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'delivery_man_id' => $deliveryMan->id,
            'deliveryman_charge' => self::DELIVERYMAN_CHARGE,
        ]);
        $this->createDetail(order: $order, product: $this->createStockedProduct(), isStockDecreased: 1);

        $this->deliverReturnAndRedeliver(order: $order);
        $wallet = DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryMan->id)->first();

        $this->assertEqualsWithDelta(self::DELIVERYMAN_CHARGE, (float) $wallet->current_balance, 0.001);
        $this->assertEqualsWithDelta(self::ORDER_AMOUNT, (float) $wallet->cash_in_hand, 0.001);
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', 'order:'.$order->id.':dm_earning')->count());
    }

    public function test_redelivering_the_first_order_of_a_referred_customer_without_a_referral_row_pays_the_referrer_once(): void
    {
        $this->pinReferralSettings();
        $referrer = $this->createCustomer();
        $order = $this->createOrder(seller: $this->approvedSeller(), attributes: [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'customer_id' => $this->createCustomer(referredBy: $referrer->id)->id,
        ]);
        $this->createDetail(order: $order, product: $this->createStockedProduct(), isStockDecreased: 1);

        $this->deliverReturnAndRedeliver(order: $order);

        $this->assertEqualsWithDelta(self::REFERRAL_EARNING_RATE, (float) $referrer->refresh()->wallet_balance, 0.001);
        $this->assertSame(1, DB::table('wallet_transactions')->where(['user_id' => $referrer->id, 'reference' => 'earned_by_referral'])->count());
        $this->assertSame(BusinessModule::WHOLESALE, DB::table('wallet_transactions')->where(['user_id' => $referrer->id, 'reference' => 'earned_by_referral'])->value('business_module'));
    }

    public function test_the_first_delivery_of_a_referred_customer_without_a_referral_row_pays_the_referrer(): void
    {
        $this->pinReferralSettings();
        $referrer = $this->createCustomer();
        $order = $this->createOrder(seller: $this->approvedSeller(), attributes: [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'customer_id' => $this->createCustomer(referredBy: $referrer->id)->id,
        ]);
        $this->createDetail(order: $order, product: $this->createStockedProduct(), isStockDecreased: 1);

        $this->assertNull($this->changeStatusAsAdmin(order: $order, orderStatus: OrderService::STATUS_DELIVERED)['blocker']);

        $this->assertEqualsWithDelta(self::REFERRAL_EARNING_RATE, (float) $referrer->refresh()->wallet_balance, 0.001);
    }

    private function deliverReturnAndRedeliver(Order $order): void
    {
        foreach ([OrderService::STATUS_DELIVERED, OrderService::STATUS_RETURNED, OrderService::STATUS_DELIVERED] as $orderStatus) {
            $this->assertNull($this->changeStatusAsAdmin(order: $order, orderStatus: $orderStatus)['blocker'], $orderStatus);
        }

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
    }

    private function pinReferralSettings(): void
    {
        $settings = ['ref_earning_status' => 1, 'ref_earning_exchange_rate' => self::REFERRAL_EARNING_RATE, 'wallet_status' => 1, 'loyalty_point_status' => 0];

        foreach ($settings as $type => $value) {
            BusinessSetting::query()->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        Cache::flush();
        RequestMemo::flush();
    }

    private function createCustomer(?int $referredBy = null): User
    {
        $customer = $this->customer()->replicate();
        $customer->forceFill([
            'email' => 'wholesale-redelivery-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => $referredBy,
            'loyalty_point' => 0,
            'wallet_balance' => 0,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Redelivery',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'wholesale-redelivery-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function commitStatusBeforeLock(Order $order, array $orderColumns): void
    {
        $isCommitted = false;

        Order::retrieved(function (Order $retrieved) use (&$isCommitted, $order, $orderColumns): void {
            if ($isCommitted || (int) $retrieved->id !== (int) $order->id) {
                return;
            }

            $isCommitted = true;
            DB::table('orders')->where('id', $order->id)->update($orderColumns);
        });
    }

    /** @return array{order: ?Model, blocker: ?string} */
    private function changeStatusAsAdmin(Order $order, string $orderStatus): array
    {
        return app(OrderStatusService::class)->changeStatus(
            orderId: $order->id,
            orderStatus: $orderStatus,
            actorType: OrderActor::ADMIN,
            actorId: self::ADMIN_ACTOR_ID,
            sellerId: null,
        );
    }

    private function createOrder(Seller $seller, array $attributes = []): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => BusinessModule::WHOLESALE,
            'customer_id' => $this->customer()->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'wholesale-idempotency-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'admin_commission' => 5,
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'expected_delivery_date' => null,
            'delivery_type' => null,
            'is_pause' => 0,
            'created_at' => now(),
            ...$attributes,
        ])->save();

        return $order;
    }

    private function createDetail(Order $order, Product $product, int $isStockDecreased): OrderDetail
    {
        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Idempotency fixture', 'product_type' => 'physical']),
            'qty' => self::LINE_QUANTITY,
            'price' => 25,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => self::VARIANT,
            'variation' => ['Color' => 'Blue', 'Size' => 'Small'],
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => $isStockDecreased,
        ])->save();

        return $detail;
    }

    private function createTransaction(Order $order, string $status): void
    {
        DB::table('order_transactions')->insert([
            'seller_id' => $order->seller_id,
            'order_id' => $order->id,
            'order_amount' => 95,
            'seller_amount' => 95,
            'admin_commission' => 5,
            'received_by' => 'admin',
            'status' => $status,
            'delivery_charge' => 0,
            'tax' => 0,
            'customer_id' => $order->customer_id,
            'seller_is' => 'seller',
            'delivered_by' => 'admin',
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'transaction_id' => Str::random(12),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createStockedProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::WHOLESALE,
            'product_type' => 'physical',
            'current_stock' => self::CURRENT_STOCK,
            'slug' => 'wholesale-idempotency-'.Str::lower(Str::random(12)),
            'code' => 'WSIDM'.random_int(10000, 99999),
        ])->save();

        ProductStock::query()->create(['product_id' => $product->id, 'variant' => self::VARIANT, 'sku' => 'WSIDM-'.$product->id, 'price' => 25, 'qty' => self::VARIANT_STOCK]);

        return $product;
    }

    private function assertStock(Product $product, int $currentStock, int $variantStock): void
    {
        $this->assertSame($currentStock, (int) Product::query()->withoutGlobalScopes()->whereKey($product->id)->value('current_stock'));
        $this->assertSame($variantStock, (int) ProductStock::query()->where(['product_id' => $product->id, 'variant' => self::VARIANT])->value('qty'));
    }

    private function commissionGiven(Seller $seller): float
    {
        return (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('commission_given');
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
    }

    private function approvedSeller(): Seller
    {
        return $this->approvedSellers(count: 1)[0];
    }

    /** @return array<int, Seller> */
    private function approvedSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved sellers with a vendor shop.');
        }

        return $sellers;
    }
}
