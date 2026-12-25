<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Vendor\Analytics\EarningsController;
use App\Http\Controllers\Vendor\Analytics\StoreOverviewController;
use App\Models\Seller;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorEarningsQaAnswersTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const CASH_ORDER_ID = 99077199;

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

    #[Test]
    public function the_commission_card_is_admin_commission_split_into_paid_and_owed_on_panel_and_app(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->fakeAuctionFigures(current: null, previous: null);
        $this->seedCashKeptOrder(goods: 200, commission: 20);
        DB::table('seller_wallets')->where('seller_id', $seller->id)->update(['commission_due' => 15]);

        $earnings = $this->panel(seller: $seller, controller: EarningsController::class);
        $card = $earnings['summary'][2];

        $this->assertSame('Admin commission', $card['label']);
        $this->assertSame('$145.00', $card['full_value']);
        $this->assertSame('Paid to admin $130.00 · Owed to admin $15.00', $card['note']);

        $overview = $this->panel(seller: $seller, controller: StoreOverviewController::class);
        $overviewCard = array_column($overview['kpis'], null, 'key')['expenses'];

        $this->assertSame('Admin commission', $overviewCard['label']);
        $this->assertSame('$145.00', $overviewCard['full_value']);
        $this->assertSame('Paid to admin $130.00 · Owed to admin $15.00', $overviewCard['note']);

        $appCard = array_column($this->sellerGet(seller: $seller, url: 'api/v6/seller/reports/earnings')->json('content.data.kpis'), null, 'key')['commission'];
        $this->assertSame('Admin commission', $appCard['label']);
        $this->assertEquals(['paid' => 130, 'owed' => 15], $appCard['split']);

        $appOverviewCard = array_column($this->sellerGet(seller: $seller, url: 'api/v6/seller/reports/overview')->json('content.data.kpis'), null, 'key')['commission'];
        $this->assertSame('Admin commission', $appOverviewCard['label']);
        $this->assertEquals(['paid' => 130, 'owed' => 15], $appOverviewCard['split']);
    }

    #[Test]
    public function owed_commission_never_passes_what_the_wallet_still_owes(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->fakeAuctionFigures(current: null, previous: null);
        $this->seedCashKeptOrder(goods: 200, commission: 20);
        DB::table('seller_wallets')->where('seller_id', $seller->id)->update(['commission_due' => 0]);

        $this->assertSame('Paid to admin $145.00 · Owed to admin $0.00', $this->panel(seller: $seller, controller: EarningsController::class)['summary'][2]['note']);
    }

    #[Test]
    public function every_earnings_calculation_row_and_you_keep_are_shares_of_order_sales(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->fakeAuctionFigures(current: null, previous: null);

        $earnings = $this->panel(seller: $seller, controller: EarningsController::class);
        $orderSales = (float) preg_replace('/[^0-9.\-]/', '', $earnings['summary'][1]['full_value']);
        $myEarnings = (float) preg_replace('/[^0-9.\-]/', '', $earnings['summary'][0]['full_value']);
        $itemSales = (float) preg_replace('/[^0-9.\-]/', '', $earnings['calculation']['rows'][0]['full_value']);
        $tax = (float) preg_replace('/[^0-9.\-]/', '', $earnings['calculation']['tax']['full_value']);

        $this->assertGreaterThan(0, $orderSales);
        $this->assertSame(number_format(round($itemSales / $orderSales * 100, 1), 1), $earnings['calculation']['rows'][0]['share']);
        $this->assertSame(number_format(round(($myEarnings - $tax) / $orderSales * 100, 1), 1), $earnings['calculation']['keep_rate']);

        $app = $this->sellerGet(seller: $seller, url: 'api/v6/seller/reports/earnings')->json('content.data.calculation');
        $this->assertSame($earnings['calculation']['keep_rate'], number_format($app['keep_rate'], 1));
    }

    #[Test]
    public function auction_earnings_are_added_to_my_earnings_so_the_module_rows_add_up_to_the_card(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->fakeAuctionFigures(current: null, previous: null);
        $withoutAuction = $this->panel(seller: $seller, controller: EarningsController::class);
        $this->fakeAuctionFigures(current: ['sales' => 300.0, 'commission' => 30.0, 'earnings' => 270.0, 'orders' => 1], previous: ['sales' => 0.0, 'commission' => 0.0, 'earnings' => 0.0, 'orders' => 0]);

        $withAuction = $this->panel(seller: $seller, controller: EarningsController::class);
        $money = fn (string $value): float => (float) preg_replace('/[^0-9.\-]/', '', $value);

        $this->assertSame($money($withoutAuction['summary'][0]['full_value']) + 270.0, $money($withAuction['summary'][0]['full_value']));
        $this->assertSame($money($withoutAuction['summary'][2]['full_value']) + 30.0, $money($withAuction['summary'][2]['full_value']));
        $this->assertSame($money($withoutAuction['summary'][1]['full_value']) + 300.0, $money($withAuction['summary'][1]['full_value']));
        $this->assertContains('Auction sales', array_column($withAuction['calculation']['rows'], 'label'));
        $this->assertContains('Auction commission', array_column($withAuction['calculation']['rows'], 'label'));
        $this->assertSame($withAuction['summary'][0]['full_value'], $withAuction['calculation']['total']['full_value']);
        $this->assertEqualsWithDelta($money($withAuction['summary'][0]['full_value']), array_sum(array_map(fn (array $row): float => $money($row['full_value']), $withAuction['byModule'])), 0.01);

        $app = $this->sellerGet(seller: $seller, url: 'api/v6/seller/reports/earnings')->json('content.data');
        $this->assertEqualsWithDelta($money($withAuction['summary'][0]['full_value']), (float) array_column($app['kpis'], null, 'key')['earnings']['value'], 0.01);
        $this->assertContains('auction_sales', array_column($app['calculation']['rows'], 'key'));

        $overview = $this->panel(seller: $seller, controller: StoreOverviewController::class);
        $this->assertSame($withAuction['summary'][0]['full_value'], array_column($overview['kpis'], null, 'key')['earnings']['full_value']);
    }

    #[Test]
    public function the_my_earnings_export_has_the_expected_title_filters_and_columns_on_both_tabs(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $this->actingAs($seller, 'seller');

        $earningRows = $this->exportRows(response: $this->withSession(['local' => 'en'])->get(route('vendor.analytics.earnings.export', self::PERIOD_QUERY)));
        $flat = array_map(fn (array $row): string => implode('|', array_filter(array_map('strval', $row), fn (string $cell): bool => $cell !== '')), $earningRows);

        $this->assertSame('Earnings report', $flat[0]);
        $this->assertSame("Filter Criteria -|Date range - 01 May 2031 – 31 May 2031\nModule - All modules\nSearch - N/A", $flat[1]);
        $this->assertSame('Serial|Order ID|Date|Module|Order amount|Commission|Delivery charge|My earning|Status', $flat[2]);

        $ledgerRows = $this->exportRows(response: $this->withSession(['local' => 'en'])->get(route('vendor.analytics.earnings.export', self::PERIOD_QUERY + ['status' => 'ledger'])));
        $ledgerFlat = array_map(fn (array $row): string => implode('|', array_filter(array_map('strval', $row), fn (string $cell): bool => $cell !== '')), $ledgerRows);

        $this->assertSame('Transaction report', $ledgerFlat[0]);
        $this->assertSame("Filter Criteria -|Date range - 01 May 2031 – 31 May 2031\nModule - All modules\nSearch - N/A", $ledgerFlat[1]);
    }

    private function exportRows($response): array
    {
        $response->assertOk();
        $this->assertStringContainsString('earning-details', (string) $response->headers->get('content-disposition'));

        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);
    }

    private function panel(Seller $seller, string $controller): array
    {
        $this->actingAs($seller, 'seller');
        session(['local' => 'en']);

        return $this->panelViewData(controllerClass: $controller, query: self::PERIOD_QUERY);
    }

    private function sellerGet(Seller $seller, string $url)
    {
        return $this->withHeaders($this->sellerHeaders(seller: $seller) + ['lang' => 'en'])->getJson($url.'?'.http_build_query(self::PERIOD_QUERY))->assertOk();
    }

    private function fakeAuctionFigures(?array $current, ?array $previous): void
    {
        if (! app(VendorReportFigureBuilder::class)->isAuctionAvailable()) {
            $this->markTestSkipped('Auction is not available in the vendor panel of the test database.');
        }

        Event::listen(AnalyticsModuleFiguresRequestedEvent::class, function (AnalyticsModuleFiguresRequestedEvent $event) use ($current, $previous): void {
            if ($event->sellerId === self::FIXTURE_SELLER_ID && $event->covers(businessModule: BusinessModule::AUCTION)) {
                $empty = ['sales' => 0.0, 'commission' => 0.0, 'earnings' => 0.0, 'orders' => 0];
                $event->addFigures(key: AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION, figures: [...($event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? []), 'current' => $current ?? $empty, 'previous' => $previous ?? $empty]);
            }
        });
    }

    private function seedCashKeptOrder(float $goods, float $commission): void
    {
        $date = self::FIXTURE_LATER_DATE;
        $key = 'qa-cash-kept-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-QA-'.Str::upper(Str::random(12)), 'event' => LedgerEvent::ORDER_DELIVERED, 'idempotency_key' => $key, 'payload_hash' => hash('sha256', $key),
            'source_type' => 'order', 'source_id' => self::CASH_ORDER_ID, 'occurred_at' => $date, 'period' => '2031-05', 'segment' => BusinessModule::RETAIL,
            'currency' => 'USD', 'origin' => 'live', 'created_at' => $date,
        ]);
        $accounts = DB::table('ledger_accounts')->whereIn('code', [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::CASH_HELD_BY_VENDORS])->pluck('id', 'code');
        $lines = [
            [LedgerAccount::CASH_HELD_BY_VENDORS, LedgerTag::ORDER_AMOUNT, $goods, 0],
            [LedgerAccount::PAYABLE_TO_VENDORS, LedgerTag::GOODS, 0, $goods],
            [LedgerAccount::PAYABLE_TO_VENDORS, LedgerTag::COMMISSION, $commission, 0],
        ];

        foreach ($lines as $index => [$account, $tag, $debit, $credit]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId, 'line_no' => $index + 1, 'account_id' => $accounts[$account], 'debit' => $debit, 'credit' => $credit,
                'party_type' => LedgerAccount::PARTY_SELLER, 'party_id' => (string) self::FIXTURE_SELLER_ID, 'tag' => $tag, 'segment' => BusinessModule::RETAIL,
                'occurred_at' => $date, 'period' => '2031-05', 'origin' => 'live',
            ]);
        }
    }
}
