<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Analytics\FinancialBaseController;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LegacyProfitFiguresTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_DATE = '2033-03-15 12:00:00';

    private const GOODS = 100.0;

    private const COUPON = 10.0;

    private const TAX = 5.0;

    private const SHIPPING = 8.0;

    private const DELIVERYMAN_CHARGE = 3.0;

    private const REFUND = 20.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_legacy_profit_takes_admin_discounts_off_once(): void
    {
        $this->inHouseOrder(withRefund: false);

        $window = $this->legacyWindow();

        $this->assertEqualsWithDelta(self::GOODS + self::SHIPPING, $window['earnings'], 0.001);
        $this->assertEqualsWithDelta(self::COUPON + self::DELIVERYMAN_CHARGE, $window['expenses'], 0.001);
        $this->assertEqualsWithDelta(self::GOODS + self::SHIPPING - self::COUPON - self::DELIVERYMAN_CHARGE, $window['earnings'] - $window['expenses'], 0.001);
    }

    public function test_legacy_earnings_leave_out_tax_and_net_refunds_from_in_house_sales(): void
    {
        $this->inHouseOrder(withRefund: true);

        $window = $this->legacyWindow();

        $this->assertEqualsWithDelta(self::GOODS - self::REFUND + self::TAX, $window['sources']['inhouse'], 0.001);
        $this->assertEqualsWithDelta(self::SHIPPING, $window['sources']['delivery'], 0.001);
        $this->assertEqualsWithDelta(array_sum($window['sources']), $window['earnings'], 0.001);
        $this->assertEqualsWithDelta(self::GOODS + self::SHIPPING - self::REFUND + self::TAX, $window['earnings'], 0.001);
    }

    public function test_the_earning_summary_gives_modules_the_same_earnings_before_discounts(): void
    {
        $this->inHouseOrder(withRefund: true);
        $window = $this->legacyWindow();

        $summary = app(EarningReportService::class)->getAdminEarningReport(dateType: 'custom_date', from: '2033-03-15', to: '2033-03-15')['summary'];

        $this->assertEqualsWithDelta(self::TAX, $summary['total_refund_tax'], 0.001);
        $this->assertEqualsWithDelta($window['earnings'], $summary['total_earning_before_discounts'], 0.001);
        $this->assertEqualsWithDelta(self::DELIVERYMAN_CHARGE, $summary['total_deliveryman_incentive'], 0.001);
    }

    public function test_legacy_deliveryman_incentives_are_an_expense_not_an_earnings_deduction(): void
    {
        $this->inHouseOrder(withRefund: false);

        $window = $this->legacyWindow();

        $this->assertEqualsWithDelta(self::DELIVERYMAN_CHARGE, $window['types']['delivery'], 0.001);
        $this->assertEqualsWithDelta(self::COUPON, $window['types']['marketing'], 0.001);
        $this->assertEqualsWithDelta(array_sum($window['types']), $window['expenses'], 0.001);
    }

    private function legacyWindow(): array
    {
        $start = Carbon::parse(self::ORDER_DATE)->startOfDay();
        $end = Carbon::parse(self::ORDER_DATE)->endOfDay();
        $period = ['start' => $start, 'end' => $end, 'previous_start' => $start->copy()->subDay(), 'previous_end' => $end->copy()->subDay()];

        if (app(LedgerPostingService::class)->hasJournalsBetween(from: $period['previous_start'], to: $period['end'], businessModule: BusinessModule::RETAIL)) {
            $this->markTestSkipped('Test database has ledger journals on '.self::ORDER_DATE.'.');
        }

        $controller = new class(ledgerPostingService: app(LedgerPostingService::class), ledgerReportService: app(LedgerReportService::class), earningReportService: app(EarningReportService::class), expenseTransactionReportService: app(ExpenseTransactionReportService::class), orderService: app(OrderService::class), refundRequestService: app(RefundRequestService::class), ledgerDailySummaryService: app(LedgerDailySummaryService::class)) extends FinancialBaseController
        {
            public function figuresFor(array $period): array
            {
                return $this->moneyFigures(period: $period, module: BusinessModule::RETAIL);
            }
        };

        $money = $controller->figuresFor(period: $period);
        $this->assertSame('legacy', $money['source']);

        return $money['current'];
    }

    private function inHouseOrder(bool $withRefund): void
    {
        $deliveryManId = $this->requireFixture(DB::table('delivery_men')->where('seller_id', 0)->value('id'), 'in-house delivery man');

        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 0, 'seller_is' => 'admin', 'business_module' => BusinessModule::RETAIL,
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => self::GOODS - self::COUPON + self::TAX + self::SHIPPING,
            'coupon_code' => 'TENOFF', 'discount_type' => 'coupon_discount', 'discount_amount' => self::COUPON, 'coupon_discount_bearer' => 'inhouse',
            'total_tax_amount' => self::TAX, 'shipping_cost' => self::SHIPPING,
            'delivery_man_id' => $deliveryManId, 'deliveryman_charge' => self::DELIVERYMAN_CHARGE,
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);

        $lineId = DB::table('order_details')->insertGetId([
            'order_id' => $orderId, 'product_id' => 1, 'seller_id' => 0, 'qty' => 1, 'price' => self::GOODS,
            'tax' => self::TAX, 'tax_model' => 'exclude', 'discount' => 0, 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);

        DB::table('order_transactions')->insert([
            'order_id' => $orderId, 'seller_id' => 0, 'seller_is' => 'admin', 'customer_id' => 1, 'order_amount' => self::GOODS - self::COUPON,
            'tax' => self::TAX, 'status' => 'disburse', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
        ]);

        if ($withRefund) {
            DB::table('refund_requests')->insert([
                'order_details_id' => $lineId, 'customer_id' => 1, 'status' => 'refunded', 'amount' => self::REFUND, 'product_id' => 1,
                'order_id' => $orderId, 'refund_reason' => 'test', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
            ]);
        }
    }
}
