<?php

namespace Tests\Feature\Contract\Web;

use App\Enums\CacheGroup;
use App\Http\Controllers\Admin\DashboardController as AdminDashboard;
use App\Http\Controllers\Vendor\DashboardController as VendorDashboard;
use App\Http\Requests\Shared\Dashboard\StatisticsRequest;
use App\Models\BusinessSetting;
use App\Models\Seller;
use App\Services\Cache\AppCache;
use App\Services\DashboardChartService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionDailySummaryService;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

use function Illuminate\Support\defer;

class DashboardCacheContractTest extends ContractTestCase
{
    private function makeSeller(string $email): int
    {
        return DB::table('sellers')->insertGetId([
            'f_name' => 'Cache', 'l_name' => 'Vendor', 'email' => $email,
            'password' => bcrypt('x'), 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedCurrentYearSales(string $sellerIs, int $sellerId, int $amount): void
    {
        $date = now()->startOfYear()->addMonths(3)->format('Y-m-d H:i:s');
        DB::table('orders')->insert([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => $sellerId, 'seller_is' => $sellerIs,
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => $amount, 'created_at' => $date, 'updated_at' => $date,
        ]);
        DB::table('order_transactions')->insert([
            'seller_id' => $sellerId, 'seller_is' => $sellerIs, 'order_id' => 0, 'received_by' => 'seller',
            'status' => 'disburse', 'order_amount' => $amount,
            'seller_amount' => $amount * 0.9, 'admin_commission' => $amount * 0.1,
            'created_at' => $date, 'updated_at' => $date,
        ]);
        app(OrderDailySummaryService::class)->refreshDays(days: [$date]);
        app(OrderTransactionDailySummaryService::class)->refreshDays(days: [$date]);
    }

    /** @return array{0: mixed, 1: int} */
    private function countQueries(Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $value = $read();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$value, $queries];
    }

    #[Test]
    public function admin_year_chart_cache_is_populated_and_reused(): void
    {
        $this->seedCurrentYearSales('admin', 1, 1000);
        Cache::flush();

        app(AdminDashboard::class)->index(Request::create('/', 'GET'), null);

        [$charts, $queries] = $this->countQueries(fn (): array => app(DashboardChartService::class)->getCachedAdminYearCharts());

        $this->assertSame(0, $queries, 'Admin index() must populate the year-chart cache.');
        $this->assertCount(5, $charts, 'Cached chart bundle must hold all 5 series.');
        $this->assertCount(12, $charts['inHouseEarning'], 'Each series must have 12 month buckets.');
    }

    #[Test]
    public function chart_cache_hit_serves_zero_queries_and_a_reports_rotation_rebuilds_it(): void
    {
        $this->seedCurrentYearSales('admin', 1, 1000);
        Cache::flush();

        $chart = app(DashboardChartService::class);

        [$miss, $missQueries] = $this->countQueries(fn (): array => $chart->getCachedAdminYearCharts());
        [$hit, $hitQueries] = $this->countQueries(fn (): array => $chart->getCachedAdminYearCharts());

        AppCache::forgetGroup(CacheGroup::REPORTS);

        [$afterRotation, $afterRotationQueries] = $this->countQueries(fn (): array => $chart->getCachedAdminYearCharts());
        [$rebuilt, $rebuiltReadQueries] = $this->countQueries(fn (): array => $chart->getCachedAdminYearCharts());

        $this->assertGreaterThan(0, $missQueries, 'Cold chart build must issue queries.');
        $this->assertSame(0, $hitQueries, 'A cache hit must issue zero queries.');
        $this->assertEquals($miss, $hit, 'Cached value must equal freshly computed value.');
        $this->assertEquals($chart->getAdminYearCharts(), $hit);
        $this->assertGreaterThan(0, $afterRotationQueries, 'The first read after a reports rotation must rebuild the charts.');
        $this->assertEquals($chart->getAdminYearCharts(), $afterRotation);
        $this->assertCount(0, defer());
        $this->assertSame(0, $rebuiltReadQueries, 'The rebuilt charts must be served from the cache.');
        $this->assertEquals($chart->getAdminYearCharts(), $rebuilt);
    }

    #[Test]
    public function a_new_default_currency_never_reads_the_charts_cached_for_the_old_one(): void
    {
        $this->seedCurrentYearSales('admin', 1, 1000);
        Cache::flush();

        $chart = app(DashboardChartService::class);
        $chart->getCachedAdminYearCharts();

        $otherCurrencyId = DB::table('currencies')->where('id', '!=', getWebConfig(name: 'system_default_currency'))->value('id');
        $this->assertNotNull($otherCurrencyId, 'The seeded database must hold a second currency.');

        BusinessSetting::query()->updateOrCreate(['type' => 'system_default_currency'], ['value' => $otherCurrencyId]);
        RequestMemo::forgetPrefixed(prefix: 'web-config:');
        RequestMemo::flush();
        session()->forget(['default', 'usd']);
        $this->assertEquals($otherCurrencyId, getWebConfig(name: 'system_default_currency'));
        usdToDefaultCurrency(amount: 0);

        [, $queries] = $this->countQueries(fn (): array => $chart->getCachedAdminYearCharts());

        $this->assertGreaterThan(0, $queries, 'Charts must be keyed by the default currency.');
    }

    #[Test]
    public function admin_ajax_chart_endpoints_cache_per_range(): void
    {
        $this->seedCurrentYearSales('admin', 1, 1000);
        $this->seedCurrentYearSales('seller', 5, 2000);
        Cache::flush();
        $controller = app(AdminDashboard::class);
        $chart = app(DashboardChartService::class);

        $orderResp = $controller->getOrderStatistics(StatisticsRequest::create('/', 'GET', ['type' => 'yearEarn']));
        $earnResp = $controller->getEarningStatistics(StatisticsRequest::create('/', 'GET', ['type' => 'MonthEarn']));

        $this->assertSame(200, $orderResp->getStatusCode());
        $this->assertSame(200, $earnResp->getStatusCode());
        $this->assertSame(0, $this->countQueries(fn (): array => $chart->getCachedAdminOrderStatistics(dateType: 'yearEarn'))[1], 'Order-stats AJAX must cache per range.');
        $this->assertSame(0, $this->countQueries(fn (): array => $chart->getCachedAdminEarningStatistics(dateType: 'MonthEarn'))[1], 'Earning-stats AJAX must cache per range.');
        $this->assertGreaterThan(0, $this->countQueries(fn (): array => $chart->getCachedAdminOrderStatistics(dateType: 'MonthEarn'))[1]);
    }

    #[Test]
    public function admin_realtime_activities_returns_sql_count_payload(): void
    {
        $resp = app(AdminDashboard::class)->getRealTimeActivities();
        $this->assertSame(200, $resp->getStatusCode());
        $body = json_decode($resp->getContent(), true);
        foreach (['new_order_count', 'restockProductCount', 'newMessagesExist'] as $key) {
            $this->assertArrayHasKey($key, $body, "Real-time payload missing {$key}.");
        }
        $this->assertIsInt($body['new_order_count']);
    }

    #[Test]
    public function vendor_chart_cache_is_namespaced_per_seller_and_isolated(): void
    {
        $a = $this->makeSeller('cache.a@example.test');
        $b = $this->makeSeller('cache.b@example.test');
        DB::table('seller_wallets')->insert([
            ['seller_id' => $a, 'created_at' => now(), 'updated_at' => now()],
            ['seller_id' => $b, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->seedCurrentYearSales('seller', $a, 1000);
        $this->seedCurrentYearSales('seller', $b, 5000);
        Cache::flush();

        $controller = app(VendorDashboard::class);

        $this->actingAs(Seller::find($a), 'seller');
        $controller->index(Request::create('/', 'GET'), null);
        $this->actingAs(Seller::find($b), 'seller');
        $controller->index(Request::create('/', 'GET'), null);

        $chart = app(DashboardChartService::class);
        [$chartsA, $queriesA] = $this->countQueries(fn (): array => $chart->getCachedVendorYearCharts(vendorId: $a));
        [$chartsB, $queriesB] = $this->countQueries(fn (): array => $chart->getCachedVendorYearCharts(vendorId: $b));

        $this->assertSame(0, $queriesA + $queriesB, 'Vendor index() must cache each seller\'s charts.');

        $sumA = array_sum($chartsA['vendorEarning']);
        $sumB = array_sum($chartsB['vendorEarning']);
        $this->assertGreaterThan(0, $sumA);
        $this->assertGreaterThan(0, $sumB);
        $this->assertNotEqualsWithDelta($sumA, $sumB, 0.01, 'Seller A and B chart caches must differ (no cross-vendor bleed).');
        $this->assertGreaterThan($sumA, $sumB);

        $orderService = app(OrderService::class);
        $this->assertSame(0, $this->countQueries(fn (): array => $orderService->getCachedStatusCountsForSeller(sellerId: $a, dateType: 'overall'))[1]);
        $this->assertSame(0, $this->countQueries(fn (): array => $orderService->getCachedStatusCountsForSeller(sellerId: $b, dateType: 'overall'))[1]);
    }

    #[Test]
    public function vendor_earning_ajax_caches_with_seller_id_in_key(): void
    {
        $a = $this->makeSeller('cache.earn.a@example.test');
        $b = $this->makeSeller('cache.earn.b@example.test');
        $this->seedCurrentYearSales('seller', $a, 1000);
        $this->seedCurrentYearSales('seller', $b, 5000);
        Cache::flush();
        $controller = app(VendorDashboard::class);

        $this->actingAs(Seller::find($a), 'seller');
        $respA = $controller->getEarningStatistics(StatisticsRequest::create('/', 'GET', ['type' => 'yearEarn']));
        $this->actingAs(Seller::find($b), 'seller');
        $respB = $controller->getEarningStatistics(StatisticsRequest::create('/', 'GET', ['type' => 'yearEarn']));

        $this->assertSame(200, $respA->getStatusCode());
        $this->assertSame(200, $respB->getStatusCode());
        $chart = app(DashboardChartService::class);
        [$earningA, $queriesA] = $this->countQueries(fn (): array => $chart->getCachedVendorEarningStatistics(vendorId: $a, dateType: 'yearEarn'));
        [$earningB, $queriesB] = $this->countQueries(fn (): array => $chart->getCachedVendorEarningStatistics(vendorId: $b, dateType: 'yearEarn'));

        $this->assertSame(0, $queriesA + $queriesB, 'Vendor earning AJAX must cache per seller.');
        $this->assertNotEquals($earningA, $earningB, 'Per-seller earning caches must not be identical.');
    }

    #[Test]
    public function vendor_realtime_activities_is_seller_scoped_payload(): void
    {
        $a = $this->makeSeller('cache.rt@example.test');
        $this->actingAs(Seller::find($a), 'seller');
        $resp = app(VendorDashboard::class)->getRealTimeActivities();
        $this->assertSame(200, $resp->getStatusCode());
        $body = json_decode($resp->getContent(), true);
        $this->assertArrayHasKey('new_order_count', $body);
        $this->assertIsInt($body['new_order_count']);
    }
}
