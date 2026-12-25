<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\Vendor\Analytics\ExpenseController;
use App\Http\Requests\Vendor\Analytics\ExpenseListRequest;
use App\Models\Seller;
use App\Services\New\Analytics\Vendor\VendorExpenseReportBuilder;
use App\Services\New\OrderDetailService;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Analytics\Concerns\VendorReportFixtureTrait;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class VendorExpenseReportTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VendorReportFixtureTrait;

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        Cache::flush();
        session(['local' => 'en']);
        $this->seller = $this->seedVendorReportFixture(withLedger: false);
        $this->seedFixtureExpenseData();
        $this->actingAs($this->seller, 'seller');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_calculation_lists_every_funded_type_but_product_discounts_largest_first_without_a_minus_sign(): void
    {
        $calculation = $this->expenseViewData()['calculation'];

        $this->assertSame(['Coupon discounts', 'Extra discounts', 'Free shipping'], array_column($calculation['rows'], 'label'));
        $this->assertSame(['46.2', '38.5', '15.4'], array_column($calculation['rows'], 'share'));
        $this->assertSame('1 order', $calculation['rows'][0]['orders']);
        $this->assertSame('1 order', $calculation['rows'][1]['orders']);
        $this->assertSame('Total expense', $calculation['total']['label']);
        $this->assertSame('3 orders', $calculation['total']['orders']);
        $this->assertSame(app(ExpenseController::class)->fullMoney(usdAmount: 26), $calculation['total']['full_value']);
        $this->assertStringNotContainsString('−', json_encode($calculation, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_summary_counts_orders_with_expense_and_matches_the_api_total(): void
    {
        $data = $this->expenseViewData();
        $cards = array_column($data['summary'], null, 'label');
        $presenter = app(ExpenseController::class);

        $this->assertSame($presenter->fullMoney(usdAmount: 26), $cards['Total expense']['full_value']);
        $this->assertSame('3', $cards['Orders with expense']['value']);
        $this->assertSame($presenter->fullMoney(usdAmount: 26 / 3), $cards['Avg. expense per order']['full_value']);
        $this->assertSame($presenter->fullMoney(usdAmount: 26), $data['share']['full_expense']);
        $this->assertEqualsWithDelta(100, $data['share']['kept_share'] + $data['share']['expense_share'], 0.11);
    }

    public function test_module_shares_and_the_trend_add_up_to_the_total(): void
    {
        $data = $this->expenseViewData();

        $this->assertEqualsWithDelta(100, array_sum(array_map('floatval', array_column($data['byModule'], 'share'))), 0.2);
        $this->assertEqualsWithDelta(app(ExpenseController::class)->chartMoney(usdAmount: 26), array_sum($data['trend']['lines'][0]['data']), 0.01);
    }

    public function test_the_type_tab_and_coupon_search_narrow_the_details(): void
    {
        $extra = $this->expenseViewData(query: ['type' => VendorExpenseReportBuilder::TYPE_EXTRA])['expenseRows'];
        $coupon = $this->expenseViewData(query: ['search' => 'urban'])['expenseRows'];

        $this->assertSame([self::FIXTURE_FIRST_ORDER_ID + 2], array_column($extra, 'order_id'));
        $this->assertSame([self::FIXTURE_FIRST_ORDER_ID], array_column($coupon, 'order_id'));
        $this->assertSame('URBAN10', $coupon[0]['coupon_code']);
        $this->assertSame(['coupon'], array_column($coupon[0]['types'], 'key'));
    }

    public function test_the_expense_share_of_an_order_is_measured_against_its_amount_before_the_discounts(): void
    {
        DB::table('orders')->where('id', self::FIXTURE_FIRST_ORDER_ID)->update(['order_amount' => 3]);
        Cache::flush();

        $row = $this->expenseViewData(query: ['search' => 'urban'])['expenseRows'][0];

        $this->assertSame('80.0', $row['expense_share']);
    }

    public function test_the_page_and_both_exports_answer_for_the_vendor(): void
    {
        $this->get(route('vendor.analytics.expenses'))->assertOk()->assertSee('Expense report')->assertSee('Extra discount')->assertSee('Search by order ID or coupon code')->assertDontSee('Product discount');
        $this->get(route('vendor.analytics.expenses.export'))->assertOk()->assertDownload();
        $this->get(route('vendor.analytics.expenses.overview-export'))->assertOk()->assertDownload();
    }

    public function test_an_unknown_expense_type_is_rejected(): void
    {
        $this->get(route('vendor.analytics.expenses', ['type' => 'commission']))->assertRedirect();
        $this->get(route('vendor.analytics.expenses', ['type' => 'item']))->assertRedirect();
    }

    public function test_a_fully_refunded_order_leaves_the_expense_report(): void
    {
        DB::table('order_details')->where('order_id', self::FIXTURE_FIRST_ORDER_ID + 2)->update(['refund_request' => OrderDetailService::REFUND_REQUEST_REFUNDED]);
        Cache::flush();

        $data = $this->expenseViewData();

        $this->assertNotContains(self::FIXTURE_FIRST_ORDER_ID + 2, array_column($data['expenseRows'], 'order_id'));
        $this->assertSame(app(ExpenseController::class)->fullMoney(usdAmount: 16), array_column($data['summary'], null, 'label')['Total expense']['full_value']);
        $this->assertSame(['Coupon discounts', 'Free shipping'], array_column($data['calculation']['rows'], 'label'));
    }

    public function test_a_partly_refunded_order_keeps_only_the_kept_lines_share_of_its_discount(): void
    {
        $refundedLine = DB::table('order_details')->where('order_id', self::FIXTURE_FIRST_ORDER_ID)->first();
        DB::table('order_details')->insert([
            'order_id' => self::FIXTURE_FIRST_ORDER_ID,
            'product_id' => $refundedLine->product_id,
            'seller_id' => $refundedLine->seller_id,
            'qty' => 1,
            'price' => 5,
            'tax' => 0,
            'discount' => 0,
            'refund_request' => 0,
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'created_at' => $refundedLine->created_at,
            'updated_at' => $refundedLine->created_at,
        ]);
        DB::table('order_details')->where('id', $refundedLine->id)->update(['refund_request' => OrderDetailService::REFUND_REQUEST_REFUNDED]);
        Cache::flush();

        $keptLineValue = 5;
        $refundedLineValue = $refundedLine->price * $refundedLine->qty - $refundedLine->discount;
        $keptCoupon = 12 * $keptLineValue / ($keptLineValue + $refundedLineValue);
        $data = $this->expenseViewData();

        $this->assertSame(app(ExpenseController::class)->fullMoney(usdAmount: 26 - 12 + $keptCoupon), array_column($data['summary'], null, 'label')['Total expense']['full_value']);
    }

    private function expenseViewData(array $query = []): array
    {
        $request = ExpenseListRequest::create('/vendor/analytics/expenses', 'GET', $query);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        /** @var View $view */
        $view = app(ExpenseController::class)->index($request);

        return $view->getData();
    }
}
