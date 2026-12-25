<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Http\Controllers\Vendor\Analytics\ModulePerformanceController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class VendorModulePerformanceTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const FULL_MONEY = '/^-?\D*[\d,]+\.\d{2}\D*$/u';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        Cache::flush();
        session(['local' => 'en']);
        $this->actingAs($this->seedVendorReportFixture(withLedger: true), 'seller');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_return_rate_divides_returned_orders_by_delivered_and_returned_orders(): void
    {
        $data = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD);
        $retail = collect($data['returnRates'])->firstWhere('module', 'Retail');

        $this->assertSame('33.3%', $retail['value']);
        $this->assertSame('Returned 1 of 3 delivered orders', $retail['note']);
        $this->assertSame('33.3%', collect($data['comparison']['rows'])->firstWhere('key', BusinessModule::RETAIL)['return_rate']);
    }

    public function test_comparison_rows_show_full_sales_and_the_total_sums_returned_orders(): void
    {
        $comparison = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['comparison'];

        foreach ($comparison['rows'] as $row) {
            $this->assertMatchesRegularExpression(self::FULL_MONEY, $row['sales'], $row['key']);
        }

        $this->assertArrayNotHasKey('products', $comparison['total']);
        $this->assertSame('1', collect($comparison['rows'])->firstWhere('key', BusinessModule::RETAIL)['returned']);
        $this->assertSame(number_format(array_sum(array_map(fn (array $row): int => (int) str_replace(',', '', $row['returned']), $comparison['rows']))), $comparison['total']['returned']);
        $this->assertSame(number_format(array_sum(array_map(fn (array $row): int => (int) str_replace(',', '', $row['orders']), $comparison['rows']))), $comparison['total']['orders']);
    }

    public function test_card_money_lines_carry_the_full_amount_on_hover(): void
    {
        $cards = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD)['cards'];
        $retailLines = array_column(collect($cards)->firstWhere('key', BusinessModule::RETAIL)['lines'], null, 0);

        $this->assertMatchesRegularExpression(self::FULL_MONEY, $retailLines['My earnings'][2]);
        $this->assertMatchesRegularExpression(self::FULL_MONEY, $retailLines['Average order value'][2]);
        $this->assertNull($retailLines['Orders'][2]);
    }

    public function test_shares_add_up_to_a_hundred_and_negative_modules_are_left_out(): void
    {
        $data = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD);

        if (count($data['cards']) > 1) {
            $this->assertEqualsWithDelta(100.0, array_sum(array_column($data['shares'][0]['rows'], 'share')), 0.001);
        } else {
            $this->assertSame([], $data['shares']);
        }

        $shareCard = new ReflectionMethod(ModulePerformanceController::class, 'shareCard');
        $card = $shareCard->invoke(app(ModulePerformanceController::class), 'Share of earnings', [
            BusinessModule::RETAIL => ['earnings' => -50.0, 'previous_earnings' => 0.0],
            BusinessModule::WHOLESALE => ['earnings' => 200.0, 'previous_earnings' => 100.0],
        ], 'earnings', 'Negative note');
        $rows = array_column($card['rows'], null, 'key');

        $this->assertNull($rows[BusinessModule::RETAIL]['share']);
        $this->assertSame('—', $rows[BusinessModule::RETAIL]['share_label']);
        $this->assertSame(100.0, $rows[BusinessModule::WHOLESALE]['share']);
        $this->assertSame('Negative note', $card['note']);
    }

    public function test_auction_counts_ended_auctions_and_shows_no_returns(): void
    {
        $auctionRow = new ReflectionMethod(ModulePerformanceController::class, 'auctionRow');
        $row = $auctionRow->invoke(app(ModulePerformanceController::class), [
            'current' => ['sales' => 900.0, 'orders' => 3, 'listed' => 1, 'earnings' => 810.0, 'commission' => 90.0],
            'previous' => ['sales' => 0.0, 'orders' => 0, 'earnings' => 0.0],
            'outcomes' => ['unsold' => 2],
            'live_listings' => 4,
        ], 'Vintage watch');

        $this->assertSame(5, $row['ended']);
        $this->assertLessThanOrEqual($row['ended'], $row['orders']);
        $this->assertArrayNotHasKey('products', $row);
        $this->assertNull($row['returned']);
        $this->assertSame('Vintage watch', $row['top_product']);
    }

    public function test_the_auction_comparison_row_shows_zero_returns_instead_of_a_dash(): void
    {
        $comparison = new ReflectionMethod(ModulePerformanceController::class, 'comparison');
        $result = $comparison->invoke(app(ModulePerformanceController::class), [BusinessModule::AUCTION => [
            'is_auction' => true, 'orders' => 3, 'paid_orders' => 3, 'sales' => 900.0, 'previous_sales' => 0.0, 'commission' => 90.0, 'earnings' => 810.0,
            'returned' => null, 'delivered' => null, 'top_product' => 'Vintage watch',
        ]]);
        $row = $result['rows'][0];

        $this->assertSame('0', $row['returned']);
        $this->assertSame('0%', $row['return_rate']);
        $this->assertSame('0', $result['total']['returned']);
        $this->assertSame('0%', $result['total']['return_rate']);
    }

    public function test_the_module_switch_narrows_the_page_to_one_module(): void
    {
        $data = $this->panelViewData(controllerClass: ModulePerformanceController::class, query: self::PERIOD + ['business_module' => BusinessModule::RETAIL]);

        $this->assertSame([BusinessModule::RETAIL], array_column($data['comparison']['rows'], 'key'));
        $this->assertSame([BusinessModule::RETAIL], array_column($data['cards'], 'key'));
        $this->assertSame([], $data['shares']);
        $this->assertSame(BusinessModule::RETAIL, $data['filters']['business_module']);

        foreach ([BusinessModule::WHOLESALE, BusinessModule::AUCTION] as $module) {
            $this->withSession(['local' => 'en'])->get(route('vendor.analytics.module-performance', self::PERIOD + ['business_module' => $module]))->assertOk();
        }
    }

    public function test_the_page_and_its_export_render(): void
    {
        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.module-performance', self::PERIOD))
            ->assertOk()
            ->assertDontSee('Live listings')
            ->assertSee('Returned orders')
            ->assertSee('name="business_module"', false)
            ->assertSee('Returned 1 of 3 delivered orders');

        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.module-performance.export', self::PERIOD))->assertOk();
    }
}
