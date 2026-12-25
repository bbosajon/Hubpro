<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Seller;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\BusinessSettingService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Courier\app\Events\ShipmentDispatched;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class OrderTrackingCodeSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const ORDER_TYPE = 'orders';

    private const PROVIDER = 'redx';

    private const OTHER_PROVIDER = 'pathao';

    private const PROVIDER_LABEL = 'RedX';

    private const OTHER_PROVIDER_LABEL = 'Pathao';

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_LOCALE = 'en';

    private const CODE_TERM_RANK = 0;

    private string $trackingCode;

    private string $consignmentId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! class_exists(ShipmentDispatched::class) || courierService() === null) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);

        $suffix = (string) random_int(100000, 999999);
        $this->trackingCode = 'ZQXTRK'.$suffix;
        $this->consignmentId = 'ZQXCN-'.$suffix;
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION],
            data: ['value' => AdvancedSearchRecordService::INDEX_VERSION],
        );
    }

    public function test_a_dispatched_shipment_makes_the_order_findable_by_its_tracking_code_and_consignment_id(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $order = $this->createOrder(seller: $owner);

        $this->dispatchShipment(order: $order, provider: self::PROVIDER, providerLabel: self::PROVIDER_LABEL, consignmentId: $this->consignmentId, trackingCode: $this->trackingCode);

        $adminUri = $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $order->id]);
        $vendorUri = $this->relativeRoute(name: 'vendor.retail.orders.details', parameters: ['id' => $order->id]);

        foreach ([$this->trackingCode, $this->consignmentId] as $code) {
            $this->assertContains($adminUri, $this->orderUris(response: $this->adminSearch(keyword: $code)), 'Code: '.$code);
            $this->assertContains($vendorUri, $this->orderUris(response: $this->vendorSearch(seller: $owner, keyword: $code)), 'Code: '.$code);
            $this->assertNotContains($vendorUri, $this->orderUris(response: $this->vendorSearch(seller: $otherVendor, keyword: $code)), 'Code: '.$code);
        }

        $foreignOrder = $this->createOrder(seller: $otherVendor);
        $foreignCode = 'ZQXFRN'.random_int(100000, 999999);
        $this->dispatchShipment(order: $foreignOrder, provider: self::PROVIDER, providerLabel: self::PROVIDER_LABEL, consignmentId: $foreignCode, trackingCode: null);

        $this->assertNotContains(
            $this->relativeRoute(name: 'vendor.retail.orders.details', parameters: ['id' => $foreignOrder->id]),
            $this->orderUris(response: $this->vendorSearch(seller: $owner, keyword: $foreignCode)),
        );
        $this->assertContains(
            $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $foreignOrder->id]),
            $this->orderUris(response: $this->adminSearch(keyword: $foreignCode)),
        );
    }

    public function test_the_tracking_code_matches_at_code_rank(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $order = $this->createOrder(seller: $owner);
        $this->dispatchShipment(order: $order, provider: self::PROVIDER, providerLabel: self::PROVIDER_LABEL, consignmentId: $this->consignmentId, trackingCode: $this->trackingCode);

        $ranks = collect(app(AdvancedSearchRecordService::class)->getMatchingRecords(keyword: $this->consignmentId, recordTypes: [self::ORDER_TYPE], isTokenIndexReady: true))
            ->pluck('title_rank', 'record_id');

        $this->assertSame(self::CODE_TERM_RANK, (int) $ranks[$order->id]);
    }

    public function test_a_replaced_shipment_keeps_only_the_active_shipment_codes_searchable(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $order = $this->createOrder(seller: $owner);
        $this->dispatchShipment(order: $order, provider: self::PROVIDER, providerLabel: self::PROVIDER_LABEL, consignmentId: $this->consignmentId, trackingCode: $this->trackingCode);

        DB::table('courier_shipments')->where('host_order_reference', (string) $order->id)->update(['superseded_at' => now()]);
        $replacementCode = 'ZQXNEW'.random_int(100000, 999999);
        $this->dispatchShipment(order: $order, provider: self::OTHER_PROVIDER, providerLabel: self::OTHER_PROVIDER_LABEL, consignmentId: $replacementCode, trackingCode: null);

        $searchText = (string) $this->orderRecord(order: $order)?->search_text;
        $this->assertStringContainsString(Str::lower($replacementCode), $searchText);
        $this->assertStringNotContainsString(Str::lower($this->consignmentId), $searchText);
        $this->assertStringNotContainsString(Str::lower($this->trackingCode), $searchText);
    }

    public function test_without_the_courier_addon_the_order_is_still_indexed_without_codes(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $order = $this->createOrder(seller: $owner);
        $this->insertShipment(order: $order, provider: self::PROVIDER, consignmentId: $this->consignmentId, trackingCode: $this->trackingCode);
        $this->app->offsetUnset(CourierService::class);

        $this->indexAdvancedSearchRecord(modelClass: Order::class, id: $order->id);

        $searchText = (string) $this->orderRecord(order: $order)?->search_text;
        $this->assertStringContainsString('zzc'.$order->id, $searchText);
        $this->assertStringNotContainsString(Str::lower($this->trackingCode), $searchText);
        $this->assertNotContains(
            $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $order->id]),
            $this->orderUris(response: $this->adminSearch(keyword: $this->trackingCode)),
        );
    }

    private function dispatchShipment(Order $order, string $provider, string $providerLabel, string $consignmentId, ?string $trackingCode): void
    {
        $this->insertShipment(order: $order, provider: $provider, consignmentId: $consignmentId, trackingCode: $trackingCode);

        event(new ShipmentDispatched(
            hostOrderReference: (string) $order->id,
            provider: $provider,
            providerLabel: $providerLabel,
            consignmentId: $consignmentId,
            trackingCode: $trackingCode,
        ));
    }

    private function insertShipment(Order $order, string $provider, string $consignmentId, ?string $trackingCode): void
    {
        DB::table('courier_shipments')->insert([
            'owner_type' => CourierOwner::TYPE_PLATFORM,
            'owner_id' => 0,
            'business_module' => CourierOwner::BUSINESS_MODULE_RETAIL,
            'provider' => $provider,
            'consignment_id' => $consignmentId,
            'host_order_reference' => (string) $order->id,
            'tracking_code' => $trackingCode,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createOrder(Seller $seller): Order
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $id = DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'customer_type' => 'customer',
            'is_guest' => 0,
            'seller_is' => OrderService::SELLER_IS_SELLER,
            'seller_id' => $seller->id,
            'business_module' => BusinessModule::RETAIL,
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => 'unpaid',
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Order::class, id: $id);

        return Order::query()->findOrFail($id);
    }

    private function orderRecord(Order $order): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', self::ORDER_TYPE)->where('record_id', $order->id)->first();
    }

    private function adminSearch(string $keyword): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => self::ORDER_TYPE]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller, string $keyword): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('vendor.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => self::ORDER_TYPE]))
            ->assertOk();
    }

    private function orderUris(TestResponse $response): array
    {
        return collect($response->json('result'))->flatten(depth: 1)->where('type', self::ORDER_TYPE)->pluck('uri')->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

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
