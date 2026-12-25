<?php

namespace Tests\Feature\Analytics;

use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Http\Controllers\Vendor\Analytics\OrderController;
use App\Http\Controllers\Vendor\Analytics\StoreOverviewController;
use App\Models\Seller;
use App\Services\New\Analytics\Vendor\VendorEarningsReportBuilder;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorReportCountsAndEarningsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    public function test_order_overview_counts_every_status_and_store_overview_counts_paid_orders_like_admin(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        $orders = DB::table('orders')
            ->where('seller_is', 'seller')
            ->where('seller_id', self::FIXTURE_SELLER_ID)
            ->whereBetween('created_at', ['2031-05-01 00:00:00', '2031-05-31 23:59:59']);
        $orderListCount = (clone $orders)->count();
        $paidOrderCount = (clone $orders)->whereNotIn('order_status', ['canceled', 'failed', 'returned'])->count();

        $orderOverview = $this->panel(seller: $seller, controller: OrderController::class);
        $storeOverview = $this->panel(seller: $seller, controller: StoreOverviewController::class);

        $this->assertSame(number_format($orderListCount), $orderOverview['kpis']['total']['value']);
        $this->assertSame($orderListCount, (int) array_sum(array_column($orderOverview['statusBuckets'], 'count')));
        $this->assertSame(number_format($paidOrderCount), array_column($storeOverview['kpis'], null, 'key')['orders']['value']);
    }

    public function test_a_paid_off_commission_due_is_not_counted_again_as_commission(): void
    {
        $this->seedVendorReportFixture(withLedger: true);
        $period = ['start' => Carbon::parse('2031-05-01'), 'end' => Carbon::parse('2031-05-31')->endOfDay()];
        $figures = app(VendorReportFigureBuilder::class);
        $before = $figures->earningFigures(sellerId: self::FIXTURE_SELLER_ID, from: $period['start'], to: $period['end'], module: null);

        $this->postVendorJournal(event: LedgerEvent::VENDOR_COMMISSION_DUE_PAID, sourceType: 'vendor_commission_due_payment', sourceId: 1, segment: null, lines: [[LedgerTag::COMMISSION, 555, 0]]);
        $this->postVendorJournal(event: LedgerEvent::AUCTION_COMMISSION_PAID, sourceType: 'auction_commission_payment', sourceId: 1, segment: 'auction', lines: [[LedgerTag::COMMISSION, 10.54, 0]]);
        $after = $figures->earningFigures(sellerId: self::FIXTURE_SELLER_ID, from: $period['start'], to: $period['end'], module: null);

        $this->assertEqualsWithDelta($before['components']['commission'], $after['components']['commission'], 0.001);
        $this->assertEqualsWithDelta($before['earnings'], $after['earnings'], 0.001);
    }

    public function test_an_order_canceled_after_delivery_is_not_a_settled_order(): void
    {
        $this->seedVendorReportFixture(withLedger: true);
        $period = ['start' => Carbon::parse('2031-05-01'), 'end' => Carbon::parse('2031-05-31')->endOfDay()];
        $builder = app(VendorEarningsReportBuilder::class);
        $orderId = self::FIXTURE_FIRST_ORDER_ID + 3;
        $this->postVendorJournal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: $orderId, segment: 'retail', lines: [[LedgerTag::GOODS, 0, 50]]);
        $earnings = ['source' => VendorReportFigureBuilder::SOURCE_LEDGER];

        $this->assertContains($orderId, $builder->deliveredOrderIds(sellerId: self::FIXTURE_SELLER_ID, earnings: $earnings, period: $period, module: null));

        $this->postVendorJournal(event: LedgerEvent::ORDER_CANCELLED_AFTER_DELIVERY, sourceType: 'order', sourceId: $orderId, segment: 'retail', lines: [[LedgerTag::GOODS, 50, 0]]);

        $this->assertNotContains($orderId, $builder->deliveredOrderIds(sellerId: self::FIXTURE_SELLER_ID, earnings: $earnings, period: $period, module: null));
    }

    public function test_a_reversed_delivery_journal_is_not_a_settled_order(): void
    {
        $this->seedVendorReportFixture(withLedger: true);
        $period = ['start' => Carbon::parse('2031-05-01'), 'end' => Carbon::parse('2031-05-31')->endOfDay()];
        $builder = app(VendorEarningsReportBuilder::class);
        $orderId = self::FIXTURE_FIRST_ORDER_ID + 3;
        $deliveredJournalId = $this->postVendorJournal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: $orderId, segment: 'retail', lines: [[LedgerTag::GOODS, 0, 50]]);
        $earnings = ['source' => VendorReportFigureBuilder::SOURCE_LEDGER];

        $this->assertContains($orderId, $builder->deliveredOrderIds(sellerId: self::FIXTURE_SELLER_ID, earnings: $earnings, period: $period, module: null));

        $reversalJournalId = $this->postVendorJournal(event: LedgerEvent::ORDER_DELIVERED.'.reversal', sourceType: 'order', sourceId: $orderId, segment: 'retail', lines: [[LedgerTag::GOODS, 50, 0]]);
        DB::table('ledger_journals')->where('id', $reversalJournalId)->update(['reversal_of_id' => $deliveredJournalId]);

        $this->assertNotContains($orderId, $builder->deliveredOrderIds(sellerId: self::FIXTURE_SELLER_ID, earnings: $earnings, period: $period, module: null));
    }

    public function test_top_products_show_the_catalog_name_in_the_panel_language_not_the_name_saved_at_checkout(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: true);
        DB::table('order_details')
            ->where('product_id', self::FIXTURE_PRODUCT_ID)
            ->update(['product_details' => DB::raw("JSON_SET(COALESCE(product_details, '{}'), '$.name', 'এডেলব্রক সিলিন্ডার হেড')")]);

        $names = array_column($this->panel(seller: $seller, controller: StoreOverviewController::class)['topProducts'], 'name');

        $this->assertContains('Report speaker', $names);
        $this->assertNotContains('এডেলব্রক সিলিন্ডার হেড', $names);
    }

    private function panel(Seller $seller, string $controller): array
    {
        $this->actingAs($seller, 'seller');
        session(['local' => 'en']);

        return $this->panelViewData(controllerClass: $controller, query: self::PERIOD);
    }

    private function postVendorJournal(string $event, string $sourceType, int $sourceId, ?string $segment, array $lines): int
    {
        $date = self::FIXTURE_CURRENT_DATE;
        $key = 'counts-earnings-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-COUNTS-'.Str::upper(Str::random(12)),
            'event' => $event,
            'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'occurred_at' => $date,
            'period' => Carbon::parse($date)->format('Y-m'),
            'segment' => $segment,
            'currency' => 'USD',
            'origin' => 'live',
            'created_at' => $date,
        ]);
        $accountId = DB::table('ledger_accounts')->where('code', LedgerAccount::PAYABLE_TO_VENDORS)->value('id');

        foreach ($lines as $lineNumber => [$tag, $debit, $credit]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId,
                'line_no' => $lineNumber + 1,
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'party_type' => LedgerAccount::PARTY_SELLER,
                'party_id' => (string) self::FIXTURE_SELLER_ID,
                'tag' => $tag,
                'segment' => $segment,
                'occurred_at' => $date,
                'period' => Carbon::parse($date)->format('Y-m'),
                'origin' => 'live',
            ]);
        }

        return $journalId;
    }
}
