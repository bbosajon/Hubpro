<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\Tests\CourierTestCase;

class TrackingCodeLookupTest extends CourierTestCase
{
    use DatabaseTransactions;

    private const ORDER = '9100001';

    private const OTHER_ORDER = '9100002';

    private const UNSHIPPED_ORDER = '9100003';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasColumn('courier_shipments', 'superseded_at')) {
            $this->markTestSkipped('The courier shipments table is not migrated.');
        }

        CourierShipment::query()->whereIn('host_order_reference', [self::ORDER, self::OTHER_ORDER, self::UNSHIPPED_ORDER])->delete();
    }

    public function test_active_shipments_return_their_tracking_code_and_consignment_id_per_host_order_in_one_query(): void
    {
        $this->createShipment(hostOrderReference: self::ORDER, consignmentId: 'CN-1', trackingCode: ' TRK-1 ');
        $this->createShipment(hostOrderReference: self::OTHER_ORDER, consignmentId: 'CN-2', trackingCode: null);

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'courier_shipments')) {
                $queries++;
            }
        });

        $codes = $this->courier()->getTrackingCodesForHostOrders(hostOrderReferences: [(int) self::ORDER, self::OTHER_ORDER, self::UNSHIPPED_ORDER]);

        $this->assertSame(1, $queries);
        $this->assertSame(['TRK-1', 'CN-1'], $codes[self::ORDER]);
        $this->assertSame(['CN-2'], $codes[self::OTHER_ORDER]);
        $this->assertArrayNotHasKey(self::UNSHIPPED_ORDER, $codes);
    }

    public function test_a_superseded_shipment_contributes_no_code(): void
    {
        $this->createShipment(hostOrderReference: self::ORDER, consignmentId: 'CN-OLD', trackingCode: 'TRK-OLD', supersededAt: now());
        $this->createShipment(hostOrderReference: self::ORDER, consignmentId: 'CN-NEW', trackingCode: 'CN-NEW');

        $this->assertSame([self::ORDER => ['CN-NEW']], $this->courier()->getTrackingCodesForHostOrders(hostOrderReferences: [self::ORDER]));
    }

    public function test_no_host_order_runs_no_query(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertSame([], $this->courier()->getTrackingCodesForHostOrders(hostOrderReferences: []));
        $this->assertSame(0, $queries);
    }

    private function createShipment(string $hostOrderReference, string $consignmentId, ?string $trackingCode, mixed $supersededAt = null): void
    {
        CourierShipment::query()->create([
            'owner_type' => CourierOwner::TYPE_PLATFORM,
            'owner_id' => 0,
            'business_module' => CourierOwner::BUSINESS_MODULE_RETAIL,
            'provider' => 'redx',
            'consignment_id' => $consignmentId,
            'host_order_reference' => $hostOrderReference,
            'tracking_code' => $trackingCode,
            'status' => ShipmentStatus::Pending,
            'superseded_at' => $supersededAt,
        ]);
    }

    private function courier(): CourierService
    {
        return $this->app->make(CourierService::class);
    }
}
