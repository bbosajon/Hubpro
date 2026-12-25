<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\OrderActor;
use App\Events\OrderDeliveredEvent;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RetailOrderDeliveredCreditsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENTRY_ADMIN_WEB = 'admin web';

    private const ENTRY_VENDOR_WEB = 'vendor web';

    private const ENTRY_VENDOR_API = 'vendor api';

    private const ENTRY_DELIVERYMAN_API = 'deliveryman api';

    private const ORDER_QUANTITY = 2;

    private const STARTING_STOCK = 10;

    private const LOYALTY_REWARD = 20;

    private const ORDER_AMOUNT = 100;

    private const ADMIN_COMMISSION = 5;

    private const DELIVERYMAN_CHARGE = 10;

    private const REFERRAL_EARNING_RATE = 20;

    private ?Seller $seller = null;

    private ?DeliveryMan $deliveryMan = null;

    private ?int $productId = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $settings = [
            'ref_earning_status' => 1,
            'ref_earning_exchange_rate' => self::REFERRAL_EARNING_RATE,
            'wallet_status' => 1,
            'loyalty_point_status' => 1,
            'loyalty_point_for_each_order' => 1,
            'order_verification' => 0,
        ];

        foreach ($settings as $type => $value) {
            BusinessSetting::query()->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        Cache::flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[DataProvider('entryPoints')]
    public function test_delivery_writes_the_complete_set_of_credits(string $entryPoint): void
    {
        $run = $this->deliver(entryPoint: $entryPoint);

        $this->assertSame(OrderService::STATUS_DELIVERED, $run['order']['order_status']);
        $this->assertSame([OrderService::STATUS_DELIVERED], $run['detail']['delivery_status']);
        $this->assertTrue($run['detail']['refund_window_started']);
        $this->assertSame(self::STARTING_STOCK - self::ORDER_QUANTITY, $run['stock']['product_current_stock']);
        $this->assertSame([1], $run['stock']['is_stock_decreased']);
        $this->assertSame([['order_place', self::LOYALTY_REWARD]], $run['loyalty']['rows']);
        $this->assertSame(self::LOYALTY_REWARD, $run['loyalty']['customer_balance']);
        $this->assertSame([1], $run['loyalty']['reward_delivered']);
        $this->assertSame(self::DELIVERYMAN_CHARGE, $run['deliveryman']['balance_delta']);
        $this->assertSame(self::ORDER_AMOUNT, $run['deliveryman']['cash_in_hand_delta']);
        $this->assertCount(1, $run['history']);
        $this->assertSame(OrderService::STATUS_DELIVERED, $run['history'][0]['status']);
        $this->assertCount(1, $run['settlement']['transactions']);
        $this->assertSame('disburse', $run['settlement']['transactions'][0]['status']);
        $this->assertSame((float) self::ADMIN_COMMISSION, $run['settlement']['seller_commission_delta']);
        $this->assertContains([OrderService::STATUS_DELIVERED, OrderService::NOTIFICATION_TYPE_CUSTOMER], $run['notifications']);
        $this->assertSame(1, count(array_filter($run['notifications'], fn (array $notification): bool => $notification[1] === OrderService::NOTIFICATION_TYPE_CUSTOMER)));
    }

    #[DataProvider('entryPoints')]
    public function test_first_delivered_order_of_a_referred_customer_marks_the_customer_and_notifies_the_promoter(string $entryPoint): void
    {
        $run = $this->deliver(entryPoint: $entryPoint);

        $this->assertSame(1, $run['referral']['delivered_notify'], $entryPoint);
        $this->assertContains([OrderService::NOTIFICATION_REFERRED_CUSTOMER_ORDER_DELIVERED, OrderService::NOTIFICATION_TYPE_PROMOTER], $run['notifications'], $entryPoint);
    }

    #[DataProvider('entryPoints')]
    public function test_first_delivered_order_pays_the_referrer_once(string $entryPoint): void
    {
        $customer = $this->createCustomer(referredBy: $this->createCustomer()->id);

        $first = $this->deliver(entryPoint: $entryPoint, customer: $customer);
        $second = $this->deliver(entryPoint: $entryPoint, customer: $customer);

        $this->assertEqualsWithDelta((float) self::REFERRAL_EARNING_RATE, $first['referral']['referrer_wallet_delta'], 0.01, $entryPoint);
        $this->assertSame(0.0, $second['referral']['referrer_wallet_delta'], $entryPoint);
        $this->assertSame([], $this->promoterNotifications($second), $entryPoint);
    }

    public function test_deliveryman_entry_point_marks_the_order_paid_and_pays_the_referrer_bonus(): void
    {
        $run = $this->deliver(entryPoint: self::ENTRY_DELIVERYMAN_API);

        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $run['order']['payment_status']);
        $this->assertEqualsWithDelta((float) self::REFERRAL_EARNING_RATE, $run['referral']['referrer_wallet_delta'], 0.01);
        $this->assertSame(1, $run['referral']['delivered_notify']);
        $this->assertCount(1, $this->promoterNotifications($run));
    }

    public function test_a_delivery_man_delivers_an_unpaid_cash_on_delivery_order_with_the_status_alone_and_it_becomes_paid(): void
    {
        $customer = $this->createCustomer();
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);

        $this->assertSame(OrderService::PAYMENT_STATUS_UNPAID, $order->payment_status);
        $this->assertSame(OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, $order->payment_method);
        $this->assertSame(0, DB::table('order_edit_histories')->where('order_id', $order->id)->count());

        Queue::fake();

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $order->refresh();
        $this->assertSame(OrderService::STATUS_DELIVERED, $order->order_status);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $order->payment_status);
        $this->assertSame(0, (int) $order->is_pause);
        $this->assertSame([OrderService::PAYMENT_STATUS_PAID], DB::table('order_details')->where('order_id', $order->id)->pluck('payment_status')->all());
        $this->assertSame(0, DB::table('order_edit_histories')->where('order_id', $order->id)->count());
    }

    public function test_with_order_verification_on_a_delivery_man_cannot_deliver_an_unverified_order(): void
    {
        $this->pinOrderVerification(isEnabled: true);
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $this->approvedSeller(), deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);
        $order->forceFill(['verification_status' => 0])->save();

        Queue::fake();

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'order_status_delivery_verification_pending_403');

        $order->refresh();
        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $order->order_status);
        $this->assertSame(OrderService::PAYMENT_STATUS_UNPAID, $order->payment_status);
        $this->assertSame(0, DB::table('order_status_histories')->where(['order_id' => $order->id, 'status' => OrderService::STATUS_DELIVERED])->count());
    }

    public function test_with_order_verification_on_a_delivery_man_delivers_a_verified_order(): void
    {
        $this->pinOrderVerification(isEnabled: true);
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $this->approvedSeller(), deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);
        $order->forceFill(['verification_status' => 1])->save();

        Queue::fake();

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
    }

    public function test_with_order_verification_off_a_delivery_man_delivers_an_unverified_order(): void
    {
        $this->pinOrderVerification(isEnabled: false);
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $this->approvedSeller(), deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);
        $order->forceFill(['verification_status' => 0])->save();

        Queue::fake();

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
    }

    public function test_order_verification_does_not_block_the_admin_panel(): void
    {
        $this->pinOrderVerification(isEnabled: true);
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $this->approvedSeller(), deliveryMan: $this->deliveryMan(), startingStock: self::STARTING_STOCK, isStockDecreased: 0);
        $order->forceFill(['verification_status' => 0])->save();

        Queue::fake();

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED])
            ->assertOk();

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
    }

    #[DataProvider('entryPoints')]
    public function test_delivery_with_insufficient_stock_is_refused_and_rolls_every_write_back(string $entryPoint): void
    {
        $attempt = $this->attemptDelivery(entryPoint: $entryPoint, startingStock: 1);
        $run = $attempt['run'];

        $this->assertDeliveryRefused(entryPoint: $entryPoint, response: $attempt['response']);
        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $run['order']['order_status'], $entryPoint);
        $this->assertSame(OrderService::PAYMENT_STATUS_UNPAID, $run['order']['payment_status'], $entryPoint);
        $this->assertSame(1, $run['order']['is_pause'], $entryPoint);
        $this->assertSame(1, $run['stock']['product_current_stock'], $entryPoint);
        $this->assertSame([0], $run['stock']['is_stock_decreased'], $entryPoint);
        $this->assertSame(['pending'], $run['detail']['delivery_status'], $entryPoint);
        $this->assertFalse($run['detail']['refund_window_started'], $entryPoint);
        $this->assertSame([], $run['history'], $entryPoint);
        $this->assertSame([], $run['settlement']['transactions'], $entryPoint);
        $this->assertSame(0.0, $run['settlement']['seller_commission_delta'], $entryPoint);
        $this->assertSame(0, $run['deliveryman']['balance_delta'], $entryPoint);
        $this->assertSame(0, $run['deliveryman']['cash_in_hand_delta'], $entryPoint);
        $this->assertSame([], $run['loyalty']['rows'], $entryPoint);
        $this->assertSame(0, $run['loyalty']['customer_balance'], $entryPoint);
        $this->assertSame([0], $run['loyalty']['reward_delivered'], $entryPoint);
        $this->assertSame(0.0, $run['referral']['referrer_wallet_delta'], $entryPoint);
        $this->assertSame(0, $run['referral']['delivered_notify'], $entryPoint);
        $this->assertSame([], $run['notifications'], $entryPoint);
    }

    public function test_a_courier_reported_delivery_completes_despite_short_stock_and_clamps_stock_at_zero(): void
    {
        $customer = $this->createCustomer(referredBy: $this->createCustomer()->id);
        $seller = $this->approvedSeller();
        $order = $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $this->deliveryMan(), startingStock: 1, isStockDecreased: 0);

        $blocker = app(OrderStatusService::class)->changeStatus(
            order: $order,
            orderStatus: OrderService::STATUS_DELIVERED,
            actorType: OrderActor::ADMIN,
            actorId: 0,
            allowStockShortage: true,
        );

        $this->assertNull($blocker);
        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
        $this->assertSame(0, (int) DB::table('products')->where('id', $this->productId)->value('current_stock'));
        $this->assertSame([1], DB::table('order_details')->where('order_id', $order->id)->pluck('is_stock_decreased')->map(fn ($flag): int => (int) $flag)->all());
    }

    #[DataProvider('entryPoints')]
    public function test_delivering_the_same_order_twice_credits_it_once(string $entryPoint): void
    {
        $customer = $this->createCustomer(referredBy: $this->createCustomer()->id);
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);

        Queue::fake();
        $this->sendDeliveredRequest(entryPoint: $entryPoint, order: $order, seller: $seller, deliveryMan: $deliveryMan)->assertOk();
        $afterFirst = $this->balances(customer: $customer, deliveryMan: $deliveryMan, seller: $seller);

        Queue::fake();
        $second = $this->sendDeliveredRequest(entryPoint: $entryPoint, order: $order, seller: $seller, deliveryMan: $deliveryMan);
        $run = $this->recordRows(order: $order->refresh(), customer: $customer, deliveryMan: $deliveryMan, seller: $seller, before: $afterFirst);

        $this->assertDeliveryRefused(entryPoint: $entryPoint, response: $second);
        $this->assertSame(OrderService::STATUS_DELIVERED, $run['order']['order_status'], $entryPoint);
        $this->assertSame(self::STARTING_STOCK - self::ORDER_QUANTITY, $run['stock']['product_current_stock'], $entryPoint);
        $this->assertSame([['order_place', self::LOYALTY_REWARD]], $run['loyalty']['rows'], $entryPoint);
        $this->assertSame(0, $run['loyalty']['customer_balance'], $entryPoint);
        $this->assertSame(0.0, $run['referral']['referrer_wallet_delta'], $entryPoint);
        $this->assertSame(0, $run['deliveryman']['balance_delta'], $entryPoint);
        $this->assertSame(0, $run['deliveryman']['cash_in_hand_delta'], $entryPoint);
        $this->assertCount(1, $run['history'], $entryPoint);
        $this->assertCount(1, $run['settlement']['transactions'], $entryPoint);
        $this->assertSame(0.0, $run['settlement']['seller_commission_delta'], $entryPoint);
        $this->assertSame(1, $run['ledger']['delivery_man_earning_journals'], $entryPoint);
        $this->assertSame([], $run['notifications'], $entryPoint);
    }

    public function test_a_second_delivery_from_a_stale_order_copy_is_refused_inside_the_lock(): void
    {
        $customer = $this->createCustomer(referredBy: $this->createCustomer()->id);
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryMan();
        $staleOrder = $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $deliveryMan, startingStock: self::STARTING_STOCK, isStockDecreased: 0);
        $orderStatusService = app(OrderStatusService::class);

        Queue::fake();
        $first = $orderStatusService->changeStatus(order: $staleOrder, orderStatus: OrderService::STATUS_DELIVERED, actorType: OrderActor::ADMIN, actorId: 0);
        $afterFirst = $this->balances(customer: $customer, deliveryMan: $deliveryMan, seller: $seller);

        Queue::fake();
        $second = $orderStatusService->changeStatus(order: $staleOrder, orderStatus: OrderService::STATUS_DELIVERED, actorType: OrderActor::ADMIN, actorId: 0);
        $run = $this->recordRows(order: $staleOrder->refresh(), customer: $customer, deliveryMan: $deliveryMan, seller: $seller, before: $afterFirst);

        $this->assertNull($first);
        $this->assertSame(OrderService::REASON_ALREADY_DELIVERED, $second);
        $this->assertSame(0, $run['deliveryman']['balance_delta']);
        $this->assertSame(0.0, $run['settlement']['seller_commission_delta']);
        $this->assertCount(1, $run['history']);
        $this->assertSame([], $run['notifications']);
    }

    #[DataProvider('entryPoints')]
    public function test_one_delivered_event_is_dispatched_per_delivered_transition(string $entryPoint): void
    {
        Event::fake([OrderDeliveredEvent::class]);

        $this->deliver(entryPoint: $entryPoint);

        Event::assertDispatchedTimes(OrderDeliveredEvent::class, 1);
    }

    #[DataProvider('entryPoints')]
    public function test_delivery_of_an_order_whose_stock_was_already_deducted_leaves_stock_untouched(string $entryPoint): void
    {
        $run = $this->deliver(entryPoint: $entryPoint, isStockDecreased: 1);

        $this->assertSame(self::STARTING_STOCK, $run['stock']['product_current_stock']);
        $this->assertSame([1], $run['stock']['is_stock_decreased']);
    }

    public function test_every_entry_point_marks_the_order_paid_and_unpaused_after_delivery(): void
    {
        $runs = $this->deliverEveryEntryPoint();

        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $runs[self::ENTRY_ADMIN_WEB]['order']['payment_status']);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $runs[self::ENTRY_VENDOR_WEB]['order']['payment_status']);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $runs[self::ENTRY_VENDOR_API]['order']['payment_status']);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $runs[self::ENTRY_DELIVERYMAN_API]['order']['payment_status']);
        $this->assertSame([0, 0, 0, 0], array_map(fn (string $entryPoint): int => $runs[$entryPoint]['order']['is_pause'], [self::ENTRY_ADMIN_WEB, self::ENTRY_VENDOR_WEB, self::ENTRY_VENDOR_API, self::ENTRY_DELIVERYMAN_API]));
    }

    public function test_every_entry_point_marks_the_order_details_paid_and_delivered(): void
    {
        $runs = $this->deliverEveryEntryPoint();

        foreach ([self::ENTRY_ADMIN_WEB, self::ENTRY_VENDOR_WEB, self::ENTRY_VENDOR_API, self::ENTRY_DELIVERYMAN_API] as $entryPoint) {
            $this->assertSame([OrderService::PAYMENT_STATUS_PAID], $runs[$entryPoint]['detail']['payment_status'], $entryPoint);
            $this->assertSame([OrderService::STATUS_DELIVERED], $runs[$entryPoint]['detail']['delivery_status'], $entryPoint);
        }
    }

    public function test_status_history_records_the_actor_of_each_entry_point(): void
    {
        $runs = $this->deliverEveryEntryPoint();

        $this->assertSame('admin', $runs[self::ENTRY_ADMIN_WEB]['history'][0]['user_type']);
        $this->assertSame('seller', $runs[self::ENTRY_VENDOR_WEB]['history'][0]['user_type']);
        $this->assertSame('seller', $runs[self::ENTRY_VENDOR_API]['history'][0]['user_type']);
        $this->assertSame('delivery_man', $runs[self::ENTRY_DELIVERYMAN_API]['history'][0]['user_type']);
    }

    public function test_vendor_wallet_settlement_is_attributed_to_the_actor_of_each_entry_point(): void
    {
        $runs = $this->deliverEveryEntryPoint();

        $this->assertSame('admin', $runs[self::ENTRY_ADMIN_WEB]['settlement']['transactions'][0]['received_by']);
        $this->assertSame('seller', $runs[self::ENTRY_VENDOR_WEB]['settlement']['transactions'][0]['received_by']);
        $this->assertSame('seller', $runs[self::ENTRY_VENDOR_API]['settlement']['transactions'][0]['received_by']);
        $this->assertSame('delivery man', $runs[self::ENTRY_DELIVERYMAN_API]['settlement']['transactions'][0]['received_by']);
    }

    public function test_every_entry_point_records_the_delivery_man_charge_in_the_ledger(): void
    {
        $runs = $this->deliverEveryEntryPoint();

        foreach ($runs as $entryPoint => $run) {
            $this->assertSame(1, $run['ledger']['delivery_man_earning_journals'], $entryPoint);
            $this->assertEqualsWithDelta((float) self::DELIVERYMAN_CHARGE, $run['ledger']['delivery_man_earning_credit'], 0.01, $entryPoint);
            $this->assertSame([], $run['deliveryman']['transactions'], $entryPoint);
            $this->assertSame(self::DELIVERYMAN_CHARGE, $run['deliveryman']['balance_delta'], $entryPoint);
        }
    }

    public function test_every_entry_point_notifies_the_seller_on_delivery(): void
    {
        $runs = $this->deliverEveryEntryPoint();
        $sellerNotification = [OrderService::STATUS_DELIVERED, OrderService::NOTIFICATION_TYPE_SELLER];

        foreach ([self::ENTRY_ADMIN_WEB, self::ENTRY_VENDOR_WEB, self::ENTRY_VENDOR_API, self::ENTRY_DELIVERYMAN_API] as $entryPoint) {
            $this->assertContains($sellerNotification, $runs[$entryPoint]['notifications'], $entryPoint);
            $this->assertSame(1, count(array_filter($runs[$entryPoint]['notifications'], fn (array $notification): bool => $notification === $sellerNotification)), $entryPoint);
        }
    }

    public static function entryPoints(): array
    {
        return [
            self::ENTRY_ADMIN_WEB => [self::ENTRY_ADMIN_WEB],
            self::ENTRY_VENDOR_WEB => [self::ENTRY_VENDOR_WEB],
            self::ENTRY_VENDOR_API => [self::ENTRY_VENDOR_API],
            self::ENTRY_DELIVERYMAN_API => [self::ENTRY_DELIVERYMAN_API],
        ];
    }

    private function pinOrderVerification(bool $isEnabled): void
    {
        BusinessSetting::query()->updateOrInsert(['type' => 'order_verification'], ['value' => (int) $isEnabled]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function promoterNotifications(array $run): array
    {
        return array_values(array_filter($run['notifications'], fn (array $notification): bool => $notification[1] === OrderService::NOTIFICATION_TYPE_PROMOTER));
    }

    private function deliverEveryEntryPoint(): array
    {
        $runs = [];

        foreach (array_keys(self::entryPoints()) as $entryPoint) {
            $runs[$entryPoint] = $this->deliver(entryPoint: $entryPoint);
        }

        return $runs;
    }

    private function deliver(string $entryPoint, ?User $customer = null, int $startingStock = self::STARTING_STOCK, int $isStockDecreased = 0): array
    {
        $attempt = $this->attemptDelivery(entryPoint: $entryPoint, customer: $customer, startingStock: $startingStock, isStockDecreased: $isStockDecreased);

        $attempt['response']->assertOk();
        $this->assertSame(OrderService::STATUS_DELIVERED, $attempt['run']['order']['order_status'], $entryPoint.': '.$attempt['response']->getContent());

        return $attempt['run'];
    }

    private function attemptDelivery(string $entryPoint, ?User $customer = null, int $startingStock = self::STARTING_STOCK, int $isStockDecreased = 0): array
    {
        $customer ??= $this->createCustomer(referredBy: $this->createCustomer()->id);
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryMan();
        $order = $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $deliveryMan, startingStock: $startingStock, isStockDecreased: $isStockDecreased);
        $before = $this->balances(customer: $customer, deliveryMan: $deliveryMan, seller: $seller);

        Queue::fake();

        $response = $this->sendDeliveredRequest(entryPoint: $entryPoint, order: $order, seller: $seller, deliveryMan: $deliveryMan);

        return [
            'response' => $response,
            'run' => $this->recordRows(order: $order->refresh(), customer: $customer, deliveryMan: $deliveryMan, seller: $seller, before: $before),
        ];
    }

    private function assertDeliveryRefused(string $entryPoint, TestResponse $response): void
    {
        if (in_array($entryPoint, [self::ENTRY_ADMIN_WEB, self::ENTRY_VENDOR_WEB], true)) {
            $response->assertOk()->assertJson(['status' => 0]);

            return;
        }

        $response->assertForbidden();
    }

    private function sendDeliveredRequest(string $entryPoint, Order $order, Seller $seller, DeliveryMan $deliveryMan): TestResponse
    {
        if (in_array($entryPoint, [self::ENTRY_VENDOR_WEB, self::ENTRY_VENDOR_API], true)) {
            Order::query()->whereKey($order->id)->update(['shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE]);
        }

        return match ($entryPoint) {
            self::ENTRY_ADMIN_WEB => $this->actingAs($this->admin(), 'admin')->postJson(route('admin.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED]),
            self::ENTRY_VENDOR_WEB => $this->actingAs($seller, 'seller')->postJson(route('vendor.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED]),
            self::ENTRY_VENDOR_API => $this->putJson('api/v6/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_DELIVERED], $this->sellerHeaders($this->withAuthToken(model: $seller))),
            self::ENTRY_DELIVERYMAN_API => $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan)),
        };
    }

    private function recordRows(Order $order, User $customer, DeliveryMan $deliveryMan, Seller $seller, array $before): array
    {
        $after = $this->balances(customer: $customer, deliveryMan: $deliveryMan, seller: $seller);
        $details = DB::table('order_details')->where('order_id', $order->id)->orderBy('id')->get();

        return [
            'order' => [
                'order_status' => $order->order_status,
                'payment_status' => $order->payment_status,
                'is_pause' => (int) $order->is_pause,
            ],
            'detail' => [
                'delivery_status' => $details->pluck('delivery_status')->all(),
                'payment_status' => $details->pluck('payment_status')->all(),
                'refund_window_started' => $details->every(fn (object $detail): bool => $detail->refund_started_at !== null),
            ],
            'stock' => [
                'product_current_stock' => (int) DB::table('products')->where('id', $this->productId)->value('current_stock'),
                'is_stock_decreased' => $details->pluck('is_stock_decreased')->map(fn ($flag): int => (int) $flag)->all(),
            ],
            'loyalty' => [
                'rows' => DB::table('loyalty_point_transactions')->where(['user_id' => $customer->id, 'reference' => (string) $order->id])->orderBy('id')->get()
                    ->map(fn (object $row): array => [$row->transaction_type, (int) $row->credit])->all(),
                'customer_balance' => $after['loyalty_point'] - $before['loyalty_point'],
                'reward_delivered' => DB::table('order_details_rewards')->where('order_id', $order->id)->pluck('reward_delivered')->map(fn ($flag): int => (int) $flag)->all(),
            ],
            'referral' => [
                'referrer_wallet_delta' => $after['referrer_wallet'] - $before['referrer_wallet'],
                'delivered_notify' => (int) DB::table('referral_customers')->where('user_id', $customer->id)->value('delivered_notify'),
            ],
            'deliveryman' => [
                'balance_delta' => $after['deliveryman_balance'] - $before['deliveryman_balance'],
                'cash_in_hand_delta' => $after['deliveryman_cash_in_hand'] - $before['deliveryman_cash_in_hand'],
                'transactions' => DB::table('delivery_man_transactions')->where('delivery_man_id', $deliveryMan->id)->orderBy('id')->get()
                    ->map(fn (object $row): array => ['user_type' => $row->user_type, 'credit' => (int) $row->credit, 'transaction_type' => $row->transaction_type])
                    ->slice($before['deliveryman_transaction_count'])->values()->all(),
            ],
            'history' => DB::table('order_status_histories')->where('order_id', $order->id)->where('status', OrderService::STATUS_DELIVERED)->orderBy('id')->get()
                ->map(fn (object $row): array => ['user_type' => $row->user_type, 'user_id' => (int) $row->user_id, 'status' => $row->status])->all(),
            'settlement' => [
                'transactions' => DB::table('order_transactions')->where('order_id', $order->id)->get()
                    ->map(fn (object $row): array => ['received_by' => $row->received_by, 'delivered_by' => $row->delivered_by, 'status' => $row->status, 'seller_amount' => (float) $row->seller_amount])->all(),
                'seller_commission_delta' => $after['seller_commission'] - $before['seller_commission'],
            ],
            'ledger' => $this->deliveryManEarningLedger(order: $order, deliveryMan: $deliveryMan),
            'notifications' => $this->queuedOrderNotifications(),
        ];
    }

    private function deliveryManEarningLedger(Order $order, DeliveryMan $deliveryMan): array
    {
        $journalIds = DB::table('ledger_journals')->where('idempotency_key', 'order:'.$order->id.':dm_earning')->pluck('id');

        return [
            'delivery_man_earning_journals' => $journalIds->count(),
            'delivery_man_earning_credit' => (float) DB::table('ledger_entries')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
                ->whereIn('ledger_entries.journal_id', $journalIds)
                ->where('ledger_accounts.code', LedgerAccount::PAYABLE_TO_DELIVERY_MEN)
                ->where(['ledger_entries.party_type' => LedgerAccount::PARTY_DELIVERY_MAN, 'ledger_entries.party_id' => (string) $deliveryMan->id])
                ->sum('ledger_entries.credit'),
        ];
    }

    private function queuedOrderNotifications(): array
    {
        $notifications = Queue::pushed(CallQueuedListener::class)
            ->filter(fn (CallQueuedListener $job): bool => ($job->data[0] ?? null) instanceof OrderStatusEvent)
            ->map(fn (CallQueuedListener $job): array => [$job->data[0]->key, $job->data[0]->type])
            ->values()
            ->all();

        sort($notifications);

        return $notifications;
    }

    private function balances(User $customer, DeliveryMan $deliveryMan, Seller $seller): array
    {
        $deliverymanWallet = DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryMan->id)->first();
        $sellerWallet = DB::table('seller_wallets')->where('seller_id', $seller->id)->first();

        return [
            'loyalty_point' => (int) DB::table('users')->where('id', $customer->id)->value('loyalty_point'),
            'referrer_wallet' => (float) DB::table('users')->where('id', $customer->referred_by)->value('wallet_balance'),
            'deliveryman_balance' => (int) ($deliverymanWallet->current_balance ?? 0),
            'deliveryman_cash_in_hand' => (int) ($deliverymanWallet->cash_in_hand ?? 0),
            'deliveryman_transaction_count' => DB::table('delivery_man_transactions')->where('delivery_man_id', $deliveryMan->id)->count(),
            'seller_commission' => (float) ($sellerWallet->commission_given ?? 0),
        ];
    }

    private function createOrder(User $customer, Seller $seller, DeliveryMan $deliveryMan, int $startingStock, int $isStockDecreased): Order
    {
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
            'order_group_id' => 'delivered-credits-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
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
            'delivery_man_id' => $deliveryMan->id,
            'deliveryman_charge' => self::DELIVERYMAN_CHARGE,
            'is_pause' => 1,
            'created_at' => now(),
        ])->save();

        $this->createOrderDetail(order: $order, seller: $seller, startingStock: $startingStock, isStockDecreased: $isStockDecreased);

        DB::table('order_status_histories')->insert([
            'order_id' => $order->id,
            'user_id' => $seller->id,
            'user_type' => 'seller',
            'status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function createOrderDetail(Order $order, Seller $seller, int $startingStock, int $isStockDecreased): void
    {
        $product = $this->requireFixture(Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical')->orderBy('id')->first(), 'retail physical product');
        $this->productId = $product->id;

        DB::table('products')->where('id', $product->id)->update(['current_stock' => $startingStock]);

        $detailId = DB::table('order_details')->insertGetId([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode($product->toArray()),
            'qty' => self::ORDER_QUANTITY,
            'price' => 50,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'variant' => '',
            'is_stock_decreased' => $isStockDecreased,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_details_rewards')->insert([
            'order_id' => $order->id,
            'order_details_id' => $detailId,
            'reward_type' => 'loyalty_point',
            'reward_amount' => self::LOYALTY_REWARD,
            'reward_delivered' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCustomer(?int $referredBy = null): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'delivered-credits-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => $referredBy,
            'loyalty_point' => 0,
            'wallet_balance' => 0,
            'is_active' => 1,
        ])->save();

        if ($referredBy !== null) {
            DB::table('referral_customers')->insert([
                'user_id' => $customer->id,
                'refer_by' => $referredBy,
                'ref_by_earning_amount' => self::REFERRAL_EARNING_RATE,
                'delivered_notify' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $customer;
    }

    private function deliveryMan(): DeliveryMan
    {
        if ($this->deliveryMan === null) {
            $this->deliveryMan = new DeliveryMan;
            $this->deliveryMan->forceFill([
                'seller_id' => 0,
                'f_name' => 'Credits',
                'l_name' => 'Rider',
                'phone' => '01'.random_int(100000000, 999999999),
                'email' => 'credits-rider-'.Str::lower(Str::random(10)).'@example.test',
                'password' => bcrypt(Str::random(16)),
                'is_active' => 1,
                'auth_token' => Str::random(50),
            ])->save();
        }

        return $this->deliveryMan;
    }

    private function withAuthToken(Seller $model): Seller
    {
        $model->forceFill(['auth_token' => Str::random(50)])->save();

        return $model->fresh();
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
