<?php

namespace Tests\Feature\Report;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\EarningReportService;
use App\Services\New\OrderDailySummaryService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\EarningReportService as WholesaleEarningReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class VendorEarningSummaryFiguresTest extends TestCase
{
    use DatabaseTransactions;

    private const FIRST_SELLER_ID = 990051;

    private const SECOND_SELLER_ID = 990052;

    private const PAST_DAYS = ['2001-05-10', '2001-05-11'];

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public static function businessModules(): array
    {
        return ['retail' => [BusinessModule::RETAIL], 'wholesale' => [BusinessModule::WHOLESALE]];
    }

    #[DataProvider('businessModules')]
    public function test_summarised_vendor_earning_figures_equal_the_figures_read_from_orders(string $businessModule): void
    {
        $this->seedEarningEdgeCases(businessModule: $businessModule);
        $period = $this->periodFrom(day: self::PAST_DAYS[0], businessModule: $businessModule);
        $analytics = app(OrderDailySummaryAnalyticsService::class);

        $bySeller = $analytics->getVendorEarningAmountsBySeller(from: $period['start'], to: $period['end'], businessModule: $businessModule);
        $byBucket = $analytics->getVendorEarningAmountsByBucket(from: $period['start'], to: $period['end'], createdAtBucketExpression: $period['bucket_expression'], businessModule: $businessModule);
        $salesTotal = $analytics->getVendorSalesTotal(from: $period['start'], to: $period['end'], businessModule: $businessModule);

        $liveBySeller = $this->liveFigures(method: 'getVendorOrderAmountsBySeller', period: $period, businessModule: $businessModule);
        $this->assertTrue($liveBySeller->has(self::FIRST_SELLER_ID) && $liveBySeller->has(self::SECOND_SELLER_ID));
        $this->assertSame($this->normalised(rows: $liveBySeller), $this->normalised(rows: $bySeller));
        $this->assertSame($this->normalised(rows: $this->liveFigures(method: 'getVendorOrderAmountsByBucket', period: $period, businessModule: $businessModule)), $this->normalised(rows: $byBucket));
        $this->assertEqualsWithDelta($this->liveSalesTotal(period: $period, businessModule: $businessModule), $salesTotal, 0.000001);
    }

    public function test_the_vendor_list_keeps_the_latest_ordering_vendor_first(): void
    {
        $this->seedEarningEdgeCases(businessModule: BusinessModule::RETAIL);
        $period = $this->periodFrom(day: self::PAST_DAYS[0], businessModule: BusinessModule::RETAIL);

        $sellerIds = app(OrderDailySummaryAnalyticsService::class)
            ->getVendorEarningAmountsBySeller(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL)
            ->keys()
            ->intersect([self::FIRST_SELLER_ID, self::SECOND_SELLER_ID])
            ->values()
            ->all();

        $this->assertSame([self::FIRST_SELLER_ID, self::SECOND_SELLER_ID], $sellerIds, 'The first vendor has the later order (today), so it is listed first.');
    }

    public function test_past_days_are_read_from_the_summary_and_only_today_from_orders(): void
    {
        $this->seedEarningEdgeCases(businessModule: BusinessModule::RETAIL);
        $period = $this->periodFrom(day: self::PAST_DAYS[0], businessModule: BusinessModule::RETAIL);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        app(OrderDailySummaryAnalyticsService::class)->getVendorEarningAmountsBySeller(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL);

        $figureQuery = collect($queries)->first(fn (string $sql): bool => str_contains($sql, 'SUM(vendor_borne_discount)'));
        $this->assertNotNull($figureQuery, 'The vendor figures must read the summarised days from order_daily_summaries.');
        $this->assertStringContainsString('from `order_daily_summaries`', $figureQuery);
        $this->assertStringContainsString('from `orders`', $figureQuery, 'Days that are not summarised yet, such as today, are read from orders in the same query.');
    }

    public function test_a_status_change_on_a_summarised_day_shows_on_the_next_read(): void
    {
        $orderIds = $this->seedEarningEdgeCases(businessModule: BusinessModule::RETAIL);
        $period = $this->periodFrom(day: self::PAST_DAYS[0], businessModule: BusinessModule::RETAIL);
        $analytics = app(OrderDailySummaryAnalyticsService::class);
        $before = (float) $analytics->getVendorEarningAmountsBySeller(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL)->get(self::SECOND_SELLER_ID)->vendor_earning;

        DB::table('orders')->where('id', $orderIds['second_seller_past'])->update(['order_status' => 'canceled']);
        app(OrderDailySummaryService::class)->refreshDays(days: self::PAST_DAYS);
        AppCache::forgetAll();

        $after = $analytics->getVendorEarningAmountsBySeller(from: $period['start'], to: $period['end'], businessModule: BusinessModule::RETAIL)->get(self::SECOND_SELLER_ID);

        $this->assertEqualsWithDelta(120.0, $before, 0.000001);
        $this->assertNull($after, 'The second vendor had only that delivered order in the period.');
    }

    private function seedEarningEdgeCases(string $businessModule): array
    {
        $today = Carbon::now()->startOfMinute()->format('Y-m-d H:i:s');
        $orderIds = [
            'first_seller_past' => $this->order(attributes: [
                'seller_id' => self::FIRST_SELLER_ID, 'business_module' => $businessModule, 'created_at' => self::PAST_DAYS[0].' 09:00:00',
                'order_amount' => 200, 'admin_commission' => 20, 'shipping_cost' => 15, 'total_tax_amount' => 5, 'refer_and_earn_discount' => 3,
                'discount_type' => 'coupon_discount', 'coupon_discount_bearer' => 'seller', 'discount_amount' => 8,
                'is_shipping_free' => 1, 'free_delivery_bearer' => 'seller', 'extra_discount' => 4,
                'shipping_responsibility' => 'sellerwise_shipping', 'delivery_type' => 'self_delivery', 'deliveryman_charge' => 6,
            ]),
            'first_seller_inhouse_coupon' => $this->order(attributes: [
                'seller_id' => self::FIRST_SELLER_ID, 'business_module' => $businessModule, 'created_at' => self::PAST_DAYS[1].' 18:30:00',
                'order_amount' => 90, 'admin_commission' => 9, 'shipping_cost' => 10, 'discount_type' => 'coupon_discount',
                'coupon_discount_bearer' => 'inhouse', 'discount_amount' => 7, 'is_shipping_free' => 0, 'shipping_responsibility' => 'inhouse_shipping',
            ]),
            'second_seller_past' => $this->order(attributes: [
                'seller_id' => self::SECOND_SELLER_ID, 'business_module' => $businessModule, 'created_at' => self::PAST_DAYS[1].' 08:00:00',
                'order_amount' => 120, 'admin_commission' => 12, 'shipping_cost' => 0, 'shipping_responsibility' => null, 'order_type' => 'POS',
            ]),
            'second_seller_pending' => $this->order(attributes: [
                'seller_id' => self::SECOND_SELLER_ID, 'business_module' => $businessModule, 'created_at' => self::PAST_DAYS[1].' 10:00:00',
                'order_status' => 'pending', 'order_amount' => 999,
            ]),
            'admin_free_delivery' => $this->order(attributes: [
                'seller_is' => 'admin', 'seller_id' => 1, 'business_module' => $businessModule, 'created_at' => self::PAST_DAYS[0].' 11:00:00',
                'order_amount' => 70, 'is_shipping_free' => 1, 'free_delivery_bearer' => 'seller', 'extra_discount' => 2,
            ]),
            'first_seller_today' => $this->order(attributes: [
                'seller_id' => self::FIRST_SELLER_ID, 'business_module' => $businessModule, 'created_at' => $today,
                'order_amount' => 55, 'admin_commission' => 5, 'shipping_cost' => 3, 'is_shipping_free' => 2, 'free_delivery_bearer' => 'admin',
                'extra_discount' => 1, 'shipping_responsibility' => 'sellerwise_shipping',
            ]),
        ];

        app(OrderDailySummaryService::class)->refreshDays(days: self::PAST_DAYS);

        return $orderIds;
    }

    private function order(array $attributes): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'customer_id' => 1, 'is_guest' => 0, 'seller_is' => 'seller', 'order_status' => 'delivered', 'payment_status' => 'paid',
            'order_type' => 'default_type', 'order_amount' => 100, 'updated_at' => $attributes['created_at'],
        ]);
    }

    private function periodFrom(string $day, string $businessModule): array
    {
        $earningReportService = $this->earningReportService(businessModule: $businessModule);

        return $earningReportService->getAdminEarningPeriod(dateType: EarningReportService::DATE_TYPE_CUSTOM, from: $day, to: Carbon::today()->format('Y-m-d'));
    }

    private function earningReportService(string $businessModule): EarningReportService
    {
        return $businessModule === BusinessModule::WHOLESALE
            ? app(WholesaleEarningReportService::class)
            : app(EarningReportService::class);
    }

    private function liveFigures(string $method, array $period, string $businessModule): Collection
    {
        return (new ReflectionMethod(EarningReportService::class, $method))->invoke($this->earningReportService(businessModule: $businessModule), $period);
    }

    private function liveSalesTotal(array $period, string $businessModule): float
    {
        return (float) $this->liveFigures(method: 'getVendorOrderAmountsBySeller', period: $period, businessModule: $businessModule)->sum('vendor_earning');
    }

    private function normalised(Collection $rows): array
    {
        return $rows
            ->map(fn (object $row): array => array_map(fn (mixed $value): float|string => is_numeric($value) ? round((float) $value, 6) : (string) $value, (array) $row))
            ->sortKeys()
            ->all();
    }
}
