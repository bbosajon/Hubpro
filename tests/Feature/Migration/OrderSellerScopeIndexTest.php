<?php

namespace Tests\Feature\Migration;

use App\Services\New\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderSellerScopeIndexTest extends TestCase
{
    private const INDEX = 'orders_scope_seller_index';

    public function test_the_seller_scope_index_covers_the_vendor_status_badge_columns(): void
    {
        $index = collect(Schema::getIndexes('orders'))->firstWhere('name', self::INDEX);

        $this->assertNotNull($index);
        $this->assertSame(['business_module', 'seller_id', 'order_status', 'seller_is'], $index['columns']);
    }

    public function test_the_vendor_pending_badge_count_can_use_the_seller_scope_index(): void
    {
        $plan = DB::selectOne(
            'EXPLAIN SELECT COUNT(*) FROM `orders` WHERE `business_module` = ? AND `order_status` = ? AND `seller_is` = ? AND `seller_id` = ?',
            ['retail', OrderService::STATUS_PENDING, OrderService::SELLER_IS_SELLER, 1],
        );

        $this->assertStringContainsString(self::INDEX, (string) $plan->possible_keys);
    }
}
