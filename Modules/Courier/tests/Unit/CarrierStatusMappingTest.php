<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentCodRemitted;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Models\CourierWebhookLog;
use Modules\Courier\CourierProviders\AramexProvider;
use Modules\Courier\CourierProviders\DelhiveryProvider;
use Modules\Courier\CourierProviders\DhlProvider;
use Modules\Courier\CourierProviders\TcsProvider;
use Modules\Courier\Tests\Concerns\CourierWebhookFixtures;
use Modules\Courier\Tests\CourierTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
class CarrierStatusMappingTest extends CourierTestCase
{
    use CourierWebhookFixtures;

    private const PATHAO_INTEGRATION_HEADER = 'X-Pathao-Merchant-Webhook-Integration-Secret';

    private const PATHAO_INTEGRATION_SECRET = 'f3992ecc-59da-4cbe-a049-a13da2018d51';

    private const REPLACEMENT_CONSIGNMENT = 'CN-7001-CLONE';

    private const COD_AMOUNT = 250;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rebuildCourierTables();
        $this->runCourierUpdateStep(step: 'addCodRemittanceColumns');

        Http::preventStrayRequests();
        Http::fake();
        Event::fake([ShipmentStatusUpdated::class, ShipmentCodRemitted::class]);
    }

    public function test_pathao_registration_is_answered_with_pathaos_integration_secret_even_before_configuration(): void
    {
        $this->postWebhook('pathao', ['event' => 'webhook_integration'])
            ->assertStatus(202)
            ->assertHeader(self::PATHAO_INTEGRATION_HEADER, self::PATHAO_INTEGRATION_SECRET);

        $this->assertSame(0, CourierWebhookLog::query()->count());
    }

    public function test_every_pathao_status_reply_carries_the_integration_secret_not_the_merchant_secret(): void
    {
        $this->configure('pathao', ['webhook_secret' => self::SECRET]);
        $this->recordShipment('pathao');

        $this->postPathao(['event' => 'order.delivered'])
            ->assertStatus(202)
            ->assertHeader(self::PATHAO_INTEGRATION_HEADER, self::PATHAO_INTEGRATION_SECRET);
    }

    public static function pathaoStatuses(): array
    {
        return [
            'legacy pickup name' => [['order_status' => 'Pickup'], ShipmentStatus::PickedUp],
            'legacy return name' => [['order_status' => 'Return'], ShipmentStatus::Returned],
            'legacy slug wins over name' => [['order_status' => 'Received at Last Mile HUB', 'order_status_slug' => 'Received_at_Last_Mile_Hub'], ShipmentStatus::AtHub],
            'returned to merchant' => [['event' => 'order.returned-to-merchant'], ShipmentStatus::Returned],
            'return in transit' => [['event' => 'order.return-in-transit'], ShipmentStatus::ReturnInitiated],
            'partial delivery is not a delivery' => [['event' => 'order.partial-delivery'], ShipmentStatus::PartialDelivered],
            'exchange changes nothing' => [['event' => 'order.exchanged'], ShipmentStatus::Pending],
        ];
    }

    #[DataProvider('pathaoStatuses')]
    public function test_pathao_documented_statuses_map_to_the_shipment_status(array $payload, ShipmentStatus $expected): void
    {
        $this->configure('pathao', ['webhook_secret' => self::SECRET]);
        $shipment = $this->recordShipment('pathao');

        $this->postPathao($payload)->assertStatus(202);

        $this->assertSame($expected, $shipment->fresh()->status);
    }

    public function test_pathao_payment_invoice_records_the_stored_cash_on_delivery_amount_once(): void
    {
        $this->configure('pathao', ['webhook_secret' => self::SECRET]);
        $shipment = $this->recordDeliveredCodShipment('pathao');

        $this->postPathao(['event' => 'order.paid', 'invoice_id' => '121224IBW19790'])->assertStatus(202);
        $this->postPathao(['event' => 'order.paid', 'invoice_id' => '121224IBW19790'])->assertStatus(202);

        $this->assertSame((float) self::COD_AMOUNT, (float) $shipment->fresh()->cod_remitted_amount);
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        Event::assertDispatchedTimes(ShipmentCodRemitted::class, 1);
    }

    public function test_a_redx_partial_delivery_is_not_recorded_as_a_full_delivery(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('redx');

        $this->postWebhook('redx', ['tracking_number' => self::CONSIGNMENT, 'status' => 'delivered', 'delivery_type' => 'partial-delivery'], query: ['token' => self::SECRET])->assertOk();

        $this->assertSame(ShipmentStatus::PartialDelivered, $shipment->fresh()->status);
    }

    public function test_redx_paid_records_the_cash_on_delivery_remittance(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordDeliveredCodShipment('redx');

        $this->postWebhook('redx', ['tracking_number' => self::CONSIGNMENT, 'status' => 'paid', 'timestamp' => '2026-11-04T09:00:00.000Z'], query: ['token' => self::SECRET])->assertOk();

        $this->assertSame((float) self::COD_AMOUNT, (float) $shipment->fresh()->cod_remitted_amount);
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
    }

    public static function shiprocketStatuses(): array
    {
        return [
            'undelivered by code' => [['shipment_status_id' => 21, 'shipment_status' => 'UNDELIVERED'], ShipmentStatus::OnHold],
            'undelivered by label only' => [['current_status' => 'UNDELIVERED'], ShipmentStatus::OnHold],
            'partial delivery' => [['shipment_status_id' => 23, 'shipment_status' => 'PARTIAL_DELIVERED'], ShipmentStatus::PartialDelivered],
            'returned to origin' => [['shipment_status_id' => 10, 'shipment_status' => 'RTO DELIVERED'], ShipmentStatus::Returned],
            'cancellation only requested' => [['shipment_status_id' => 16, 'shipment_status' => 'CANCELLATION REQUESTED'], ShipmentStatus::Pending],
            'delivered' => [['shipment_status_id' => 7, 'shipment_status' => 'DELIVERED'], ShipmentStatus::Delivered],
            'latest scan code' => [['current_status' => 'IN TRANSIT', 'scans' => [['sr-status' => '18', 'sr-status-label' => 'IN TRANSIT'], ['sr-status' => '17', 'sr-status-label' => 'OUT FOR DELIVERY']]], ShipmentStatus::OutForDelivery],
        ];
    }

    #[DataProvider('shiprocketStatuses')]
    public function test_shiprocket_maps_its_official_status_codes(array $payload, ShipmentStatus $expected): void
    {
        $this->configure('shiprocket', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('shiprocket');

        $this->postWebhook('shiprocket', ['awb' => self::CONSIGNMENT, ...$payload], headers: ['x-api-key' => self::SECRET])->assertOk();

        $this->assertSame($expected, $shipment->fresh()->status);
    }

    public function test_a_lalamove_cancellation_by_lalamove_support_does_not_cancel_the_order(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->signedLalamovePayload(eventType: 'ORDER_STATUS_CHANGED', data: [
            'order' => ['orderId' => self::CONSIGNMENT, 'previousStatus' => 'ON_GOING', 'status' => 'CANCELED', 'cancelParty' => 'LALAMOVE_CUSTOMER_SUPPORT'],
            'updatedAt' => '2026-04-01T15:10.00Z',
        ]))->assertOk();

        $this->assertSame(ShipmentStatus::OnHold, $shipment->fresh()->status);
        Event::assertDispatched(ShipmentStatusUpdated::class, fn (ShipmentStatusUpdated $event): bool => $event->status === ShipmentStatus::OnHold);
    }

    public function test_a_lalamove_replaced_order_moves_the_shipment_onto_the_new_order_id(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->signedLalamovePayload(eventType: 'ORDER_REPLACED', data: [
            'order' => ['orderId' => self::REPLACEMENT_CONSIGNMENT],
            'prevOrderId' => self::CONSIGNMENT,
            'updatedAt' => '2026-04-01T15:12.00Z',
        ]))->assertOk();

        $this->assertSame(self::REPLACEMENT_CONSIGNMENT, $shipment->fresh()->consignment_id);

        $this->postWebhook('lalamove', $this->signedLalamovePayload(eventType: 'ORDER_STATUS_CHANGED', data: [
            'order' => ['orderId' => self::REPLACEMENT_CONSIGNMENT, 'previousStatus' => 'PICKED_UP', 'status' => 'COMPLETED'],
            'updatedAt' => '2026-04-01T16:00.00Z',
        ]))->assertOk();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
    }

    public static function pullOnlyStatuses(): array
    {
        return [
            'dhl delivered damaged' => [DhlProvider::class, 'mapStatus', ['DD'], ShipmentStatus::Delivered],
            'dhl shipment information received' => [DhlProvider::class, 'mapStatus', ['SD'], ShipmentStatus::Pending],
            'dhl not home' => [DhlProvider::class, 'mapStatus', ['NH'], ShipmentStatus::OnHold],
            'dhl partial delivery' => [DhlProvider::class, 'mapStatus', ['PD'], ShipmentStatus::PartialDelivered],
            'aramex delivered' => [AramexProvider::class, 'mapStatus', ['SH005'], ShipmentStatus::Delivered],
            'aramex unable to deliver' => [AramexProvider::class, 'mapStatus', ['SH157'], ShipmentStatus::OnHold],
            'aramex postal hand-off is not a delivery' => [AramexProvider::class, 'mapStatus', ['SH007'], ShipmentStatus::Unknown],
            'tcs undelivered text' => [TcsProvider::class, 'mapStatusText', ['Undelivered'], ShipmentStatus::OnHold],
            'tcs not delivered text' => [TcsProvider::class, 'mapStatusText', ['Shipment not delivered'], ShipmentStatus::OnHold],
            'tcs delivered text' => [TcsProvider::class, 'mapStatusText', ['Shipment Delivered'], ShipmentStatus::Delivered],
            'delhivery return to origin' => [DelhiveryProvider::class, 'mapStatus', ['RTO', 'RTO'], ShipmentStatus::Returned],
        ];
    }

    #[DataProvider('pullOnlyStatuses')]
    public function test_status_lookups_map_the_documented_carrier_codes(string $driverClass, string $method, array $arguments, ShipmentStatus $expected): void
    {
        $driver = $this->app->make($driverClass);

        $this->assertSame($expected, (fn (): ShipmentStatus => $this->{$method}(...$arguments))->call($driver));
    }

    private function postPathao(array $payload): TestResponse
    {
        return $this->postWebhook('pathao', [
            'consignment_id' => self::CONSIGNMENT,
            'merchant_order_id' => self::ORDER,
            'timestamp' => '2026-11-04T03:00:00+00:00',
            'updated_at' => '2026-11-04 09:00:00',
            ...$payload,
        ], headers: ['X-PATHAO-Signature' => self::SECRET]);
    }

    private function recordDeliveredCodShipment(string $provider): CourierShipment
    {
        $shipment = $this->recordShipment($provider);
        $shipment->update(['status' => ShipmentStatus::Delivered, 'cod_amount' => self::COD_AMOUNT]);

        return $shipment;
    }
}
