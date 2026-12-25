<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use App\Services\New\RefundRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeniedProductBadgeCountTest extends TestCase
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
    public function denying_a_vendor_product_updates_the_denied_badge_at_once_and_it_matches_the_denied_list(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->value('id'), 'a vendor');
        $productId = $this->insertVendorProduct(sellerId: $sellerId);
        $service = app(ProductRetailService::class);

        $adminDeniedBefore = $service->getCachedPanelBadgeCounts()[ProductService::REQUEST_STATE_DENIED];
        $vendorDeniedBefore = $service->getCachedPanelBadgeCounts(sellerId: $sellerId)[ProductService::REQUEST_STATE_DENIED];

        $service->deny(id: $productId, deniedNote: 'Missing images');

        $adminCounts = $service->getCachedPanelBadgeCounts();
        $deniedListTotal = $service->getList(
            dataLimit: 1,
            filters: $service->listFilters(state: ProductService::REQUEST_STATE_DENIED, addedBy: ProductService::ADDED_BY_SELLER),
        )->total();

        $this->assertSame($adminDeniedBefore + 1, $adminCounts[ProductService::REQUEST_STATE_DENIED]);
        $this->assertSame($vendorDeniedBefore + 1, $service->getCachedPanelBadgeCounts(sellerId: $sellerId)[ProductService::REQUEST_STATE_DENIED]);
        $this->assertSame($deniedListTotal, $adminCounts[ProductService::REQUEST_STATE_DENIED]);
    }

    #[Test]
    public function approving_a_denied_vendor_product_takes_it_off_the_denied_badge_at_once(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->value('id'), 'a vendor');
        $productId = $this->insertVendorProduct(sellerId: $sellerId, requestStatus: ProductService::REQUEST_STATUS_DENIED);
        $service = app(ProductRetailService::class);

        $deniedBefore = $service->getCachedPanelBadgeCounts()[ProductService::REQUEST_STATE_DENIED];

        $service->updateRequestStatus(id: $productId, requestStatus: ProductService::REQUEST_STATUS_APPROVED);

        $this->assertSame($deniedBefore - 1, $service->getCachedPanelBadgeCounts()[ProductService::REQUEST_STATE_DENIED]);
    }

    #[Test]
    public function an_order_or_refund_status_change_updates_the_sidebar_badges_at_once(): void
    {
        $order = $this->requireFixture(Order::query()->businessModule(BusinessModule::RETAIL)->where('order_status', OrderService::STATUS_PENDING)->first(), 'a pending retail order');
        $orderService = app(OrderService::class);
        $pendingBefore = $orderService->getCachedPanelBadgeCounts()[OrderService::STATUS_PENDING] ?? 0;

        $order->update(['order_status' => OrderService::STATUS_CONFIRMED]);

        $this->assertSame($pendingBefore - 1, $orderService->getCachedPanelBadgeCounts()[OrderService::STATUS_PENDING] ?? 0);

        $refund = $this->requireFixture(RefundRequest::query()->where('status', RefundRequestService::STATUS_PENDING)->first(), 'a pending refund request');
        $refundService = app(RefundRequestService::class);
        $pendingRefundsBefore = $refundService->getCachedPanelBadgeCounts()[RefundRequestService::STATUS_PENDING] ?? 0;

        $refund->update(['status' => RefundRequestService::STATUS_REJECTED]);

        $this->assertLessThan($pendingRefundsBefore, $refundService->getCachedPanelBadgeCounts()[RefundRequestService::STATUS_PENDING] ?? 0);
    }

    private function insertVendorProduct(int $sellerId, int $requestStatus = ProductService::REQUEST_STATUS_PENDING): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => $sellerId,
            'name' => 'Denied badge probe '.uniqid(),
            'slug' => 'denied-badge-probe-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => $requestStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
