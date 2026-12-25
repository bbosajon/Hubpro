<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Enums\OrderActor;
use App\Events\OrderSettlementRequestedEvent;
use App\Events\OrderStatusEvent;
use App\Models\Admin;
use App\Models\BusinessSetting;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusService;
use App\Utils\RequestMemo;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class OrderRedeliveryIdempotencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ORDER_AMOUNT = 100;

    private const ADMIN_COMMISSION = 5;

    private const DELIVERYMAN_CHARGE = 10;

    private const REFERRAL_EARNING_RATE = 20;

    private const STARTING_STOCK = 10;

    private ?Seller $seller = null;

    private ?DeliveryMan $deliveryMan = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $settings = [
            'ref_earning_status' => 1,
            'ref_earning_exchange_rate' => self::REFERRAL_EARNING_RATE,
            'wallet_status' => 1,
            'loyalty_point_status' => 0,
            'order_verification' => 0,
        ];

        foreach ($settings as $type => $value) {
            BusinessSetting::query()->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        Cache::flush();
        RequestMemo::flush();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_admin_delivered_click_after_redelivery_does_not_settle_the_vendor_again(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer());
        $commissionBefore = $this->sellerCommission();

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_RETURNED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $commissionAfterRedelivery = $this->sellerCommission();

        $response = $this->actingAs($this->admin(), 'admin')->postJson(route('admin.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED]);

        $response->assertOk()->assertJson(['status' => 0]);
        $this->assertEqualsWithDelta((float) self::ADMIN_COMMISSION, $commissionAfterRedelivery - $commissionBefore, 0.001);
        $this->assertEqualsWithDelta($commissionAfterRedelivery, $this->sellerCommission(), 0.001);
        $this->assertSame(1, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count());
    }

    public function test_a_repeated_settlement_request_for_one_delivered_order_settles_it_once(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer(), orderStatus: OrderService::STATUS_DELIVERED, paymentStatus: OrderService::PAYMENT_STATUS_PAID);
        $commissionBefore = $this->sellerCommission();
        $receivedBy = OrderActor::WALLET_RECEIVED_BY[OrderActor::ADMIN];

        event(new OrderSettlementRequestedEvent(order: $order, receivedBy: $receivedBy));
        event(new OrderSettlementRequestedEvent(order: $order, receivedBy: $receivedBy));

        $this->assertEqualsWithDelta((float) self::ADMIN_COMMISSION, $this->sellerCommission() - $commissionBefore, 0.001);
        $this->assertSame(1, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count());
    }

    public function test_redelivering_a_returned_order_does_not_credit_the_delivery_man_again(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer());
        $before = $this->deliveryManWallet();

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_RETURNED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $after = $this->deliveryManWallet();

        $this->assertSame(self::DELIVERYMAN_CHARGE, $after['current_balance'] - $before['current_balance']);
        $this->assertSame(self::ORDER_AMOUNT, $after['cash_in_hand'] - $before['cash_in_hand']);
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', 'order:'.$order->id.':dm_earning')->count());
    }

    public static function closedAfterDeliveryStatuses(): array
    {
        return [
            'canceled' => [OrderService::STATUS_CANCELED],
            'failed' => [OrderService::STATUS_FAILED],
            'returned' => [OrderService::STATUS_RETURNED],
        ];
    }

    #[DataProvider('closedAfterDeliveryStatuses')]
    public function test_closing_a_delivered_order_takes_back_the_vendor_settlement(string $closedStatus): void
    {
        $order = $this->createOrder(customer: $this->createCustomer());
        $commissionBefore = $this->sellerCommission();

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $this->changeStatus(order: $order, orderStatus: $closedStatus);

        $this->assertEqualsWithDelta($commissionBefore, $this->sellerCommission(), 0.001);
        $this->assertSame(0, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count());
    }

    public function test_a_delivery_man_cannot_deliver_an_order_the_admin_canceled(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer());
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_CANCELED);

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders(deliveryMan: $this->deliveryMan()))
            ->assertJsonPath('identical_code', config('response.order_status_not_changeable.identical_code'));

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(0, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count());
    }

    public function test_a_delivery_man_cannot_deliver_a_wholesale_order_the_admin_canceled(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $order = $this->createOrder(customer: $this->createCustomer());
        DB::table('orders')->where('id', $order->id)->update(['business_module' => BusinessModule::WHOLESALE, 'order_status' => OrderService::STATUS_CANCELED]);

        $this->putJson('api/v6/wholesale/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders(deliveryMan: $this->deliveryMan()))
            ->assertJsonPath('identical_code', config('response.order_status_not_changeable.identical_code'));

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(0, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count());
    }

    public function test_the_status_service_refuses_a_delivery_man_on_a_closed_order(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer());
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_RETURNED);

        $blocker = app(OrderStatusService::class)->changeStatus(order: $order->refresh(), orderStatus: OrderService::STATUS_OUT_FOR_DELIVERY, actorType: OrderActor::DELIVERY_MAN, actorId: $this->deliveryMan()->id);

        $this->assertSame(OrderService::REASON_ORDER_CLOSED, $blocker);
        $this->assertSame(OrderService::STATUS_RETURNED, $order->refresh()->order_status);
    }

    public function test_redelivering_the_first_order_of_a_referred_customer_without_a_referral_row_pays_the_referrer_once(): void
    {
        $referrer = $this->createCustomer();
        $customer = $this->createCustomer(referredBy: $referrer->id);
        $order = $this->createOrder(customer: $customer);

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_RETURNED);
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);

        $this->assertEqualsWithDelta((float) self::REFERRAL_EARNING_RATE, (float) $referrer->refresh()->wallet_balance, 0.001);
        $this->assertSame(1, DB::table('wallet_transactions')->where(['user_id' => $referrer->id, 'reference' => 'earned_by_referral'])->count());
    }

    public function test_a_referred_customer_without_a_referral_row_still_earns_the_referrer_the_bonus_on_the_first_delivery(): void
    {
        $referrer = $this->createCustomer();
        $order = $this->createOrder(customer: $this->createCustomer(referredBy: $referrer->id));

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_DELIVERED);

        $this->assertEqualsWithDelta((float) self::REFERRAL_EARNING_RATE, (float) $referrer->refresh()->wallet_balance, 0.001);
    }

    public function test_setting_the_current_status_again_writes_no_history_and_sends_no_notification(): void
    {
        $order = $this->createOrder(customer: $this->createCustomer(), orderStatus: OrderService::STATUS_CONFIRMED);

        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_PROCESSING);
        $notificationsAfterFirst = $this->queuedOrderNotificationCount();
        $this->changeStatus(order: $order, orderStatus: OrderService::STATUS_PROCESSING);

        $this->assertSame(OrderService::STATUS_PROCESSING, $order->refresh()->order_status);
        $this->assertSame(1, DB::table('order_status_histories')->where(['order_id' => $order->id, 'status' => OrderService::STATUS_PROCESSING])->count());
        $this->assertGreaterThan(0, $notificationsAfterFirst);
        $this->assertSame($notificationsAfterFirst, $this->queuedOrderNotificationCount());
    }

    private function changeStatus(Order $order, string $orderStatus): void
    {
        $blocker = app(OrderStatusService::class)->changeStatus(order: $order->refresh(), orderStatus: $orderStatus, actorType: OrderActor::ADMIN, actorId: 0);

        $this->assertNull($blocker, $orderStatus);
    }

    private function queuedOrderNotificationCount(): int
    {
        return Queue::pushed(CallQueuedListener::class)
            ->filter(fn (CallQueuedListener $job): bool => ($job->data[0] ?? null) instanceof OrderStatusEvent)
            ->count();
    }

    private function sellerCommission(): float
    {
        return (float) DB::table('seller_wallets')->where('seller_id', $this->approvedSeller()->id)->value('commission_given');
    }

    private function deliveryManWallet(): array
    {
        $wallet = DB::table('deliveryman_wallets')->where('delivery_man_id', $this->deliveryMan()->id)->first();

        return [
            'current_balance' => (int) ($wallet->current_balance ?? 0),
            'cash_in_hand' => (int) ($wallet->cash_in_hand ?? 0),
        ];
    }

    private function createOrder(User $customer, string $orderStatus = OrderService::STATUS_OUT_FOR_DELIVERY, string $paymentStatus = OrderService::PAYMENT_STATUS_UNPAID): Order
    {
        $seller = $this->approvedSeller();
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'redelivery-'.Str::lower(Str::random(16)),
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'admin_commission' => self::ADMIN_COMMISSION,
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
            'delivery_man_id' => $this->deliveryMan()->id,
            'deliveryman_charge' => self::DELIVERYMAN_CHARGE,
            'is_pause' => 0,
            'created_at' => now(),
        ])->save();

        $this->createOrderDetail(order: $order, seller: $seller);

        return $order;
    }

    private function createOrderDetail(Order $order, Seller $seller): void
    {
        $product = $this->requireFixture(Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical')->orderBy('id')->first(), 'retail physical product');

        DB::table('products')->where('id', $product->id)->update(['current_stock' => self::STARTING_STOCK]);

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode($product->toArray()),
            'qty' => 2,
            'price' => 50,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'variant' => '',
            'is_stock_decreased' => 0,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCustomer(?int $referredBy = null): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'redelivery-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => $referredBy,
            'loyalty_point' => 0,
            'wallet_balance' => 0,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function deliveryMan(): DeliveryMan
    {
        if ($this->deliveryMan === null) {
            $this->deliveryMan = new DeliveryMan;
            $this->deliveryMan->forceFill([
                'seller_id' => 0,
                'f_name' => 'Redelivery',
                'l_name' => 'Rider',
                'phone' => '01'.random_int(100000000, 999999999),
                'email' => 'redelivery-rider-'.Str::lower(Str::random(10)).'@example.test',
                'password' => bcrypt(Str::random(16)),
                'is_active' => 1,
            ])->save();
        }

        return $this->deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        $this->seller ??= $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );

        return $this->seller;
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
