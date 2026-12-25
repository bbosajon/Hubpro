<?php

namespace Tests\Feature\Checkout;

use App\Events\CheckoutOrdersPlacingEvent;
use App\Listeners\CheckoutOrderPlacementListener;
use App\Models\User;
use App\Services\New\GuestUserService;
use App\Services\New\OrderPlacementService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Enums\CheckoutPaymentMethod;
use Modules\Wholesale\app\Events\CheckoutOrdersPlacingEvent as WholesaleCheckoutOrdersPlacingEvent;
use Modules\Wholesale\app\Events\DigitalPaymentLinkRequestedEvent;
use Modules\Wholesale\app\Events\DigitalPaymentOrdersPlacingEvent;
use Modules\Wholesale\app\Listeners\CheckoutOrderPlacementListener as WholesaleCheckoutOrderPlacementListener;
use Modules\Wholesale\app\Listeners\DigitalPaymentLinkListener;
use Modules\Wholesale\app\Services\OrderPlacementService as WholesaleOrderPlacementService;
use Modules\Wholesale\app\Services\OrderService as WholesaleOrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class PlacementLockStoreTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const PROBE_STORE = 'placement_lock_probe';

    private const CARTLESS_OWNER_ID = 987654321;

    private const PROBE_GATEWAY = 'ssl_commerz';

    private const APP_PLATFORM = 'app';

    private const WEB_PLATFORM = 'web';

    private ArrayStore $probeStore;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();

        $this->probeStore = new class extends ArrayStore
        {
            /** @var array<int, string> */
            public array $lockedNames = [];

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->lockedNames[] = $name;

                return parent::lock($name, $seconds, $owner);
            }
        };

        $probeStore = $this->probeStore;
        Cache::extend(self::PROBE_STORE, fn () => Cache::repository($probeStore));

        config([
            'cache.stores.'.self::PROBE_STORE => ['driver' => self::PROBE_STORE],
            'app.multi_node' => false,
        ]);
    }

    public function test_retail_placement_takes_its_lock_on_the_configured_store(): void
    {
        config(['cache.lock_store' => self::PROBE_STORE]);

        app(CheckoutOrderPlacementListener::class)->handle($this->retailPlacingEvent());

        $this->assertSame(
            [app(OrderPlacementService::class)->getPlacementLockKey(ownerId: self::CARTLESS_OWNER_ID, isGuest: true)],
            $this->probeStore->lockedNames,
        );
        $this->assertSame([], $this->probeStore->locks);
    }

    public function test_wholesale_placement_takes_its_lock_on_the_configured_store(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        config(['cache.lock_store' => self::PROBE_STORE]);
        $lockKey = $this->wholesaleLockKey();
        $heldLock = $this->probeStore->lock($lockKey, 30);
        $heldLock->get();

        $event = $this->wholesalePlacingEvent();
        app(WholesaleCheckoutOrderPlacementListener::class)->placeCheckoutOrders($event);

        $heldLock->release();

        $this->assertSame(WholesaleOrderService::CHECKOUT_REASON_PLACEMENT_IN_PROGRESS, $event->result['failure']['reason'] ?? null);
        $this->assertSame([$lockKey, $lockKey], $this->probeStore->lockedNames);
    }

    public function test_wholesale_placement_lock_is_held_in_the_cache_locks_table_on_the_database_store(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        config(['app.multi_node' => true, 'cache.lock_store' => 'database']);
        $lockKey = $this->wholesaleLockKey();
        $heldLock = Cache::store('database')->lock($lockKey, 30);
        $heldLock->get();

        $event = $this->wholesalePlacingEvent();
        app(WholesaleCheckoutOrderPlacementListener::class)->placeCheckoutOrders($event);

        $this->assertDatabaseHas('cache_locks', ['key' => config('cache.prefix').$lockKey]);

        $heldLock->release();

        $this->assertSame(WholesaleOrderService::CHECKOUT_REASON_PLACEMENT_IN_PROGRESS, $event->result['failure']['reason'] ?? null);
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_retail_placement_refuses_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);

        $this->expectException(LockTimeoutException::class);

        app(CheckoutOrderPlacementListener::class)->handle($this->retailPlacingEvent());
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_wholesale_placement_refuses_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);

        $event = $this->wholesalePlacingEvent();
        app(WholesaleCheckoutOrderPlacementListener::class)->placeCheckoutOrders($event);

        $this->assertNull($event->result['placement']);
        $this->assertSame(WholesaleOrderService::CHECKOUT_REASON_PLACEMENT_IN_PROGRESS, $event->result['failure']['reason'] ?? null);
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_wholesale_digital_payment_placement_refuses_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $customerId = User::query()->where('id', '>', 0)->value('id');

        if ($customerId === null) {
            $this->markTestSkipped('Test database has no customer.');
        }

        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);

        $this->expectException(LockTimeoutException::class);

        app(WholesaleCheckoutOrderPlacementListener::class)->placeDigitalPaymentOrders(new DigitalPaymentOrdersPlacingEvent(
            paymentPayload: ['customer_id' => $customerId, 'cart_group_ids' => ['placement-lock-probe']],
            paymentMethod: CheckoutPaymentMethod::DIGITAL,
            transactionRef: 'placement-lock-probe-ref',
        ));
    }

    public function test_multi_node_placement_proceeds_on_a_shared_lock_store(): void
    {
        config(['app.multi_node' => true, 'cache.lock_store' => 'database']);

        $event = $this->retailPlacingEvent();
        app(CheckoutOrderPlacementListener::class)->handle($event);

        $this->assertSame([], $event->placement['order_ids']);
        $this->assertDatabaseMissing('cache_locks', [
            'key' => config('cache.prefix').app(OrderPlacementService::class)->getPlacementLockKey(ownerId: self::CARTLESS_OWNER_ID, isGuest: true),
        ]);
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_retail_api_digital_payment_link_is_refused_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);
        $paymentRequestCount = DB::table('payment_requests')->count();

        $issued = app(GuestUserService::class)->issue(ipAddress: '127.0.0.1');

        $response = $this->postJson('/api/v6/customer/payments/digital', [
            'guest_id' => $issued['guest']->id,
            'payment_method' => self::PROBE_GATEWAY,
            'payment_platform' => self::APP_PLATFORM,
        ], ['X-Guest-Token' => $issued['token']]);

        $response->assertStatus(409);
        $this->assertStringContainsString('order_placement_in_progress_409', (string) $response->getContent());
        $this->assertSame($paymentRequestCount, DB::table('payment_requests')->count());
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_retail_web_digital_payment_link_is_refused_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);
        $paymentRequestCount = DB::table('payment_requests')->count();

        $response = $this->from('/checkout-payment')->post(route('customer.web-payment-request'), [
            'payment_method' => self::PROBE_GATEWAY,
            'payment_platform' => self::WEB_PLATFORM,
        ]);

        $response->assertRedirect('/checkout-payment');
        $this->assertSame($paymentRequestCount, DB::table('payment_requests')->count());
    }

    #[DataProvider('nodeLocalLockStores')]
    public function test_wholesale_digital_payment_link_is_refused_on_multi_node_with_a_node_local_lock_store(string $lockStore): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        config(['app.multi_node' => true, 'cache.lock_store' => $lockStore]);

        $event = new DigitalPaymentLinkRequestedEvent(
            customer: (new User)->forceFill(['id' => self::CARTLESS_OWNER_ID]),
            selections: [],
            paymentMethod: self::PROBE_GATEWAY,
            paymentPlatform: self::WEB_PLATFORM,
            currentCurrencyCode: null,
        );
        app(DigitalPaymentLinkListener::class)->handle($event);

        $this->assertNull($event->result['redirect_link']);
        $this->assertSame(WholesaleOrderService::CHECKOUT_REASON_PLACEMENT_IN_PROGRESS, $event->result['failure']['reason'] ?? null);
    }

    public function test_placement_lock_counts_as_node_local_only_on_multi_node_with_a_node_local_driver(): void
    {
        $orderService = app(OrderService::class);

        config(['app.multi_node' => false, 'cache.lock_store' => 'file']);
        $this->assertFalse($orderService->isPlacementLockNodeLocal());

        config(['app.multi_node' => true, 'cache.lock_store' => 'database']);
        $this->assertFalse($orderService->isPlacementLockNodeLocal());

        config(['app.multi_node' => true, 'cache.lock_store' => 'file']);
        $this->assertTrue($orderService->isPlacementLockNodeLocal());
    }

    /** @return array<string, array{0: string}> */
    public static function nodeLocalLockStores(): array
    {
        return [
            'file lock store' => ['file'],
            'array lock store' => ['array'],
        ];
    }

    private function retailPlacingEvent(): CheckoutOrdersPlacingEvent
    {
        return new CheckoutOrdersPlacingEvent(
            customer: null,
            requestGuestId: self::CARTLESS_OWNER_ID,
            orderCustomer: ['id' => self::CARTLESS_OWNER_ID, 'is_guest' => 1],
            orderData: [
                'order_status' => OrderService::STATUS_PENDING,
                'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
                'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
                'transaction_ref' => '',
                'coupon_code' => null,
                'address_id' => null,
                'billing_address_id' => null,
            ],
            checkoutSession: [
                'guest_id' => null,
                'coupon_code' => null,
                'address_id' => null,
                'billing_address_id' => null,
                'order_note' => null,
            ],
        );
    }

    private function wholesalePlacingEvent(): WholesaleCheckoutOrdersPlacingEvent
    {
        return new WholesaleCheckoutOrdersPlacingEvent(
            customer: (new User)->forceFill(['id' => self::CARTLESS_OWNER_ID]),
            selections: [],
            paymentMethod: CheckoutPaymentMethod::CASH_ON_DELIVERY,
            gateway: null,
            paymentInput: [],
        );
    }

    private function wholesaleLockKey(): string
    {
        return app(WholesaleOrderPlacementService::class)->getPlacementLockKey(customerId: self::CARTLESS_OWNER_ID);
    }
}
