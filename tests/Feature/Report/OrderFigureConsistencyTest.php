<?php

namespace Tests\Feature\Report;

use App\Enums\CacheGroup;
use App\Models\OrderTransaction;
use App\Services\Cache\AppCache;
use App\Services\New\OrderDetailsRewardsService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderFigureConsistencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CACHE_KEY = 'order-figure-consistency';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_refund_takes_back_only_loyalty_points_that_were_credited(): void
    {
        RequestMemo::remember(key: 'web-config:value:loyalty_point_status', resolver: fn (): int => 1);
        $orderDetailId = (int) DB::table('order_details')->max('id') + random_int(100000, 900000);
        DB::table('order_details_rewards')->insert([
            'order_id' => 1,
            'order_details_id' => $orderDetailId,
            'reward_type' => OrderDetailsRewardsService::REWARD_TYPE_LOYALTY_POINT,
            'reward_amount' => 40,
            'reward_delivered' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $rewardsService = app(OrderDetailsRewardsService::class);

        $this->assertSame(0, $rewardsService->getLoyaltyPointForOrderDetail(orderDetailId: $orderDetailId));

        DB::table('order_details_rewards')->where('order_details_id', $orderDetailId)->update(['reward_delivered' => 1]);

        $this->assertSame(40, $rewardsService->getLoyaltyPointForOrderDetail(orderDetailId: $orderDetailId));
    }

    public function test_a_transaction_write_drops_the_cached_report_figures(): void
    {
        $transaction = $this->requireFixture(OrderTransaction::query()->orderBy('id')->first(), 'order transaction');
        AppCache::put(group: CacheGroup::REPORTS, key: self::CACHE_KEY, value: 'stale figures');

        $transaction->forceFill(['admin_commission' => (float) $transaction->admin_commission + 1])->save();

        $this->assertNull(AppCache::get(group: CacheGroup::REPORTS, key: self::CACHE_KEY));
    }
}
