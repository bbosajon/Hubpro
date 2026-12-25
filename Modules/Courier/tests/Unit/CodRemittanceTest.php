<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Modules\Courier\CourierProviders\Contracts\CollectsCod;
use Modules\Courier\CourierProviders\Contracts\CreatesOrders;
use Modules\Courier\CourierProviders\CourierProvider;
use Modules\Courier\Tests\CourierTestCase;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Responses\CodInfo;
use Modules\Courier\app\DataTransferObjects\Responses\ShipmentResult;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentCodRemitted;
use Modules\Courier\app\Events\ShipmentDispatched;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\ValueObjects\CourierOwner;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Concerns\RunsMigrationSteps;

#[RunTestsInSeparateProcesses]
class CodRemittanceTest extends CourierTestCase
{
    use RunsMigrationSteps;

    private const ORDER = '7021';

    private const CONSIGNMENT = 'cod-consignment-1';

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
        $this->runMigrationStep(migrationPath: 'Modules/Courier/database/migrations/2026_08_10_100100_update_courier_tables.php', step: 'addCodRemittanceColumns');

        config(['courier.providers' => ['settling_partner' => SettlingPartnerProvider::class]]);
        Event::fake([ShipmentDispatched::class, ShipmentStatusUpdated::class, ShipmentCodRemitted::class]);

        SettlingPartnerProvider::$settledAt = '2026-10-20 10:00:00';
        SettlingPartnerProvider::$collectedAmount = 230.0;

        CourierProviderSetting::create([
            'owner_type' => CourierOwner::platform()->type,
            'owner_id' => CourierOwner::platform()->id,
            'provider' => 'settling_partner',
            'credentials' => ['token' => 'test'],
            'settings' => ['environment' => CourierProvider::ENVIRONMENT_SANDBOX],
            'is_active' => true,
        ]);
    }

    public function test_recording_a_remittance_stores_it_once_and_announces_it(): void
    {
        $this->recordShipment(status: ShipmentStatus::Delivered);

        $first = $this->courier()->recordCodRemittance(consignmentId: self::CONSIGNMENT, amount: 230.0, remittedAt: '2026-10-20 09:00:00');
        $second = $this->courier()->recordCodRemittance(consignmentId: self::CONSIGNMENT, amount: 230.0);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame('230.00', (string) $first->fresh()->cod_remitted_amount);
        Event::assertDispatchedTimes(ShipmentCodRemitted::class, 1);
        Event::assertDispatched(ShipmentCodRemitted::class, fn (ShipmentCodRemitted $event): bool => $event->hostOrderReference === self::ORDER
            && $event->amount === 230.0
            && $event->remittedAt === '2026-10-20 09:00:00');
    }

    public function test_a_shipment_that_is_not_delivered_or_has_no_cod_takes_no_remittance(): void
    {
        $this->recordShipment(status: ShipmentStatus::InTransit);

        $this->assertNull($this->courier()->recordCodRemittance(consignmentId: self::CONSIGNMENT, amount: 230.0));

        CourierShipment::query()->update(['status' => ShipmentStatus::Delivered->value, 'cod_amount' => 0]);

        $this->assertNull($this->courier()->recordCodRemittance(consignmentId: self::CONSIGNMENT, amount: 230.0));
        Event::assertNotDispatched(ShipmentCodRemitted::class);
    }

    public function test_the_sync_records_what_the_partner_reports_as_settled(): void
    {
        $this->recordShipment(status: ShipmentStatus::Delivered);

        $this->assertSame(1, $this->courier()->syncCodRemittances());
        $this->assertSame(0, $this->courier()->syncCodRemittances());

        $shipment = CourierShipment::query()->first();
        $this->assertSame('230.00', (string) $shipment->cod_remitted_amount);
        $this->assertSame('2026-10-20 10:00:00', $shipment->cod_remitted_at->toDateTimeString());
        Event::assertDispatchedTimes(ShipmentCodRemitted::class, 1);
    }

    public function test_the_sync_waits_while_the_partner_has_not_settled(): void
    {
        $this->recordShipment(status: ShipmentStatus::Delivered);
        SettlingPartnerProvider::$settledAt = null;

        $this->assertSame(0, $this->courier()->syncCodRemittances());
        $this->assertNull(CourierShipment::query()->first()->cod_remitted_at);
    }

    public function test_the_shipment_details_offer_a_remittance_only_while_one_is_due(): void
    {
        $this->recordShipment(status: ShipmentStatus::Delivered);

        $details = $this->courier()->shipmentDetailsFor(self::ORDER);
        $this->assertTrue($details['is_cod_remittance_due']);
        $this->assertSame(230.0, $details['suggested_cod_remittance']);

        $this->courier()->recordCodRemittance(consignmentId: self::CONSIGNMENT, amount: 230.0);

        $this->assertFalse($this->courier()->shipmentDetailsFor(self::ORDER)['is_cod_remittance_due']);
    }

    private function recordShipment(ShipmentStatus $status): CourierShipment
    {
        return CourierShipment::create([
            'owner_type' => CourierOwner::platform()->type,
            'owner_id' => CourierOwner::platform()->id,
            'provider' => 'settling_partner',
            'consignment_id' => self::CONSIGNMENT,
            'host_order_reference' => self::ORDER,
            'status' => $status,
            'delivery_fee' => 20,
            'cod_amount' => 250,
        ]);
    }

    private function courier(): CourierService
    {
        return $this->app->make(CourierService::class);
    }
}

class SettlingPartnerProvider extends CourierProvider implements CollectsCod, CreatesOrders
{
    public static ?string $settledAt = null;

    public static float $collectedAmount = 0.0;

    public function getName(): string
    {
        return 'settling_partner';
    }

    public function displayName(): string
    {
        return 'Settling Partner';
    }

    public function supportedCountries(): array
    {
        return ['BD'];
    }

    public function createOrder(OrderData $order): ShipmentResult
    {
        return new ShipmentResult(consignmentId: $this->getName().'-'.uniqid(), status: ShipmentStatus::Pending, raw: []);
    }

    public function getCodCollection(string $consignmentId): CodInfo
    {
        return new CodInfo(collectedAmount: self::$collectedAmount, status: self::$settledAt === null ? 'pending' : 'paid', settledAt: self::$settledAt, consignmentId: $consignmentId);
    }
}
