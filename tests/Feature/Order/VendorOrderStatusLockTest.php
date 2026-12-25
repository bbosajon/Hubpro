<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderStatusEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class VendorOrderStatusLockTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/vendor-order-status-lock-views';

    private const STUB_LAYOUT = 'layouts/vendor/app';

    private const CLOSED_MESSAGE = 'This order was returned or closed, so its status cannot be changed';

    private const SHIPPING_NOT_OWNED_MESSAGE = 'Only the admin can update the delivery status of this order';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withSession(['local' => 'en']);
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        Event::fake([OrderStatusEvent::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function closedStatuses(): array
    {
        return [
            'canceled' => [OrderService::STATUS_CANCELED],
            'failed' => [OrderService::STATUS_FAILED],
            'returned' => [OrderService::STATUS_RETURNED],
        ];
    }

    public static function lockedStatuses(): array
    {
        return [...self::closedStatuses(), 'delivered' => [OrderService::STATUS_DELIVERED]];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_vendor_cannot_reopen_a_closed_retail_order_from_the_panel(string $closedStatus): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: ['order_status' => $closedStatus]);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_PENDING])
            ->assertOk()
            ->assertExactJson(['status' => 0, 'message' => self::CLOSED_MESSAGE]);

        $this->assertSame($closedStatus, $order->refresh()->order_status);
    }

    #[DataProvider('closedStatuses')]
    public function test_a_vendor_cannot_reopen_a_closed_retail_order_from_the_app(string $closedStatus): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: ['order_status' => $closedStatus]);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_CONFIRMED], $this->sellerHeaders($seller))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'order_status_order_closed_403')
            ->assertJsonPath('message', self::CLOSED_MESSAGE);

        $this->assertSame($closedStatus, $order->refresh()->order_status);
    }

    public function test_a_vendor_cannot_set_an_admin_owned_status_on_an_in_house_shipped_retail_order(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: [
            'order_status' => OrderService::STATUS_PROCESSING,
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
        ]);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_CANCELED])
            ->assertOk()
            ->assertExactJson(['status' => 0, 'message' => self::SHIPPING_NOT_OWNED_MESSAGE]);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_OUT_FOR_DELIVERY], $this->sellerHeaders($seller))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'order_status_shipping_not_owned_403')
            ->assertJsonPath('message', self::SHIPPING_NOT_OWNED_MESSAGE);

        $this->assertSame(OrderService::STATUS_PROCESSING, $order->refresh()->order_status);
    }

    public function test_a_vendor_still_moves_an_in_house_shipped_retail_order_up_to_packaging(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: [
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
        ]);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_CONFIRMED])
            ->assertOk()
            ->assertJson(['status' => 1]);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_PROCESSING], $this->sellerHeaders($seller))
            ->assertOk();

        $this->assertSame(OrderService::STATUS_PROCESSING, $order->refresh()->order_status);
    }

    #[DataProvider('lockedStatuses')]
    public function test_the_retail_status_dropdown_shows_the_real_status_and_is_locked(string $lockedStatus): void
    {
        $this->stubVendorLayout();
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: [
            'order_status' => $lockedStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
        ]);

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk();

        $this->assertTrue($response->viewData('isStatusChangeLocked'));
        $this->assertSame(
            [...OrderService::VENDOR_STATUSES_WITHOUT_SHIPPING, $lockedStatus],
            array_keys($response->viewData('statusOptions')),
        );
        $this->assertMatchesRegularExpression('/<select name="order_status" id="order_status"[^>]*disabled>/', $response->getContent());
        $this->assertMatchesRegularExpression('/<option value="'.$lockedStatus.'" selected>/', $response->getContent());
    }

    public function test_the_retail_status_dropdown_stays_open_for_an_active_in_house_order(): void
    {
        $this->stubVendorLayout();
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL, attributes: [
            'order_status' => OrderService::STATUS_CONFIRMED,
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
        ]);

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk();

        $this->assertFalse($response->viewData('isStatusChangeLocked'));
        $this->assertSame(OrderService::VENDOR_STATUSES_WITHOUT_SHIPPING, array_keys($response->viewData('statusOptions')));
    }

    #[DataProvider('closedStatuses')]
    public function test_a_vendor_cannot_reopen_a_closed_wholesale_order(string $closedStatus): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::WHOLESALE, attributes: ['order_status' => $closedStatus]);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.wholesale.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_PENDING])
            ->assertOk()
            ->assertExactJson(['status' => 0, 'message' => self::CLOSED_MESSAGE]);

        $this->putJson('api/v6/wholesale/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_CONFIRMED], $this->sellerHeaders($seller))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'order_status_order_closed_403');

        $this->assertSame($closedStatus, $order->refresh()->order_status);
    }

    #[DataProvider('lockedStatuses')]
    public function test_the_wholesale_status_dropdown_shows_the_real_status_and_is_locked(string $lockedStatus): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->stubVendorLayout();
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: BusinessModule::WHOLESALE, attributes: [
            'order_status' => $lockedStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
        ]);

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.wholesale.orders.details', ['id' => $order->id]))
            ->assertOk();

        $this->assertTrue($response->viewData('isStatusChangeLocked'));
        $this->assertSame(
            [...OrderService::VENDOR_STATUSES_WITHOUT_SHIPPING, $lockedStatus],
            array_keys($response->viewData('allowedStatuses')),
        );
        $this->assertMatchesRegularExpression('/<select id="wholesale-order-status"[^>]*disabled>/', $response->getContent());
        $this->assertMatchesRegularExpression('/<option value="'.$lockedStatus.'" selected>/', $response->getContent());
    }

    private function createOrder(Seller $seller, string $businessModule, array $attributes = []): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => $businessModule,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'customer_id' => $this->customer()->id,
            'is_guest' => 0,
            'order_type' => 'default_type',
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE,
            'delivery_type' => 'self_delivery',
            'delivery_man_id' => null,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'edited_status' => 0,
            'order_group_id' => 'vendor-status-lock-'.Str::lower(Str::random(16)),
            'created_at' => now(),
            ...$attributes,
        ])->save();

        return $order;
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }

    private function stubVendorLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
