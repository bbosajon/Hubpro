<?php

namespace Tests\Feature\Report;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderEditHistory;
use App\Models\OrderTransaction;
use App\Models\Seller;
use App\Services\New\OrderTransactionReportService as RetailOrderTransactionReportService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\OrderTransactionReportService as WholesaleOrderTransactionReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class VendorOrderTransactionReportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/vendor-order-transaction-report-views';

    private const STUB_LAYOUT = 'layouts/vendor/app';

    private const REPORT_DATE = '2031-05-10 12:00:00';

    private const REPORT_FILTERS = ['date_type' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const ORDER_AMOUNTS = [
        BusinessModule::RETAIL => 500.0,
        BusinessModule::WHOLESALE => 2000.0,
    ];

    private const TRANSACTION_TAX = 30.0;

    private const UNIT_PRICE = 150.0;

    private const QUANTITY = 3;

    private const ADMIN_COMMISSION = 40.0;

    private const EDIT_DUE_AMOUNT = 25.0;

    private int $nextOrderId = 0;

    private array $orderIds = [];

    private Seller $seller;

    private Seller $otherSeller;

    private int $otherSellerOrderId;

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
        $this->otherSeller = $this->requireFixture($sellers->get(1), 'second approved vendor');

        foreach (self::ORDER_AMOUNTS as $businessModule => $orderAmount) {
            $this->orderIds[$businessModule] = $this->createPaidOrderWithTransaction(seller: $this->seller, businessModule: $businessModule, orderAmount: $orderAmount)->id;
        }

        $this->otherSellerOrderId = $this->createPaidOrderWithTransaction(seller: $this->otherSeller, businessModule: BusinessModule::RETAIL, orderAmount: 700.0)->id;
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
                'retail' => [BusinessModule::RETAIL, BusinessModule::WHOLESALE],
            ],
            wholesaleDataSets: [
                'wholesale' => [BusinessModule::WHOLESALE, BusinessModule::RETAIL],
            ],
        );
    }

    #[DataProvider('modulePages')]
    public function test_summary_pdf_totals_cover_only_the_vendors_own_module_orders(string $businessModule): void
    {
        $service = app($businessModule === BusinessModule::RETAIL ? RetailOrderTransactionReportService::class : WholesaleOrderTransactionReportService::class);

        $totals = $service->getVendorSummaryPdfTotals(
            dateType: self::REPORT_FILTERS['date_type'],
            from: self::REPORT_FILTERS['from'],
            to: self::REPORT_FILTERS['to'],
            filters: [RetailOrderTransactionReportService::FILTER_SELLER_ID => $this->seller->id],
        );

        $this->assertSame(1, $totals['total_orders']);
        $this->assertSame(1, $totals['completed_order']);
        $this->assertSame(0, $totals['ongoing_order']);
        $this->assertEqualsWithDelta(self::ORDER_AMOUNTS[$businessModule], $totals['total_order_amount'], 0.0001);
        $this->assertEqualsWithDelta(self::ADMIN_COMMISSION, $totals['total_admin_commission'], 0.0001);
        $this->assertEqualsWithDelta(self::ORDER_AMOUNTS[$businessModule] - self::ADMIN_COMMISSION, $totals['total_vendor_net_income'], 0.0001);
    }

    private function createPaidOrderWithTransaction(Seller $seller, string $businessModule, float $orderAmount): Order
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order')->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => $businessModule,
            'seller_is' => 'seller',
            'seller_id' => $seller->id,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
            'order_group_id' => 'vendor-order-transaction-'.Str::lower(Str::random(16)),
            'order_amount' => $orderAmount,
            'init_order_amount' => $orderAmount,
            'shipping_responsibility' => 'sellerwise_shipping',
            'coupon_discount_bearer' => 'inhouse',
            'free_delivery_bearer' => 'seller',
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'discount_amount' => 0,
            'extra_discount' => 0,
            'delivery_type' => null,
            'delivery_man_id' => null,
            'created_at' => self::REPORT_DATE,
        ])->save();

        $transaction = $this->requireFixture(OrderTransaction::query()->orderBy('id')->first(), 'order transaction')->replicate();
        $transaction->forceFill([
            'order_id' => $order->id,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'status' => 'disburse',
            'order_amount' => $orderAmount,
            'tax' => self::TRANSACTION_TAX,
            'delivery_charge' => 0,
            'admin_commission' => self::ADMIN_COMMISSION,
            'transaction_id' => 'vendor-report-'.Str::lower(Str::random(12)),
            'created_at' => self::REPORT_DATE,
        ])->save();

        $orderDetail = $this->requireFixture(OrderDetail::query()->orderBy('id')->first(), 'order detail')->replicate();
        $orderDetail->forceFill([
            'order_id' => $order->id,
            'qty' => self::QUANTITY,
            'price' => self::UNIT_PRICE,
            'discount' => 0,
        ])->save();

        OrderEditHistory::query()->forceCreate([
            'order_id' => $order->id,
            'order_amount' => $orderAmount,
            'order_due_amount' => self::EDIT_DUE_AMOUNT,
            'order_due_payment_status' => 'paid',
            'order_due_payment_method' => 'wallet',
            'order_return_amount' => 0,
        ]);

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
