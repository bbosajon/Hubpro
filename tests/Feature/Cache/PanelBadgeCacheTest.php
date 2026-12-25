<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Seller;
use App\Services\New\OrderService;
use App\View\Composers\Admin\RetailSidebarComposer as AdminRetailSidebarComposer;
use App\View\Composers\Vendor\RetailSidebarComposer as VendorRetailSidebarComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PanelBadgeCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function two_vendors_get_their_own_badge_keys_and_counts(): void
    {
        $vendorAId = $this->createSeller(email: 'panel.badge.a@example.test');
        $vendorBId = $this->createSeller(email: 'panel.badge.b@example.test');

        $this->createOrder(sellerId: $vendorAId, status: OrderService::STATUS_PENDING);
        $this->createOrder(sellerId: $vendorAId, status: OrderService::STATUS_PENDING);
        $this->createOrder(sellerId: $vendorBId, status: OrderService::STATUS_DELIVERED);

        $vendorAData = $this->composeVendorSidebar(sellerId: $vendorAId);
        $vendorBData = $this->composeVendorSidebar(sellerId: $vendorBId);

        $this->assertSame([OrderService::STATUS_PENDING => 2], $vendorAData['sidebarVendorOrderCounts']);
        $this->assertSame([OrderService::STATUS_DELIVERED => 1], $vendorBData['sidebarVendorOrderCounts']);
        $this->assertSame(2, $vendorAData['sidebarVendorTotalOrders']);
        $this->assertSame(1, $vendorBData['sidebarVendorTotalOrders']);
        $this->assertSame($vendorAData['sidebarVendorOrderCounts'], $this->composeVendorSidebar(sellerId: $vendorAId)['sidebarVendorOrderCounts']);
    }

    #[Test]
    public function a_second_admin_page_view_runs_no_badge_queries(): void
    {
        $this->composeAdminSidebar();
        $firstPendingCount = app(OrderService::class)->getCachedPanelPendingBadgeCount(businessModule: BusinessModule::RETAIL);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $secondView = $this->composeAdminSidebar();
        $secondPendingCount = app(OrderService::class)->getCachedPanelPendingBadgeCount(businessModule: BusinessModule::RETAIL);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queryCount);
        $this->assertSame($firstPendingCount, $secondPendingCount);
        $this->assertArrayHasKey('in_house', $secondView['sidebarRetailProductCounts']);
    }

    #[Test]
    public function a_new_order_shows_on_the_badge_once_the_panel_ttl_expires(): void
    {
        $sellerId = $this->createSeller(email: 'panel.badge.ttl@example.test');
        $orderService = app(OrderService::class);

        $this->assertSame(0, $orderService->getCachedPanelPendingBadgeCount(businessModule: BusinessModule::RETAIL, sellerId: $sellerId));

        $this->createOrder(sellerId: $sellerId, status: OrderService::STATUS_PENDING);

        $this->assertSame(0, $orderService->getCachedPanelPendingBadgeCount(businessModule: BusinessModule::RETAIL, sellerId: $sellerId));

        $this->travel(CacheGroup::ttl(CacheGroup::PANEL) + 1)->seconds();

        $this->assertSame(1, $orderService->getCachedPanelPendingBadgeCount(businessModule: BusinessModule::RETAIL, sellerId: $sellerId));
    }

    private function composeVendorSidebar(int $sellerId): array
    {
        $this->actingAs(Seller::query()->find($sellerId), 'seller');

        return $this->captureComposedData(composer: $this->app->build(VendorRetailSidebarComposer::class));
    }

    private function composeAdminSidebar(): array
    {
        return $this->captureComposedData(composer: $this->app->build(AdminRetailSidebarComposer::class));
    }

    private function captureComposedData(object $composer): array
    {
        $captured = [];
        $view = Mockery::mock(View::class);
        $view->shouldReceive('with')->andReturnUsing(function (array $data) use (&$captured, $view): View {
            $captured = $data;

            return $view;
        });

        $composer->compose($view);

        return $captured;
    }

    private function createSeller(string $email): int
    {
        return (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Panel', 'l_name' => 'Badge', 'email' => $email,
            'password' => bcrypt('x'), 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createOrder(int $sellerId, string $status): void
    {
        DB::table('orders')->insert([
            'business_module' => BusinessModule::RETAIL, 'customer_id' => 1, 'is_guest' => 0,
            'seller_id' => $sellerId, 'seller_is' => OrderService::SELLER_IS_SELLER, 'order_type' => OrderService::ORDER_TYPE_DEFAULT,
            'order_status' => $status, 'payment_status' => OrderService::PAYMENT_STATUS_PAID, 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
