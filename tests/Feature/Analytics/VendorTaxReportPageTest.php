<?php

namespace Tests\Feature\Analytics;

use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderTaxAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxReportPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private const PERIOD_QUERY = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const POS_ORDER_ID = 987650001;

    private const POS_TAX = 22.8;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
    }

    public function test_tax_is_split_by_setup_type_and_leaves_out_delivery_tax_and_other_vendors(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->update(['tax_type' => OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE]);
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_INCLUDED_ORDER_ID)->update(['tax_type' => OrderTaxAnalyticsService::SETUP_TYPE_CATEGORY_WISE]);
        $this->seedOrderTax(orderId: self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, taxOn: 'tax_on_delivery_charge', amount: 40);
        $this->seedOrderTax(orderId: self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, taxOn: 'basic', amount: 900);

        $tax = $this->setupTypeTax(orderIds: [self::FIXTURE_TAX_ADDED_ORDER_ID, self::FIXTURE_TAX_INCLUDED_ORDER_ID, self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID]);

        $this->assertEquals([
            OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE => 5.0,
            OrderTaxAnalyticsService::SETUP_TYPE_CATEGORY_WISE => 5.0,
            OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE => 20.0,
        ], array_column($tax['rows'], 'amount', 'key'));
        $this->assertEquals(30.0, $tax['total']);
    }

    public function test_an_old_order_without_tax_rows_is_left_out_like_the_admin_tax_overview(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_INCLUDED_ORDER_ID)->update(['tax_type' => OrderTaxAnalyticsService::SETUP_TYPE_CATEGORY_WISE]);
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->delete();
        $delivered = app(VendorTaxReportBuilder::class)->deliveredTax(sellerId: self::FIXTURE_SELLER_ID, period: $this->fixturePeriod(), module: null);

        $tax = app(VendorTaxReportBuilder::class)->setupTypeTax(sellerId: self::FIXTURE_SELLER_ID, period: $this->fixturePeriod(), module: null, delivered: $delivered);

        $this->assertEquals(0.0, array_column($delivered['current'], 'tax', 'order_id')[self::FIXTURE_TAX_ADDED_ORDER_ID]);
        $this->assertEquals([
            OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE => 0.0,
            OrderTaxAnalyticsService::SETUP_TYPE_CATEGORY_WISE => 5.0,
            OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE => 20.0,
        ], array_column($tax['rows'], 'amount', 'key'));
        $this->assertEquals(25.0, $tax['total']);
    }

    public function test_total_tax_follows_the_item_tax_when_old_order_tax_rows_were_saved_too_low(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID)->where('tax_on', 'basic')->update(['tax_amount' => 1]);

        $tax = $this->setupTypeTax(orderIds: [self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID]);

        $this->assertEquals(20.0, $tax['total']);
    }

    public function test_an_order_taxed_only_on_delivery_keeps_its_tax_type(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $row = app(VendorTaxReportBuilder::class)->orderRows(rows: [[
            'order_id' => self::FIXTURE_UNTAXED_ORDER_ID,
            'business_module' => 'retail',
            'counted_at' => self::FIXTURE_CURRENT_DATE,
            'order_amount' => 100,
            'tax' => 2,
        ]])[0];

        $this->assertSame(VendorTaxReportBuilder::TYPE_ADDED_AT_CHECKOUT, $row['tax_type']);
        $this->assertEquals(0.0, $row['taxable_amount']);
    }

    public function test_taxable_amount_adds_the_delivery_charge_only_when_delivery_was_taxed_and_the_row_names_the_tax_setup(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        DB::table('orders')->where('id', self::FIXTURE_TAX_ADDED_ORDER_ID)->update(['shipping_cost' => 20]);
        DB::table('order_taxes')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->update(['tax_type' => OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE]);
        $row = fn (): array => app(VendorTaxReportBuilder::class)->orderRows(rows: [[
            'order_id' => self::FIXTURE_TAX_ADDED_ORDER_ID,
            'business_module' => 'retail',
            'counted_at' => self::FIXTURE_CURRENT_DATE,
            'order_amount' => 100,
            'tax' => 8,
        ]])[0];

        $withoutDeliveryTax = $row();
        $this->seedOrderTax(orderId: self::FIXTURE_TAX_ADDED_ORDER_ID, taxOn: 'tax_on_delivery_charge', amount: 1);
        $withDeliveryTax = $row();

        $this->assertEquals($withoutDeliveryTax['taxable_amount'] + 20, $withDeliveryTax['taxable_amount']);
        $this->assertSame(OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE, $withDeliveryTax['tax_basis']);
        $this->assertSame('Item wise tax', $withDeliveryTax['tax_basis_label']);
        $this->assertSame(VendorTaxReportBuilder::TYPE_ADDED_AT_CHECKOUT, $withDeliveryTax['tax_type']);
    }

    public function test_the_category_report_counts_taxable_sales_the_way_the_cards_do(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $line = (array) DB::table('order_details')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->first();
        unset($line['id']);
        DB::table('order_details')->insert([...$line, 'price' => 5000, 'qty' => 1, 'discount' => 0, 'tax' => 0]);
        DB::table('order_transactions')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->increment('order_amount', 5000);

        $result = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['generate' => 1, 'date_range_type' => 'custom', 'from' => '2031-05-01', 'to' => '2031-05-31', 'business_module' => 'all', 'group_by' => 'category']))
            ->assertOk()
            ->viewData('result');
        $amount = fn (string $money): float => (float) preg_replace('/[^0-9.\-]/', '', $money);

        foreach ($result['rows'] as $row) {
            $this->assertLessThanOrEqual($amount($row['cells'][2]) + 0.01, $amount($row['cells'][3]), $row['cells'][0]);
        }

        $this->assertEqualsWithDelta($amount($result['total']['cells'][3]), array_sum(array_map(fn (array $row): float => $amount($row['cells'][3]), $result['rows'])), 0.05);
    }

    public function test_the_report_reads_like_the_admin_vendor_tax_tab_with_orders_and_tax_names_per_month(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $result = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['generate' => 1, 'date_range_type' => 'custom', 'from' => '2031-05-01', 'to' => '2031-05-31', 'business_module' => 'all', 'group_by' => 'month']))
            ->assertOk()
            ->assertSee('Rates')
            ->viewData('result');
        $cards = array_column($result['cards'], null, 'label');

        $this->assertSame(['Total orders', 'Total order amount', 'Total tax', 'Tax refunded', 'Net tax'], array_column($result['cards'], 'label'));
        $this->assertArrayHasKey('bar', $cards['Total tax']);
        $this->assertSame(['Period', 'Total orders', 'Total order amount', 'Taxable sales', 'Tax collected', 'Tax refunded', 'Net tax'], $result['columns']);
        $this->assertSame($cards['Total orders']['value'], $result['total']['cells'][1]);
        $this->assertSame($result['rows'][0]['cells'][1], $result['total']['cells'][1]);
        $this->assertNotEmpty($result['rows'][0]['breakdown']);
        $this->assertStringStartsWith('Order tax · VAT: ', $result['rows'][0]['breakdown'][0]);
    }

    public function test_this_fiscal_year_runs_to_today_and_the_report_reads_as_qa_asked(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $result = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['generate' => 1, 'business_module' => 'all', 'group_by' => 'month']))
            ->assertOk()
            ->viewData('result');

        $this->assertCount(5, $result['rows']);
        $this->assertSame('Orders are counted in the month they were settled, the same as your VAT report.', $result['note']);
        $this->assertSame('Generated 31 May 2031 · Sums the tax already stored on your orders', $result['generatedAt']);
    }

    public function test_a_delivered_pos_order_counts_as_delivered_tax_for_its_own_vendor_only(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $period = $this->fixturePeriod();
        $before = app(VendorTaxReportBuilder::class)->periodFigures(sellerId: self::FIXTURE_SELLER_ID, period: $period, module: null);

        $this->seedPosOrder(orderId: self::POS_ORDER_ID, sellerId: self::FIXTURE_SELLER_ID);
        $this->seedPosOrder(orderId: self::POS_ORDER_ID + 1, sellerId: self::FIXTURE_OTHER_SELLER_ID);
        $this->seedPosOrder(orderId: self::POS_ORDER_ID + 2, sellerId: self::FIXTURE_SELLER_ID, status: 'canceled');

        $after = app(VendorTaxReportBuilder::class)->periodFigures(sellerId: self::FIXTURE_SELLER_ID, period: $period, module: null);
        $orderIds = array_column($after['delivered']['current'], 'order_id');

        $this->assertContains(self::POS_ORDER_ID, $orderIds);
        $this->assertNotContains(self::POS_ORDER_ID + 1, $orderIds);
        $this->assertNotContains(self::POS_ORDER_ID + 2, $orderIds);
        $this->assertEqualsWithDelta($before['collected']['current']['total'] + self::POS_TAX, $after['collected']['current']['total'], 0.001);

        $wholesaleOnly = app(VendorTaxReportBuilder::class)->periodFigures(sellerId: self::FIXTURE_SELLER_ID, period: $period, module: 'wholesale');

        $this->assertNotContains(self::POS_ORDER_ID, array_column($wholesaleOnly['delivered']['current'], 'order_id'));
    }

    public function test_a_pos_order_reaches_the_tax_page_the_tax_report_and_its_order_details(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $generateReport = fn () => $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['generate' => 1, 'date_range_type' => 'custom', 'from' => '2031-05-01', 'to' => '2031-05-31', 'business_module' => 'all', 'group_by' => 'month']))
            ->assertOk()
            ->viewData('result')['cards'];
        $cardsBefore = $generateReport();
        $this->seedPosOrder(orderId: self::POS_ORDER_ID, sellerId: self::FIXTURE_SELLER_ID);

        $page = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax', [...self::PERIOD_QUERY, 'search' => self::POS_ORDER_ID]));

        $page->assertOk();
        $this->assertSame([self::POS_ORDER_ID], array_column($page->viewData('orderRows'), 'id'));

        $this->assertNotSame(
            array_column($cardsBefore, 'value', 'label')['Total tax'],
            array_column($generateReport(), 'value', 'label')['Total tax'],
        );

        $details = app(VendorTaxReportBuilder::class)->taxedOrderDetails(sellerId: self::FIXTURE_SELLER_ID, orderId: self::POS_ORDER_ID);

        $this->assertEqualsWithDelta(self::POS_TAX, $details['tax'], 0.001);
        $this->assertNull(app(VendorTaxReportBuilder::class)->taxedOrderDetails(sellerId: self::FIXTURE_OTHER_SELLER_ID, orderId: self::POS_ORDER_ID));
    }

    public function test_admin_tax_follows_the_order_owner_when_a_vendor_pos_row_was_saved_as_admin(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedPosOrder(orderId: self::POS_ORDER_ID, sellerId: self::FIXTURE_SELLER_ID);
        DB::table('order_taxes')->where('order_id', self::POS_ORDER_ID)->update(['seller_type' => 'admin', 'seller_id' => 0]);

        $from = Carbon::parse('2031-05-01');
        $to = Carbon::parse('2031-05-31');
        $service = app(OrderTaxAnalyticsService::class);
        $taxByModule = $service->getCollectedTaxByModule(from: $from, to: $to, sellerId: self::FIXTURE_SELLER_ID);
        $trendPayers = array_merge(...array_values($service->getCollectedTaxTrend(from: $from, to: $to, interval: 'monthly', sellerId: self::FIXTURE_SELLER_ID)));
        $taxByStore = $service->getCollectedTaxByStore(from: $from, to: $to, sellerId: self::FIXTURE_SELLER_ID);

        $this->assertEqualsWithDelta(self::POS_TAX, $taxByModule['retail'][OrderTaxAnalyticsService::PAYER_VENDOR], 0.001);
        $this->assertArrayNotHasKey(OrderTaxAnalyticsService::PAYER_ADMIN, $taxByModule['retail']);
        $this->assertArrayNotHasKey(OrderTaxAnalyticsService::PAYER_ADMIN, $trendPayers);
        $this->assertArrayHasKey((string) self::FIXTURE_SELLER_ID, $taxByStore);
        $this->assertArrayNotHasKey('admin', $taxByStore);
    }

    private function seedPosOrder(int $orderId, int $sellerId, string $status = 'delivered', string $orderType = 'POS'): void
    {
        DB::table('orders')->insert([
            'id' => $orderId,
            'customer_id' => 0,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => 'seller',
            'order_status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash',
            'order_type' => $orderType,
            'order_amount' => 174.8,
            'total_tax_amount' => self::POS_TAX,
            'business_module' => 'retail',
            'created_at' => self::FIXTURE_CURRENT_DATE,
            'updated_at' => self::FIXTURE_CURRENT_DATE,
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => self::FIXTURE_PRODUCT_ID,
            'seller_id' => $sellerId,
            'qty' => 2,
            'price' => 80,
            'tax' => self::POS_TAX,
            'tax_model' => 'exclude',
            'discount' => 8,
            'delivery_status' => $status,
            'payment_status' => 'paid',
            'product_details' => json_encode(['category_id' => self::FIXTURE_CATEGORY_FASHION_ID]),
            'created_at' => self::FIXTURE_CURRENT_DATE,
            'updated_at' => self::FIXTURE_CURRENT_DATE,
        ]);
        $this->seedOrderTax(orderId: $orderId, taxOn: 'basic', amount: self::POS_TAX);
    }

    public function test_the_vendor_tax_collected_matches_the_admin_vendor_tax_for_each_module(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $this->seedPosOrder(orderId: self::POS_ORDER_ID, sellerId: self::FIXTURE_SELLER_ID);
        $period = $this->fixturePeriod();
        $adminTax = app(OrderTaxAnalyticsService::class);

        foreach ([null, 'retail', 'wholesale'] as $module) {
            $vendor = app(VendorTaxReportBuilder::class)->periodFigures(sellerId: self::FIXTURE_SELLER_ID, period: $period, module: $module)['collected']['current'];
            $admin = $adminTax->getCollectedTaxByStore(from: $period['start'], to: $period['end'], businessModule: $module)[(string) self::FIXTURE_SELLER_ID] ?? 0.0;
            $adminByModule = $adminTax->getCollectedTaxByModule(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: self::FIXTURE_SELLER_ID);

            $this->assertEqualsWithDelta($admin, $vendor['total'], 0.001, (string) $module);

            foreach ($adminByModule as $moduleKey => $payers) {
                $this->assertEqualsWithDelta($payers[OrderTaxAnalyticsService::PAYER_VENDOR] ?? 0.0, $vendor['modules'][$moduleKey] ?? 0.0, 0.001, $moduleKey);
            }
        }
    }

    public function test_a_delivered_order_not_yet_paid_out_counts_on_the_tax_page_but_not_on_the_generated_report(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $period = $this->fixturePeriod();
        $taxCollected = fn (): float => app(VendorTaxReportBuilder::class)->periodFigures(sellerId: self::FIXTURE_SELLER_ID, period: $period, module: null)['collected']['current']['total'];
        $generatedTax = fn (): string => array_column($this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax-report', ['generate' => 1, 'date_range_type' => 'custom', 'from' => '2031-05-01', 'to' => '2031-05-31', 'business_module' => 'all', 'group_by' => 'month']))
            ->assertOk()
            ->viewData('result')['cards'], 'value', 'label')['Total tax'];
        $pageBefore = $taxCollected();
        $reportBefore = $generatedTax();

        $this->seedPosOrder(orderId: self::POS_ORDER_ID, sellerId: self::FIXTURE_SELLER_ID, orderType: 'default_type');

        $this->assertEqualsWithDelta($pageBefore + self::POS_TAX, $taxCollected(), 0.001);
        $this->assertSame($reportBefore, $generatedTax());
    }

    private function fixturePeriod(): array
    {
        return [
            'start' => Carbon::parse('2031-05-01'),
            'end' => Carbon::parse('2031-05-31'),
            'previous_start' => Carbon::parse('2031-04-01'),
            'previous_end' => Carbon::parse('2031-04-30'),
        ];
    }

    private function setupTypeTax(array $orderIds): array
    {
        $rows = array_map(fn (int $orderId): array => ['order_id' => $orderId, 'tax' => 1.0], $orderIds);

        return app(VendorTaxReportBuilder::class)->setupTypeTax(
            sellerId: self::FIXTURE_SELLER_ID,
            period: [
                'start' => Carbon::parse('2031-05-01'),
                'end' => Carbon::parse('2031-05-31'),
                'previous_start' => Carbon::parse('2031-04-01'),
                'previous_end' => Carbon::parse('2031-04-30'),
            ],
            module: null,
            delivered: ['current' => $rows, 'previous' => []],
        );
    }

    public function test_top_taxed_products_rank_by_tax_and_stay_inside_the_vendor(): void
    {
        $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        DB::table('order_details')->where('order_id', self::FIXTURE_TAX_ADDED_ORDER_ID)->update(['product_id' => 111, 'tax' => 5, 'product_details' => json_encode(['name' => 'Smaller'])]);
        DB::table('order_details')->where('order_id', self::FIXTURE_TAX_INCLUDED_ORDER_ID)->update(['product_id' => 222, 'tax' => 50, 'product_details' => json_encode(['name' => 'Bigger'])]);
        DB::table('order_details')->where('order_id', self::FIXTURE_UNTAXED_ORDER_ID)->update(['product_id' => 333, 'tax' => 0]);
        DB::table('order_details')->where('order_id', self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID)->update(['product_id' => 444, 'tax' => 900]);

        $products = app(OrderDetailAnalyticsService::class)->getTopTaxedProducts(
            from: Carbon::parse('2031-05-01'),
            to: Carbon::parse('2031-05-31'),
            limit: 2,
            sellerId: self::FIXTURE_SELLER_ID,
            orderIds: [self::FIXTURE_TAX_ADDED_ORDER_ID, self::FIXTURE_TAX_INCLUDED_ORDER_ID, self::FIXTURE_UNTAXED_ORDER_ID, self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID],
        );

        $this->assertSame(['Bigger', 'Smaller'], array_column($products, 'name'));
        $this->assertEquals([50.0, 5.0], array_column($products, 'tax'));
    }

    public function test_top_categories_drop_untaxed_rows_and_respect_the_limit(): void
    {
        $rows = [
            ['category_id' => 0, 'name' => 'First', 'amount' => 9.0],
            ['category_id' => 0, 'name' => 'Second', 'amount' => 3.0],
            ['category_id' => 0, 'name' => 'Exempt', 'amount' => 0.0],
        ];

        $this->assertSame(['First', 'Second'], array_column(app(VendorTaxReportBuilder::class)->topTaxedCategories(rows: $rows, limit: 4), 'name'));
        $this->assertSame(['First'], array_column(app(VendorTaxReportBuilder::class)->topTaxedCategories(rows: $rows, limit: 1), 'name'));
    }

    public function test_the_page_renders_the_breakdown_cards_and_an_order_table_of_ten_rows_with_qa_labels(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $response = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.tax', self::PERIOD_QUERY));

        $response->assertOk()
            ->assertSee('Total tax')
            ->assertSee('Item wise tax')
            ->assertSee('Category wise tax')
            ->assertSee('Top items')
            ->assertSee('Top categories')
            ->assertSee('Order wise tax')
            ->assertSee('Report gadgets')
            ->assertSee('Tax on refund')
            ->assertSee('<div class="bo-tax-customer__label">Tax refunded</div>', false)
            ->assertSee('<div class="bo-tax-customer__label">Refunded products</div>', false)
            ->assertDontSee('Compare period')
            ->assertDontSee('bo-tax-module-card')
            ->assertDontSee('Settled on')
            ->assertDontSee('Refund orders')
            ->assertDontSee('How tax was charged on your items')
            ->assertDontSee('Tax details');

        $this->assertSame(10, $response->viewData('orders')->perPage());
    }

    public function test_the_order_table_sorts_by_each_column_and_ignores_an_unknown_column(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();
        $page = fn (array $sort) => $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])->get(route('vendor.analytics.tax', self::PERIOD_QUERY + $sort))->assertOk();
        $orderIds = fn (array $sort): array => array_column($page($sort)->viewData('orderRows'), 'id');

        $this->assertSame(
            [self::FIXTURE_TAX_ADDED_ORDER_ID, self::FIXTURE_TAX_INCLUDED_ORDER_ID, self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID],
            $orderIds(['sort' => VendorTaxReportBuilder::ORDER_SORT_TAX, 'direction' => 'asc']),
        );
        $this->assertSame(
            [self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, self::FIXTURE_TAX_INCLUDED_ORDER_ID, self::FIXTURE_TAX_ADDED_ORDER_ID],
            $orderIds(['sort' => VendorTaxReportBuilder::ORDER_SORT_ID, 'direction' => 'desc']),
        );

        foreach (VendorTaxReportBuilder::ORDER_SORT_COLUMNS as $column) {
            $this->assertCount(3, $orderIds(['sort' => $column, 'direction' => 'asc']));
        }

        $this->assertSame($orderIds([]), $orderIds(['sort' => 'unknown_column']));
    }

    public function test_a_sort_link_reverses_the_active_column_and_keeps_the_period(): void
    {
        $seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureTaxData();

        $links = $this->actingAs($seller, 'seller')->withSession(['local' => 'en'])
            ->get(route('vendor.analytics.tax', self::PERIOD_QUERY + ['sort' => VendorTaxReportBuilder::ORDER_SORT_TAX, 'direction' => 'desc']))
            ->viewData('sortLinks');

        $this->assertTrue($links[VendorTaxReportBuilder::ORDER_SORT_TAX]['active']);
        $this->assertStringContainsString('direction=asc', $links[VendorTaxReportBuilder::ORDER_SORT_TAX]['url']);
        $this->assertStringContainsString('from=2031-05-01', $links[VendorTaxReportBuilder::ORDER_SORT_TAX]['url']);
        $this->assertFalse($links[VendorTaxReportBuilder::ORDER_SORT_DATE]['active']);
    }

    private function seedOrderTax(int $orderId, string $taxOn, float $amount): void
    {
        DB::table('order_taxes')->insert([
            'tax_name' => 'VAT',
            'tax_type' => OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE,
            'tax_on' => $taxOn,
            'tax_rate' => 5,
            'tax_amount' => $amount,
            'order_id' => $orderId,
            'order_type' => 'order',
            'tax_id' => 1,
            'seller_id' => self::FIXTURE_SELLER_ID,
            'seller_type' => 'vendor',
            'system_tax_setup_id' => 1,
            'tax_for' => 'tax_for_orders',
            'created_at' => self::FIXTURE_CURRENT_DATE,
            'updated_at' => self::FIXTURE_CURRENT_DATE,
        ]);
    }
}
