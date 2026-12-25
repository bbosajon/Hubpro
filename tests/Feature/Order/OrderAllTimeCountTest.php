<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\OrderDailySummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class OrderAllTimeCountTest extends TestCase
{
    use DatabaseTransactions;

    private const SELLER_ID = 987654331;

    private const OTHER_SELLER_ID = 987654332;

    private const QUIET_SELLER_ID = 987654333;

    public function test_all_time_counts_add_summarised_days_to_the_live_rest(): void
    {
        $service = app(OrderDailySummaryService::class);
        $pastDay = Carbon::today()->subDays(3);

        $this->placeOrder(sellerId: self::SELLER_ID, createdAt: $pastDay->copy()->addHours(2));
        $this->placeOrder(sellerId: self::SELLER_ID, createdAt: Carbon::now());
        $this->placeOrder(sellerId: self::SELLER_ID, createdAt: $pastDay->copy()->subDays(2), businessModule: BusinessModule::WHOLESALE);
        $this->placeOrder(sellerId: 1, createdAt: $pastDay->copy()->addHour(), sellerIs: 'admin');
        $service->refreshDays(days: [$pastDay->toDateString(), $pastDay->copy()->subDay()->toDateString()]);

        $this->assertCountsMatchLiveOrders();

        DB::table('order_daily_summaries')->where('summary_date', $pastDay->toDateString())->delete();

        $this->assertCountsMatchLiveOrders();
    }

    public function test_an_order_edited_on_a_summarised_day_is_counted_once(): void
    {
        $pastDay = Carbon::today()->subDays(5);
        $order = $this->placeOrder(sellerId: self::SELLER_ID, createdAt: $pastDay->copy()->addHours(3));
        app(OrderDailySummaryService::class)->refreshDays(days: [$pastDay->toDateString()]);

        $order->update(['seller_id' => self::OTHER_SELLER_ID]);

        $this->assertSame(0, app(OrderDailySummaryService::class)->countOrders(filters: $this->vendorFilters(sellerId: self::SELLER_ID)));
        $this->assertSame(1, app(OrderDailySummaryService::class)->countOrders(filters: $this->vendorFilters(sellerId: self::OTHER_SELLER_ID)));
        $this->assertCountsMatchLiveOrders();
    }

    public function test_seller_counts_ignore_seller_is_like_the_seller_orders_relation(): void
    {
        $pastDay = Carbon::today()->subDays(2);
        $this->placeOrder(sellerId: self::SELLER_ID, createdAt: $pastDay);
        $this->placeOrder(sellerId: self::SELLER_ID, createdAt: Carbon::now(), sellerIs: 'admin');
        app(OrderDailySummaryService::class)->refreshDays(days: [$pastDay->toDateString()]);

        $counts = app(OrderDailySummaryService::class)->countOrdersBySellers(
            sellerIds: [self::SELLER_ID, self::QUIET_SELLER_ID],
            filters: ['business_module' => BusinessModule::RETAIL],
        );

        $this->assertSame([self::SELLER_ID => 2, self::QUIET_SELLER_ID => 0], $counts);
        $this->assertSame([], app(OrderDailySummaryService::class)->countOrdersBySellers(sellerIds: [], filters: []));
    }

    private function assertCountsMatchLiveOrders(): void
    {
        $service = app(OrderDailySummaryService::class);

        foreach ([
            ['business_module' => BusinessModule::RETAIL, 'seller_is' => 'admin'],
            $this->vendorFilters(sellerId: self::SELLER_ID),
            $this->vendorFilters(sellerId: self::OTHER_SELLER_ID),
            ['seller_id' => self::SELLER_ID],
        ] as $filters) {
            $this->assertSame(DB::table('orders')->where($filters)->count(), $service->countOrders(filters: $filters), json_encode($filters));
        }

        $sellerIds = [1, self::SELLER_ID, self::OTHER_SELLER_ID, self::QUIET_SELLER_ID];
        $live = DB::table('orders')
            ->where('business_module', BusinessModule::RETAIL)
            ->whereIn('seller_id', $sellerIds)
            ->groupBy('seller_id')
            ->pluck(DB::raw('COUNT(*)'), 'seller_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        $this->assertSame(
            array_map(fn (int $sellerId): int => $live[$sellerId] ?? 0, array_combine($sellerIds, $sellerIds)),
            $service->countOrdersBySellers(sellerIds: $sellerIds, filters: ['business_module' => BusinessModule::RETAIL]),
        );
    }

    /** @return array<string, int|string> */
    private function vendorFilters(int $sellerId): array
    {
        return ['business_module' => BusinessModule::RETAIL, 'seller_is' => 'seller', 'seller_id' => $sellerId];
    }

    private function placeOrder(int $sellerId, Carbon $createdAt, string $sellerIs = 'seller', string $businessModule = BusinessModule::RETAIL): Order
    {
        $order = new Order;
        $order->forceFill([
            'customer_id' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'business_module' => $businessModule,
            'order_status' => 'pending',
            'order_amount' => 10,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $order;
    }
}
