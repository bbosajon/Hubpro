<?php

namespace Tests\Feature\Report;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Order;
use App\Models\OrderTransaction;
use App\Models\Seller;
use App\Services\New\ExpenseTransactionReportService as RetailExpenseTransactionReportService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\ExpenseTransactionReportService as WholesaleExpenseTransactionReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class VendorExpenseTransactionReportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/vendor-expense-transaction-report-views';

    private const STUB_LAYOUT = 'layouts/vendor/app';

    private const REPORT_DATE = '2031-05-10 12:00:00';

    private const REPORT_FILTERS = ['date_type' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const COUPON_DISCOUNT = [
        BusinessModule::RETAIL => 50.0,
        BusinessModule::WHOLESALE => 120.0,
    ];

    private const FREE_SHIPPING_DISCOUNT = 5.0;

    private int $nextOrderId = 0;

    private array $orderIds = [];

    private array $transactionIds = [];

    private Seller $seller;

    private int $otherSellerOrderId;

    private int $heldOrderId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->stubVendorLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $sellers = Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->limit(2)->get();
        $this->seller = $this->requireFixture($sellers->get(0), 'approved vendor');
        $otherSeller = $this->requireFixture($sellers->get(1), 'second approved vendor');

        foreach (self::COUPON_DISCOUNT as $businessModule => $couponDiscount) {
            $order = $this->createExpenseOrder(seller: $this->seller, businessModule: $businessModule, couponDiscount: $couponDiscount);
            $this->orderIds[$businessModule] = $order->id;
            $this->transactionIds[$businessModule] = $order->orderTransaction->transaction_id;
        }

        $this->otherSellerOrderId = $this->createExpenseOrder(seller: $otherSeller, businessModule: BusinessModule::RETAIL, couponDiscount: 70.0)->id;
        $this->heldOrderId = $this->createExpenseOrder(seller: $this->seller, businessModule: BusinessModule::RETAIL, couponDiscount: 30.0, transactionStatus: 'hold')->id;
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function modulePages(): array
    {
        return self::withWholesaleDataSets(
            dataSets: [
                'retail' => [BusinessModule::RETAIL],
            ],
            wholesaleDataSets: [
                'wholesale' => [BusinessModule::WHOLESALE],
            ],
        );
    }

    #[DataProvider('modulePages')]
    public function test_summary_pdf_totals_cover_only_the_vendors_own_module_orders(string $businessModule): void
    {
        $service = app($businessModule === BusinessModule::RETAIL ? RetailExpenseTransactionReportService::class : WholesaleExpenseTransactionReportService::class);

        $totals = $service->getVendorExpenseSummaryPdfTotals(
            sellerId: $this->seller->id,
            dateType: self::REPORT_FILTERS['date_type'],
            from: self::REPORT_FILTERS['from'],
            to: self::REPORT_FILTERS['to'],
        );

        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT[$businessModule] + self::FREE_SHIPPING_DISCOUNT, $totals['total_expense'], 0.0001);
        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT[$businessModule], $totals['total_coupon_discount'], 0.0001);
        $this->assertEqualsWithDelta(self::FREE_SHIPPING_DISCOUNT, $totals['total_free_delivery_over_amount'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $totals['total_free_delivery'], 0.0001);
    }

    private function createExpenseOrder(Seller $seller, string $businessModule, float $couponDiscount, string $transactionStatus = 'disburse'): Order
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order')->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => $businessModule,
            'seller_is' => 'seller',
            'seller_id' => $seller->id,
            'order_type' => 'default_type',
            'order_status' => 'delivered',
            'order_group_id' => 'vendor-expense-'.Str::lower(Str::random(16)),
            'coupon_code' => 'NO-SUCH-COUPON-'.Str::upper(Str::random(8)),
            'coupon_discount_bearer' => 'seller',
            'discount_type' => 'coupon_discount',
            'discount_amount' => $couponDiscount,
            'refer_and_earn_discount' => 0,
            'free_delivery_bearer' => 'seller',
            'is_shipping_free' => 1,
            'extra_discount' => self::FREE_SHIPPING_DISCOUNT,
            'extra_discount_type' => 'free_shipping_over_order_amount',
            'created_at' => self::REPORT_DATE,
        ])->save();

        $transaction = $this->requireFixture(OrderTransaction::query()->orderBy('id')->first(), 'order transaction')->replicate();
        $transaction->forceFill([
            'order_id' => $order->id,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'status' => $transactionStatus,
            'transaction_id' => 'vendor-expense-'.Str::lower(Str::random(12)),
            'created_at' => self::REPORT_DATE,
        ])->save();

        return $order;
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }

    private function stubVendorLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
