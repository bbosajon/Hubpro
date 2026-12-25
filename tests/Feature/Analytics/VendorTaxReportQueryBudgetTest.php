<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Models\Seller;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\TaxReportService;
use App\Traits\ComparablePeriodTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Models\OrderTax;
use Modules\Wholesale\app\Services\TaxReportService as WholesaleTaxReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxReportQueryBudgetTest extends TestCase
{
    use ComparablePeriodTrait;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const TAX_URL = 'api/v6/seller/reports/tax';

    private const WARM_QUERY_BUDGET = 30;

    private const POS_CURRENT_ORDER_ID = 99077190;

    private const POS_PREVIOUS_ORDER_ID = 99077191;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function reportQueries(): array
    {
        return [
            'all modules' => [[]],
            'retail' => [['business_module' => BusinessModule::RETAIL]],
            'wholesale' => [['business_module' => BusinessModule::WHOLESALE]],
            'this year' => [['period' => AnalyticsPeriod::THIS_YEAR]],
            'custom range' => [['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-04-01', 'to' => '2031-05-31']],
        ];
    }

    #[DataProvider('reportQueries')]
    public function test_the_tax_report_reads_each_source_once_and_stays_within_the_query_budget(array $query): void
    {
        $seller = $this->seedTaxReportFixture();
        $headers = $this->sellerHeaders(seller: $seller) + ['lang' => 'en'];

        [$cold, $coldQueries] = $this->countedTaxReport(headers: $headers, query: $query);
        [$warm, $warmQueries] = $this->countedTaxReport(headers: $headers, query: $query);

        $this->assertLessThanOrEqual(count($this->expectedModules(query: $query)), count(array_filter($coldQueries, fn (string $sql): bool => str_contains($sql, 'from `order_transactions`'))));
        $this->assertLessThanOrEqual(1, count(array_filter($coldQueries, fn (string $sql): bool => str_contains($sql, 'join `refund_requests`'))));
        $this->assertLessThanOrEqual(1, count(array_filter($coldQueries, fn (string $sql): bool => str_contains($sql, '`order_type` = ?') && str_contains($sql, 'from `orders`'))));
        $this->assertLessThanOrEqual(self::WARM_QUERY_BUDGET, count($warmQueries), implode("\n", $warmQueries));
        $this->assertSame($cold, $warm);
    }

    public function test_the_two_period_readers_return_what_one_read_per_period_returns(): void
    {
        $seller = $this->seedTaxReportFixture();
        $shopId = (int) DB::table('shops')->where('seller_id', $seller->id)->value('id');
        $last30Days = $this->resolveComparablePeriod(period: AnalyticsPeriod::LAST_30_DAYS);
        $custom = $this->resolveComparablePeriod(period: AnalyticsPeriod::CUSTOM, from: '2031-04-01', to: '2031-05-31');
        $sameWindowTwice = ['start' => $last30Days['start'], 'end' => $last30Days['end'], 'previous_start' => $last30Days['start'], 'previous_end' => $last30Days['end']];

        foreach ([$last30Days, $custom, $sameWindowTwice] as $period) {
            $windows = $this->comparableWindows(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end']);

            foreach ([app(TaxReportService::class), app(WholesaleTaxReportService::class)] as $taxReportService) {
                $batched = $taxReportService->getVendorSettledTaxRowsForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], shopId: $shopId, sellerId: $seller->id);

                foreach ($windows as $window => [$from, $to]) {
                    $this->assertSame(
                        array_column($taxReportService->getVendorTaxShopTransactions(from: $from, to: $to, shopId: $shopId)->map(fn (Model $transaction): array => ['order_id' => (int) $transaction->order_id, 'tax' => (float) $transaction->tax, 'order_amount' => (float) $transaction->order_amount, 'settled_at' => (string) $transaction->updated_at])->all(), null),
                        array_map(fn (array $row): array => ['order_id' => $row['order_id'], 'tax' => $row['tax'], 'order_amount' => $row['order_amount'], 'settled_at' => $row['settled_at']], $batched[$window]),
                    );
                }
            }

            $posOrders = app(OrderAnalyticsService::class)->getVendorPosOrdersForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], sellerId: $seller->id);
            $refunds = app(OrderDetailAnalyticsService::class)->getAcceptedRefundLineTaxForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], sellerId: $seller->id);

            foreach ($windows as $window => [$from, $to]) {
                $this->assertSame(
                    app(OrderAnalyticsService::class)->getVendorPosOrders(from: $from, to: $to, sellerId: $seller->id)->pluck('id')->all(),
                    $posOrders[$window]->pluck('id')->all(),
                );
                $this->assertSame(
                    app(OrderDetailAnalyticsService::class)->getAcceptedRefundLineTax(from: $from, to: $to, sellerId: $seller->id)[OrderDetailAnalyticsService::TAX_GROUP_TOTAL] ?? ['tax' => 0.0, 'orders' => 0, 'products' => 0],
                    $refunds[$window],
                );
            }
        }

        $this->assertNotEmpty($posOrders[AnalyticsPeriod::WINDOW_CURRENT]);
        $this->assertGreaterThan(0, $refunds[AnalyticsPeriod::WINDOW_CURRENT]['tax'] + $refunds[AnalyticsPeriod::WINDOW_CURRENT]['orders']);
    }

    public function test_an_order_tax_write_shows_on_the_next_view(): void
    {
        $seller = $this->seedTaxReportFixture();
        $headers = $this->sellerHeaders(seller: $seller) + ['lang' => 'en'];
        $collected = fn (): float => (float) collect($this->withHeaders($headers)->getJson(self::TAX_URL)->assertOk()->json('content.data.kpis'))->firstWhere('key', 'tax_collected')['value'];

        $before = $collected();
        OrderTax::query()->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->firstOrFail()->update(['tax_amount' => 15]);

        $this->assertEqualsWithDelta($before + 10, $collected(), 0.001);
    }

    private function seedTaxReportFixture(): Seller
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        foreach ([[self::POS_CURRENT_ORDER_ID, self::FIXTURE_CURRENT_DATE], [self::POS_PREVIOUS_ORDER_ID, self::FIXTURE_PREVIOUS_DATE]] as [$orderId, $date]) {
            DB::table('orders')->insert([
                'id' => $orderId,
                'customer_id' => 1,
                'is_guest' => 0,
                'seller_id' => $seller->id,
                'seller_is' => 'seller',
                'order_status' => 'delivered',
                'payment_status' => 'paid',
                'payment_method' => 'cash',
                'order_type' => 'POS',
                'order_amount' => 120,
                'total_tax_amount' => 6,
                'business_module' => BusinessModule::RETAIL,
                'created_at' => $date,
                'updated_at' => $date,
            ]);
        }

        return $seller;
    }

    private function countedTaxReport(array $headers, array $query): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $executed) use (&$queries): void {
            $queries[] = $executed->sql;
        });

        $data = $this->withHeaders($headers)
            ->getJson(self::TAX_URL.($query === [] ? '' : '?'.http_build_query($query)))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');

        return [$data, $queries];
    }

    private function expectedModules(array $query): array
    {
        return isset($query['business_module']) ? [$query['business_module']] : [BusinessModule::RETAIL, BusinessModule::WHOLESALE];
    }
}
