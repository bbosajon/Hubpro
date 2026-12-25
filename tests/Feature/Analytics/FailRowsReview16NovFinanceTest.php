<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Http\Controllers\Admin\Analytics\EarningsOverviewController;
use App\Http\Controllers\Admin\Analytics\ProfitLossOverviewController;
use App\Http\Controllers\Vendor\Analytics\EarningsController as VendorEarningsController;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsReview16NovFinanceTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OCCURRED_AT = '2099-05-10 10:00:00';

    private const EARNING_SOURCE_ID = '9331101';

    private const EXPENSE_SOURCE_ID = '9331102';

    private const EXPENSE_TRANSACTION_REF = 'TXN9331102';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
        $this->journal(sourceId: self::EARNING_SOURCE_ID, transactionRef: null, lines: [
            [LedgerAccount::CASH_HELD_BY_VENDORS, 100, 0, null],
            [LedgerAccount::COMMISSION_REVENUE, 0, 72.5, null],
            [LedgerAccount::PAYABLE_TO_VENDORS, 0, 27.5, 1],
        ]);
        $this->journal(sourceId: self::EXPENSE_SOURCE_ID, transactionRef: self::EXPENSE_TRANSACTION_REF, lines: [
            [LedgerAccount::PLATFORM_COUPON_DISCOUNTS, 12, 0, null],
            [LedgerAccount::CASH_HELD_BY_VENDORS, 0, 12, null],
        ]);
    }

    #[Test]
    public function a_wildcard_search_on_the_journal_list_matches_nothing_while_a_real_value_still_matches(): void
    {
        $service = app(LedgerReportService::class);

        foreach (['%', '_'] as $wildcard) {
            $this->assertSame(0, $service->getJournalList(from: $this->periodStart(), to: $this->periodEnd(), searchValue: $wildcard)->total(), $wildcard);
        }

        $this->assertSame(1, $service->getJournalList(from: $this->periodStart(), to: $this->periodEnd(), searchValue: self::EARNING_SOURCE_ID)->total());
        $this->assertSame(1, $service->getJournalList(from: $this->periodStart(), to: $this->periodEnd(), searchValue: self::EXPENSE_TRANSACTION_REF)->total());
    }

    #[Test]
    public function a_wildcard_search_on_the_earning_list_matches_nothing_while_a_real_value_still_matches(): void
    {
        $service = app(LedgerReportService::class);

        foreach (['%', '_'] as $wildcard) {
            $this->assertSame(0, $service->getEarningJournalList(from: $this->periodStart(), to: $this->periodEnd(), businessModule: null, scope: LedgerReportService::EARNING_SCOPE_ALL, searchValue: $wildcard)->total(), $wildcard);
        }

        $this->assertSame(1, $service->getEarningJournalList(from: $this->periodStart(), to: $this->periodEnd(), businessModule: null, scope: LedgerReportService::EARNING_SCOPE_ALL, searchValue: self::EARNING_SOURCE_ID)->total());
    }

    #[Test]
    public function a_wildcard_search_on_the_expense_lines_matches_nothing_while_a_real_value_still_matches(): void
    {
        $service = app(LedgerReportService::class);

        foreach (['%', '_'] as $wildcard) {
            $this->assertSame(0, $service->getExpenseLines(from: $this->periodStart(), to: $this->periodEnd(), businessModule: null, searchValue: $wildcard)->total(), $wildcard);
        }

        $this->assertSame(1, $service->getExpenseLines(from: $this->periodStart(), to: $this->periodEnd(), businessModule: null, searchValue: self::EXPENSE_SOURCE_ID)->total());
        $this->assertSame(1, $service->getExpenseLines(from: $this->periodStart(), to: $this->periodEnd(), businessModule: null, searchValue: self::EXPENSE_TRANSACTION_REF)->total());
    }

    #[Test]
    public function a_wildcard_search_on_the_outbox_matches_only_a_literal_wildcard(): void
    {
        $outboxId = (int) DB::table('ledger_outbox')->insertGetId([
            'observer' => 'test',
            'event' => LedgerEvent::ORDER_DELIVERED,
            'source_id' => self::EARNING_SOURCE_ID,
            'idempotency_key' => 'test-'.Str::uuid(),
            'payload' => '{}',
            'revision' => 1,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = app(LedgerOutboxService::class);

        foreach (['%', '_'] as $wildcard) {
            $this->assertNotContains($outboxId, $service->getList(searchValue: $wildcard, dataLimit: 'all')->pluck('id')->all(), $wildcard);
        }

        $this->assertContains($outboxId, $service->getList(searchValue: self::EARNING_SOURCE_ID, dataLimit: 'all')->pluck('id')->all());
        $this->assertContains($outboxId, $service->getList(searchValue: substr(LedgerEvent::ORDER_DELIVERED, 0, 5), dataLimit: 'all')->pluck('id')->all());
    }

    #[Test]
    public function the_earnings_page_search_for_a_wildcard_lists_no_rows(): void
    {
        $this->get(route('admin.analytics.earnings-overview', $this->period() + ['search' => '%']))
            ->assertOk()
            ->assertDontSee('Order #'.self::EARNING_SOURCE_ID, false);

        $this->get(route('admin.analytics.earnings-overview', $this->period() + ['search' => self::EARNING_SOURCE_ID]))
            ->assertOk()
            ->assertSee('Order #'.self::EARNING_SOURCE_ID, false);
    }

    #[Test]
    public function the_earnings_share_sentence_reads_money_per_one_currency_unit(): void
    {
        $response = $this->get(route('admin.analytics.earnings-overview', $this->period()))->assertOk();
        $unit = e(setCurrencySymbol(amount: 1, currencyCode: getCurrencyCode()));

        $response->assertSee('Admin keeps '.e(setCurrencySymbol(amount: 0.73, currencyCode: getCurrencyCode())).' of every '.$unit.' earned', false);
        $response->assertSee('Vendors earn '.e(setCurrencySymbol(amount: 0.27, currencyCode: getCurrencyCode())).' of every '.$unit.' earned', false);
        $response->assertDontSee('of every $1 earned', false);
    }

    #[Test]
    public function the_expenses_page_has_no_expense_share_of_revenue_card(): void
    {
        $this->get(route('admin.analytics.expenses-overview', $this->period()))
            ->assertOk()
            ->assertSee('Total expenses')
            ->assertDontSee('Expense share of revenue')
            ->assertDontSee('Expenses take', false);
    }

    #[Test]
    public function the_profit_and_loss_split_wraps_each_part_in_a_label_with_a_title(): void
    {
        $response = $this->get(route('admin.analytics.profit-loss-overview', $this->period()))->assertOk();

        $response->assertSee('<span class="bo-split__label">Expenses', false);
        $response->assertSee('<span class="bo-split__label">Profit', false);
    }

    #[Test]
    public function the_profit_margin_with_no_previous_earnings_reads_new_instead_of_zero_percent(): void
    {
        $response = $this->get(route('admin.analytics.profit-loss-overview', $this->period()))->assertOk();

        $response->assertSee('No earnings in the previous period');
        $response->assertDontSee('Previous period 0%');
    }

    #[Test]
    public function the_profit_margin_card_uses_the_new_badge_only_without_previous_earnings(): void
    {
        $controller = app(ProfitLossOverviewController::class);
        $method = new ReflectionMethod($controller, 'profitMarginCard');

        $withoutPrevious = $method->invoke($controller, 80.0, 0.0, false);
        $withPrevious = $method->invoke($controller, 80.0, 70.0, true);

        $this->assertSame(translate('New'), $withoutPrevious['growth']['text']);
        $this->assertSame(translate('No earnings in the previous period'), $withoutPrevious['note']);
        $this->assertSame('+10pp', $withPrevious['growth']['text']);
        $this->assertSame(translate('Previous period :percent%', ['percent' => 70.0]), $withPrevious['note']);
    }

    #[Test]
    public function vendor_earnings_by_order_and_product_type_are_grouped_per_order(): void
    {
        $digitalOrderId = $this->order(lines: [['digital', 40]]);
        $physicalOrderId = $this->order(lines: [['physical', 60]]);
        $mixedOrderId = $this->order(lines: [['digital', 30], ['physical', 10]]);

        $byOrder = app(OrderDetailAnalyticsService::class)->getVendorEarningsByOrderAndProductType(orderIds: [$digitalOrderId, $physicalOrderId, $mixedOrderId]);

        $this->assertEqualsWithDelta(['digital' => 40.0], $byOrder[$digitalOrderId], 0.0001);
        $this->assertEqualsWithDelta(['physical' => 60.0], $byOrder[$physicalOrderId], 0.0001);
        $this->assertEqualsWithDelta(30.0, $byOrder[$mixedOrderId]['digital'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $byOrder[$mixedOrderId]['physical'], 0.0001);
        $this->assertSame([], app(OrderDetailAnalyticsService::class)->getVendorEarningsByOrderAndProductType(orderIds: []));
    }

    #[Test]
    public function the_vendor_digital_split_applies_each_orders_own_digital_share(): void
    {
        $digitalOrderId = $this->order(lines: [['digital', 40]]);
        $physicalOrderId = $this->order(lines: [['physical', 60]]);
        $mixedOrderId = $this->order(lines: [['digital', 30], ['physical', 10]]);
        $this->mock(LedgerJournalFigureService::class, fn ($mock) => $mock->shouldReceive('isCaughtUp')->andReturn(true)->shouldReceive('getVendorEarningTotals')->andReturn([
            'total' => 50.0 + 30.0 + 80.0 + 20.0,
            'by_order' => [$digitalOrderId => 50.0, $physicalOrderId => 30.0, $mixedOrderId => 80.0],
            'other' => 20.0,
        ]));
        $controller = app(EarningsOverviewController::class);

        $vendor = (new ReflectionMethod($controller, 'vendorEarnings'))->invoke($controller, Carbon::parse('2099-01-01'), Carbon::parse('2099-01-31'), null, true);

        $expectedDigital = 50.0 + 0.0 + 80.0 * 30 / 40 + 20.0 * 70 / 140;
        $this->assertEqualsWithDelta(180.0, $vendor['total'], 0.0001);
        $this->assertEqualsWithDelta($expectedDigital, $vendor['digital'], 0.0001);
        $this->assertEqualsWithDelta(180.0 - $expectedDigital, $vendor['physical'], 0.0001);
    }

    #[Test]
    public function a_pure_digital_order_puts_exactly_its_vendor_amount_under_digital_goods(): void
    {
        $digitalOrderId = $this->order(lines: [['digital', 40]]);
        $physicalOrderId = $this->order(lines: [['physical', 60]]);
        $this->mock(LedgerJournalFigureService::class, fn ($mock) => $mock->shouldReceive('isCaughtUp')->andReturn(true)->shouldReceive('getVendorEarningTotals')->andReturn([
            'total' => 80.0,
            'by_order' => [$digitalOrderId => 50.0, $physicalOrderId => 30.0],
            'other' => 0.0,
        ]));
        $controller = app(EarningsOverviewController::class);

        $vendor = (new ReflectionMethod($controller, 'vendorEarnings'))->invoke($controller, Carbon::parse('2099-01-01'), Carbon::parse('2099-01-31'), null, true);

        $this->assertEqualsWithDelta(50.0, $vendor['digital'], 0.0001);
        $this->assertEqualsWithDelta(30.0, $vendor['physical'], 0.0001);
    }

    #[Test]
    public function the_vendor_panel_digital_split_applies_each_orders_own_digital_share(): void
    {
        $digitalOrderId = $this->order(lines: [['digital', 40]]);
        $physicalOrderId = $this->order(lines: [['physical', 60]]);
        $mixedOrderId = $this->order(lines: [['digital', 30], ['physical', 10]]);
        $this->mockVendorNetByOrder(netByOrder: [$digitalOrderId => 50.0, $physicalOrderId => 30.0, $mixedOrderId => 80.0]);
        $this->actingAs($this->requireFixture(Seller::query()->find(1), 'seller 1'), 'seller');
        $controller = app(VendorEarningsController::class);

        $values = (new ReflectionMethod($controller, 'productTypeValues'))->invoke($controller, [], null, ['earnings' => 180.0], [$digitalOrderId, $physicalOrderId, $mixedOrderId]);

        $expectedDigital = 50.0 + 0.0 + 80.0 * 30 / 40 + 20.0 * 70 / 140;
        $this->assertEqualsWithDelta($expectedDigital, $values[ProductAnalyticsService::PRODUCT_TYPE_DIGITAL], 0.0001);
        $this->assertEqualsWithDelta(180.0 - $expectedDigital, $values[ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL], 0.0001);
    }

    #[Test]
    public function the_vendor_panel_puts_a_pure_digital_order_wholly_under_digital_and_shows_nothing_without_orders(): void
    {
        $digitalOrderId = $this->order(lines: [['digital', 40]]);
        $physicalOrderId = $this->order(lines: [['physical', 60]]);
        $this->mockVendorNetByOrder(netByOrder: [$digitalOrderId => 50.0, $physicalOrderId => 30.0]);
        $this->actingAs($this->requireFixture(Seller::query()->find(1), 'seller 1'), 'seller');
        $controller = app(VendorEarningsController::class);
        $method = new ReflectionMethod($controller, 'productTypeValues');

        $values = $method->invoke($controller, [], null, ['earnings' => 80.0], [$digitalOrderId, $physicalOrderId]);
        $empty = $method->invoke($controller, [], null, ['earnings' => 0.0], []);

        $this->assertEqualsWithDelta(50.0, $values[ProductAnalyticsService::PRODUCT_TYPE_DIGITAL], 0.0001);
        $this->assertEqualsWithDelta(30.0, $values[ProductAnalyticsService::PRODUCT_TYPE_PHYSICAL], 0.0001);
        $this->assertSame([], array_filter($empty));
    }

    private function mockVendorNetByOrder(array $netByOrder): void
    {
        $this->mock(LedgerReportService::class, fn ($mock) => $mock->shouldReceive('getPartyNetByOrder')
            ->andReturnUsing(fn (string $accountCode, string $partyType, int $partyId, array $orderIds): array => array_intersect_key($netByOrder, array_flip($orderIds))));
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse('2099-05-10 00:00:00');
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse('2099-05-10 23:59:59');
    }

    private function period(): array
    {
        return ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2099-05-10', 'to' => '2099-05-10'];
    }

    private function order(array $lines): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'customer_id' => 990611, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'seller',
            'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => array_sum(array_column($lines, 1)), 'admin_commission' => 0, 'discount_amount' => 0, 'extra_discount' => 0, 'is_shipping_free' => 0,
            'created_at' => '2099-01-10 10:00:00', 'updated_at' => '2099-01-10 10:00:00',
        ]);

        foreach ($lines as [$productType, $price]) {
            DB::table('order_details')->insert([
                'order_id' => $orderId, 'product_id' => 1, 'seller_id' => 1, 'qty' => 1, 'price' => $price,
                'tax' => 0, 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
                'product_details' => json_encode(['product_type' => $productType]),
                'created_at' => '2099-01-10 10:00:00', 'updated_at' => '2099-01-10 10:00:00',
            ]);
        }

        return $orderId;
    }

    private function journal(string $sourceId, ?string $transactionRef, array $lines): void
    {
        $key = 'test-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-TEST-'.Str::upper(Str::random(12)),
            'event' => LedgerEvent::ORDER_DELIVERED,
            'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key),
            'source_type' => 'order',
            'source_id' => $sourceId,
            'occurred_at' => self::OCCURRED_AT,
            'period' => '2099-05',
            'segment' => 'retail',
            'currency' => 'USD',
            'origin' => 'live',
            'transaction_ref' => $transactionRef,
            'created_at' => now(),
        ]);

        foreach ($lines as $lineNumber => [$code, $debit, $credit, $sellerId]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId,
                'line_no' => $lineNumber + 1,
                'account_id' => DB::table('ledger_accounts')->where('code', $code)->value('id'),
                'party_type' => $sellerId === null ? null : LedgerAccount::PARTY_SELLER,
                'party_id' => $sellerId === null ? null : (string) $sellerId,
                'debit' => $debit,
                'credit' => $credit,
                'segment' => 'retail',
                'occurred_at' => self::OCCURRED_AT,
                'period' => '2099-05',
                'origin' => 'live',
            ]);
        }
    }
}
