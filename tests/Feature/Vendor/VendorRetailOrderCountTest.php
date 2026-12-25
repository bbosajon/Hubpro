<?php

namespace Tests\Feature\Vendor;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorRetailOrderCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 987654401;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_vendor_order_count_leaves_out_pos_orders_like_the_order_tab(): void
    {
        $this->placeOrder(orderType: OrderService::ORDER_TYPE_DEFAULT);
        $this->placeOrder(orderType: OrderService::ORDER_TYPE_DEFAULT);
        $this->placeOrder(orderType: 'POS');

        $service = app(OrderService::class);

        $this->assertSame(2, $service->getCountsBySeller(sellerIds: [self::SELLER_ID])[self::SELLER_ID]);
        $this->assertSame(2, $service->count(filters: [
            'seller_id' => self::SELLER_ID,
            'seller_is' => OrderService::SELLER_IS_SELLER,
            'order_type' => [OrderService::ORDER_TYPE_DEFAULT],
        ]));
    }

    private function placeOrder(string $orderType): void
    {
        (new Order)->forceFill([
            'customer_id' => 0,
            'seller_id' => self::SELLER_ID,
            'seller_is' => OrderService::SELLER_IS_SELLER,
            'business_module' => BusinessModule::RETAIL,
            'order_type' => $orderType,
            'order_status' => 'pending',
            'order_amount' => 10,
        ])->save();
    }
}
