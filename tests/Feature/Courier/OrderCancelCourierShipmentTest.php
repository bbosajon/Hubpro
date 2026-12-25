<?php

namespace Tests\Feature\Courier;

use App\Enums\BusinessModule;
use App\Enums\OrderActor;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Responses\ShipmentResult;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\CourierProviders\Contracts\CancelsOrders;
use Modules\Courier\CourierProviders\Contracts\CreatesOrders;
use Modules\Courier\CourierProviders\CourierProvider;
use Modules\Wholesale\app\Enums\OrderActor as WholesaleOrderActor;
use Modules\Wholesale\app\Services\OrderStatusService as WholesaleOrderStatusService;
use Tests\TestCase;

class OrderCancelCourierShipmentTest extends TestCase
{
    use DatabaseTransactions;

    private const CANCEL_PROVIDER = 'host_cancel_partner';

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(ShipmentStatusUpdated::class) || ! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        config(['courier.providers' => config('courier.providers') + [self::CANCEL_PROVIDER => HostCancelPartnerProvider::class]]);
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->forgetInstance(CourierService::class);
        HostCancelPartnerProvider::$cancelledConsignments = [];
    }

    public function test_an_admin_cancelling_a_retail_order_cancels_its_courier_shipment(): void
    {
        $orderId = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $shipment = $this->recordShipment(orderId: $orderId, provider: self::CANCEL_PROVIDER, businessModule: BusinessModule::RETAIL);

        $blocker = app(OrderStatusService::class)->changeStatus(
            order: app(OrderService::class)->find(id: $orderId),
            orderStatus: OrderService::STATUS_CANCELED,
            actorType: OrderActor::ADMIN,
            actorId: 1,
        );

        $this->assertNull($blocker);
        $this->assertSame([$shipment->consignment_id], HostCancelPartnerProvider::$cancelledConsignments);
        $this->assertSame(ShipmentStatus::Cancelled, $shipment->fresh()->status);
    }

    public function test_cancelling_a_retail_order_whose_courier_has_no_cancel_api_flags_a_manual_cancel(): void
    {
        $orderId = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $shipment = $this->recordShipment(orderId: $orderId, provider: 'pathao', businessModule: BusinessModule::RETAIL);

        app(OrderStatusService::class)->changeStatus(
            order: app(OrderService::class)->find(id: $orderId),
            orderStatus: OrderService::STATUS_CANCELED,
            actorType: OrderActor::ADMIN,
            actorId: 1,
        );

        $this->assertNotNull($shipment->fresh()->manual_cancel_required_at);
        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
    }

    public function test_an_admin_cancelling_a_wholesale_order_cancels_its_courier_shipment(): void
    {
        $orderId = $this->createOrder(businessModule: BusinessModule::WHOLESALE);
        $shipment = $this->recordShipment(orderId: $orderId, provider: self::CANCEL_PROVIDER, businessModule: BusinessModule::WHOLESALE);

        $result = app(WholesaleOrderStatusService::class)->changeStatus(
            orderId: $orderId,
            orderStatus: OrderService::STATUS_CANCELED,
            actorType: WholesaleOrderActor::ADMIN,
            actorId: 1,
            sellerId: null,
        );

        $this->assertNull($result['blocker']);
        $this->assertSame([$shipment->consignment_id], HostCancelPartnerProvider::$cancelledConsignments);
        $this->assertSame(ShipmentStatus::Cancelled, $shipment->fresh()->status);
    }

    public function test_a_status_other_than_cancelled_leaves_the_shipment_alone(): void
    {
        $orderId = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $shipment = $this->recordShipment(orderId: $orderId, provider: self::CANCEL_PROVIDER, businessModule: BusinessModule::RETAIL);

        app(OrderStatusService::class)->changeStatus(
            order: app(OrderService::class)->find(id: $orderId),
            orderStatus: OrderService::STATUS_PROCESSING,
            actorType: OrderActor::ADMIN,
            actorId: 1,
        );

        $this->assertSame([], HostCancelPartnerProvider::$cancelledConsignments);
        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
    }

    private function createOrder(string $businessModule): int
    {
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);

        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => $businessModule, 'customer_id' => 0, 'is_guest' => 1,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID, 'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function recordShipment(int $orderId, string $provider, string $businessModule): CourierShipment
    {
        return CourierShipment::query()->create([
            'owner_type' => CourierOwner::TYPE_PLATFORM, 'owner_id' => 0, 'business_module' => $businessModule,
            'provider' => $provider, 'consignment_id' => 'CN-CANCEL-'.$orderId, 'host_order_reference' => (string) $orderId,
            'status' => ShipmentStatus::Pending,
        ]);
    }
}

class HostCancelPartnerProvider extends CourierProvider implements CancelsOrders, CreatesOrders
{
    public static array $cancelledConsignments = [];

    public function getName(): string
    {
        return 'host_cancel_partner';
    }

    public function displayName(): string
    {
        return 'Host Cancel Partner';
    }

    public function supportedCountries(): array
    {
        return ['BD'];
    }

    public function createOrder(OrderData $order): ShipmentResult
    {
        return new ShipmentResult(consignmentId: 'host-'.uniqid(), status: ShipmentStatus::Pending);
    }

    public function cancelOrder(string $consignmentId): ShipmentResult
    {
        static::$cancelledConsignments[] = $consignmentId;

        return new ShipmentResult(consignmentId: $consignmentId, status: ShipmentStatus::Cancelled);
    }
}
