<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Modules\Courier\CourierProviders\Contracts\CancelsOrders;
use Modules\Courier\CourierProviders\Contracts\CreatesOrders;
use Modules\Courier\CourierProviders\Contracts\ProvidesOrderInfo;
use Modules\Courier\CourierProviders\CourierProvider;
use Modules\Courier\Tests\CourierTestCase;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Responses\ShipmentResult;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentDispatched;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\ValueObjects\CourierOwner;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Throwable;

#[RunTestsInSeparateProcesses]
class ShipmentCancellationTest extends CourierTestCase
{
    use RunsMigrationSteps;

    private const ORDER = '6011';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['courier_provider_settings', 'courier_tracking_events', 'courier_shipments', 'courier_webhook_logs'] as $table) {
            Schema::dropIfExists($table);
        }

        foreach ([
            '2026_07_19_100001_create_courier_provider_settings_table',
            '2026_07_19_100002_create_courier_shipments_table',
            '2026_07_19_100003_create_courier_tracking_events_table',
            '2026_07_19_100004_create_courier_webhook_logs_table',
            '2026_07_29_100006_add_owner_to_courier_provider_settings_table',
            '2026_07_29_100007_add_owner_to_courier_shipments_table',
            '2026_08_08_100009_add_supersede_and_dispatch_details_to_courier_shipments_table',
            '2026_08_10_100010_scope_courier_shipment_consignment_uniqueness',
            '2026_09_17_100011_add_business_module_to_courier_provider_settings_table',
            '2026_09_17_100013_add_business_module_to_courier_shipments_table',
        ] as $migration) {
            (require base_path("Modules/Courier/database/migrations/{$migration}.php"))->up();
        }
        $this->runMigrationStep(migrationPath: 'Modules/Courier/database/migrations/2026_08_10_100100_update_courier_tables.php', step: 'addManualCancelRequiredAt');

        config(['courier.providers' => [
            'cancel_partner' => CancelPartnerProvider::class,
            'no_cancel_partner' => NoCancelPartnerProvider::class,
        ]]);

        Event::fake([ShipmentDispatched::class, ShipmentStatusUpdated::class]);

        CancelPartnerProvider::$fails = false;
        CancelPartnerProvider::$failure = null;
        CancelPartnerProvider::$cancelledConsignments = [];
        NoCancelPartnerProvider::$status = ShipmentStatus::Pending;
    }

    public function test_a_cancelled_order_cancels_its_shipment_with_a_courier_that_supports_it(): void
    {
        $shipment = $this->recordShipment(provider: 'cancel_partner');

        $this->courier()->cancelForHostOrder(self::ORDER);

        $this->assertSame([$shipment->consignment_id], CancelPartnerProvider::$cancelledConsignments);
        $this->assertSame(ShipmentStatus::Cancelled, $shipment->fresh()->status);
        $this->assertNull($shipment->fresh()->manual_cancel_required_at);
        $this->assertFalse($this->courier()->shipmentDetailsFor(self::ORDER)['needs_manual_cancel']);
        Event::assertNotDispatched(ShipmentStatusUpdated::class);
    }

    public function test_a_courier_without_a_cancel_api_leaves_the_shipment_marked_for_a_manual_cancel(): void
    {
        $shipment = $this->recordShipment(provider: 'no_cancel_partner');

        $this->courier()->cancelForHostOrder(self::ORDER);

        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
        $this->assertNotNull($shipment->fresh()->manual_cancel_required_at);
        $this->assertTrue($this->courier()->shipmentDetailsFor(self::ORDER)['needs_manual_cancel']);
    }

    public function test_a_failed_carrier_cancel_leaves_the_shipment_marked_for_a_manual_cancel(): void
    {
        $shipment = $this->recordShipment(provider: 'cancel_partner');
        CancelPartnerProvider::$fails = true;

        $this->courier()->cancelForHostOrder(self::ORDER);

        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
        $this->assertTrue($this->courier()->shipmentDetailsFor(self::ORDER)['needs_manual_cancel']);
    }

    public function test_a_settled_shipment_is_never_sent_a_cancel(): void
    {
        $shipment = $this->recordShipment(provider: 'cancel_partner', status: ShipmentStatus::Delivered);

        $this->assertNull($this->courier()->cancelForHostOrder(self::ORDER));

        $this->assertSame([], CancelPartnerProvider::$cancelledConsignments);
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $this->assertNull($shipment->fresh()->manual_cancel_required_at);
    }

    public function test_an_order_without_a_shipment_has_nothing_to_cancel(): void
    {
        $this->assertNull($this->courier()->cancelForHostOrder('no-such-order'));
    }

    public function test_a_later_cancel_through_the_courier_clears_the_manual_cancel_warning(): void
    {
        $shipment = $this->recordShipment(provider: 'cancel_partner');
        CancelPartnerProvider::$fails = true;
        $this->courier()->cancelForHostOrder(self::ORDER);

        CancelPartnerProvider::$fails = false;
        $this->courier()->cancel($shipment->consignment_id);

        $this->assertSame(ShipmentStatus::Cancelled, $shipment->fresh()->status);
        $this->assertFalse($this->courier()->shipmentDetailsFor(self::ORDER)['needs_manual_cancel']);
    }

    public function test_an_unexpected_carrier_error_also_leaves_the_shipment_marked_for_a_manual_cancel(): void
    {
        $this->recordShipment(provider: 'cancel_partner');
        CancelPartnerProvider::$failure = new RuntimeException('Unexpected response shape');

        $this->courier()->cancelForHostOrder(self::ORDER);

        $this->assertTrue($this->courier()->shipmentDetailsFor(self::ORDER)['needs_manual_cancel']);
    }

    public function test_any_settled_status_from_the_courier_clears_the_manual_cancel_warning(): void
    {
        foreach ([ShipmentStatus::Delivered, ShipmentStatus::Returned, ShipmentStatus::Cancelled] as $settledStatus) {
            CourierShipment::query()->delete();
            $shipment = $this->recordShipment(provider: 'no_cancel_partner');
            $this->courier()->cancelForHostOrder(self::ORDER);
            NoCancelPartnerProvider::$status = $settledStatus;

            $this->courier()->refreshStatus($shipment->consignment_id);

            $this->assertSame($settledStatus, $shipment->fresh()->status);
            $this->assertNull($shipment->fresh()->manual_cancel_required_at, $settledStatus->value.' left the manual cancel warning.');
        }
    }

    private function recordShipment(string $provider, ShipmentStatus $status = ShipmentStatus::Pending): CourierShipment
    {
        return CourierShipment::create([
            'owner_type' => CourierOwner::platform()->type,
            'owner_id' => CourierOwner::platform()->id,
            'provider' => $provider,
            'consignment_id' => $provider.'-consignment',
            'host_order_reference' => self::ORDER,
            'status' => $status,
        ]);
    }

    private function courier(): CourierService
    {
        return $this->app->make(CourierService::class);
    }
}

