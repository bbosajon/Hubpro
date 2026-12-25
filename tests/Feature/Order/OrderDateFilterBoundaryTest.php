<?php

namespace Tests\Feature\Order;

use App\Http\Requests\Shared\Order\ListRequest;
use App\Services\New\OrderService;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrderDateFilterBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    private const NOW = '2026-06-15 12:00:00';

    private const CUSTOM_RANGE = ['2026-03-10', '2026-03-20'];

    private const BOUNDARY_TIMES = [
        '2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00',
        '2026-05-31 23:59:59', '2026-06-01 00:00:00', '2026-06-30 23:59:59', '2026-07-01 00:00:00',
        '2026-06-14 23:59:59', '2026-06-15 00:00:00', '2026-06-15 23:59:59', '2026-06-16 00:00:00',
        '2026-03-09 23:59:59', '2026-03-10 00:00:00', '2026-03-20 23:59:59', '2026-03-21 00:00:00',
    ];

    private array $orderIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::NOW);

        foreach (self::BOUNDARY_TIMES as $index => $createdAt) {
            $this->orderIds[] = (int) DB::table('orders')->insertGetId([
                'customer_id' => 1,
                'is_guest' => 0,
                'seller_id' => 1,
                'seller_is' => 'admin',
                'order_status' => OrderService::ORDER_STATUSES[$index % count(OrderService::ORDER_STATUSES)],
                'payment_status' => 'paid',
                'order_type' => 'default_type',
                'business_module' => 'retail',
                'order_amount' => 10,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }
    }

    public static function dateTypes(): array
    {
        return [
            'today' => [OrderService::DATE_TYPE_TODAY, 2],
            'this month' => [OrderService::DATE_TYPE_THIS_MONTH, 6],
            'this year' => [OrderService::DATE_TYPE_THIS_YEAR, 14],
            'custom range' => [OrderService::DATE_TYPE_CUSTOM, 2],
        ];
    }

    #[Test]
    #[DataProvider('dateTypes')]
    public function each_period_counts_the_same_boundary_orders_as_the_calendar_functions(string $dateType, int $expectedCount): void
    {
        $counts = app(OrderService::class)->getStatusCounts(filters: [
            OrderService::FILTER_DATE_TYPE => $dateType,
            OrderService::FILTER_DATE_RANGE => self::CUSTOM_RANGE,
            'id' => $this->orderIds,
        ]);

        $this->assertSame($expectedCount, array_sum($counts));
        $this->assertSame($this->calendarFunctionCounts(dateType: $dateType), $this->sorted(counts: $counts));
    }

    #[Test]
    #[DataProvider('dateTypes')]
    public function no_period_wraps_created_at_in_a_function(string $dateType): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(OrderService::class)->getStatusCounts(filters: [
            OrderService::FILTER_DATE_TYPE => $dateType,
            OrderService::FILTER_DATE_RANGE => self::CUSTOM_RANGE,
        ]);

        $statusCountQuery = collect(DB::getQueryLog())->pluck('query')->first(fn (string $query): bool => str_contains($query, 'count(*) as total'));
        DB::disableQueryLog();

        $this->assertNotNull($statusCountQuery);
        $this->assertDoesNotMatchRegularExpression('/\b(year|month|date)\(`created_at`\)/i', $statusCountQuery);
    }

    #[Test]
    public function an_unparsable_custom_range_is_ignored_instead_of_failing(): void
    {
        $counts = app(OrderService::class)->getStatusCounts(filters: [
            OrderService::FILTER_DATE_TYPE => OrderService::DATE_TYPE_CUSTOM,
            OrderService::FILTER_DATE_RANGE => ['x', 'not a date'],
            'id' => $this->orderIds,
        ]);

        $this->assertSame(count(self::BOUNDARY_TIMES), array_sum($counts));
    }

    #[Test]
    public function the_panel_order_list_request_refuses_a_range_that_is_not_a_date(): void
    {
        $rules = (new ListRequest)->rules();

        $this->assertTrue(Validator::make(['date_type' => 'custom_date', 'from' => 'x', 'to' => '2026-01-01'], $rules)->fails());
        $this->assertFalse(Validator::make(['date_type' => 'custom_date', 'from' => '2026-01-01', 'to' => '2026-01-31'], $rules)->fails());
    }

    private function calendarFunctionCounts(string $dateType): array
    {
        $query = DB::table('orders')->whereIn('id', $this->orderIds);

        match ($dateType) {
            OrderService::DATE_TYPE_TODAY => $query->whereDate('created_at', '2026-06-15'),
            OrderService::DATE_TYPE_THIS_MONTH => $query->whereMonth('created_at', 6)->whereYear('created_at', 2026),
            OrderService::DATE_TYPE_THIS_YEAR => $query->whereYear('created_at', 2026),
            OrderService::DATE_TYPE_CUSTOM => $query->whereDate('created_at', '>=', self::CUSTOM_RANGE[0])->whereDate('created_at', '<=', self::CUSTOM_RANGE[1]),
        };

        return $this->sorted(counts: $this->countByStatus(query: $query));
    }

    private function countByStatus(Builder $query): array
    {
        return $query->selectRaw('order_status, count(*) as total')->groupBy('order_status')->pluck('total', 'order_status')->map(fn ($total): int => (int) $total)->all();
    }

    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