class NoCancelPartnerProvider extends CourierProvider implements CreatesOrders, ProvidesOrderInfo
{
    public static ShipmentStatus $status = ShipmentStatus::Pending;

    public function getOrderDetails(string $consignmentId): ShipmentResult
    {
        return $this->getOrderStatus($consignmentId);
    }

    public function getOrderShortInfo(string $consignmentId): ShipmentResult
    {
        return $this->getOrderStatus($consignmentId);
    }

    public function getOrderStatus(string $consignmentId): ShipmentResult
    {
        return new ShipmentResult(consignmentId: $consignmentId, status: static::$status);
    }

    public function getName(): string
    {
        return 'no_cancel_partner';
    }

    public function displayName(): string
    {
        return 'No Cancel Partner';
    }

    public function supportedCountries(): array
    {
        return ['BD'];
    }

    public function createOrder(OrderData $order): ShipmentResult
    {
        return new ShipmentResult(consignmentId: $this->getName().'-'.uniqid(), status: ShipmentStatus::Pending, raw: []);
    }
}

class CancelPartnerProvider extends NoCancelPartnerProvider implements CancelsOrders
{
    public static bool $fails = false;

    public static ?Throwable $failure = null;

    public static array $cancelledConsignments = [];

    public function getName(): string
    {
        return 'cancel_partner';
    }

    public function displayName(): string
    {
        return 'Cancel Partner';
    }

    public function cancelOrder(string $consignmentId): ShipmentResult
    {
        if (static::$failure !== null) {
            throw static::$failure;
        }

        if (static::$fails) {
            throw new CourierException('The carrier refused the cancel.');
        }

        static::$cancelledConsignments[] = $consignmentId;

        return new ShipmentResult(consignmentId: $consignmentId, status: ShipmentStatus::Cancelled);
    }
}
