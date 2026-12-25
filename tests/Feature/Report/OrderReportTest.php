<?php

namespace Tests\Feature\Report;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderEditHistory;
use App\Models\Seller;
use App\Services\New\OrderReportService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\OrderReportService as WholesaleOrderReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class OrderReportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/order-report-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const REPORT_DATE = '2031-05-10 12:00:00';

    private const REPORT_FILTERS = ['date_type' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const AMOUNT_FACTORS = [
        BusinessModule::RETAIL => 1.0,
        BusinessModule::WHOLESALE => 2.0,
    ];

    private int $nextOrderId = 0;

    private Seller $seller;

    private array $orderIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $this->seller = $this->requireFixture(Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(), 'approved vendor');

        foreach (self::AMOUNT_FACTORS as $businessModule => $factor) {
            $cashOrder = $this->createVendorOrder(businessModule: $businessModule, orderStatus: 'delivered', orderAmount: 500 * $factor, paymentMethod: 'cash_on_delivery', attributes: [
                'refer_and_earn_discount' => 20 * $factor,
                'edit_due_amount' => 50 * $factor,
                'total_tax_amount' => 10 * $factor,
                'admin_commission' => 30 * $factor,
                'shipping_cost' => 15 * $factor,
                'extra_discount_type' => 'free_shipping_over_order_amount',
                'extra_discount' => 5 * $factor,
            ]);
            $this->createOrderEditHistory(order: $cashOrder, attributes: ['order_due_amount' => 50 * $factor, 'order_due_payment_status' => 'paid', 'order_due_payment_method' => 'wallet']);
            $this->createOrderEditHistory(order: $cashOrder, attributes: ['order_return_amount' => 25 * $factor, 'order_return_payment_status' => 'returned']);
            $this->createOrderDetail(order: $cashOrder, discount: 7 * $factor);

            $this->orderIds[$businessModule] = [
                $cashOrder->id,
                $this->createVendorOrder(businessModule: $businessModule, orderStatus: 'delivered', orderAmount: 300 * $factor, paymentMethod: 'stripe')->id,
                $this->createVendorOrder(businessModule: $businessModule, orderStatus: 'pending', orderAmount: 200 * $factor, paymentMethod: 'cash_on_delivery')->id,
                $this->createVendorOrder(businessModule: $businessModule, orderStatus: 'canceled', orderAmount: 100 * $factor, paymentMethod: 'cash_on_delivery')->id,
            ];
        }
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
    public function test_summary_pdf_totals_follow_the_filtered_orders(string $businessModule): void
    {
        $factor = self::AMOUNT_FACTORS[$businessModule];
        $service = app($businessModule === BusinessModule::RETAIL ? OrderReportService::class : WholesaleOrderReportService::class);

        $totals = $service->getSummaryPdfTotals(dateType: 'custom_date', from: self::REPORT_FILTERS['from'], to: self::REPORT_FILTERS['to'], sellerId: $this->seller->id);

        $this->assertSame(4, $totals['total_orders']);
        $this->assertEqualsWithDelta(1100 * $factor, $totals['total_order_amount'], 0.0001);
        $this->assertEqualsWithDelta(7 * $factor, $totals['total_product_discount'], 0.0001);
        $this->assertEqualsWithDelta(50 * $factor, $totals['total_order_due_amount'], 0.0001);
        $this->assertEqualsWithDelta(10 * $factor, $totals['total_tax'], 0.0001);
        $this->assertEqualsWithDelta(30 * $factor, $totals['total_order_commission'], 0.0001);
        $this->assertEqualsWithDelta(10 * $factor, $totals['total_delivery_charge'], 0.0001);
    }

    private function createVendorOrder(string $businessModule, string $orderStatus, float $orderAmount, string $paymentMethod, array $attributes = []): Order
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order')->replicate();

        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => $businessModule,
            'seller_is' => 'seller',
            'seller_id' => $this->seller->id,
            'order_status' => $orderStatus,
            'order_type' => 'default_type',
            'order_group_id' => 'order-report-'.Str::lower(Str::random(16)),
            'order_amount' => $orderAmount,
            'init_order_amount' => $orderAmount,
            'payment_method' => $paymentMethod,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'total_tax_amount' => 0,
            'admin_commission' => 0,
            'shipping_cost' => 0,
            'extra_discount' => 0,
            'extra_discount_type' => null,
            'discount_amount' => 0,
            'delivery_man_id' => null,
            'created_at' => self::REPORT_DATE,
            ...$attributes,
        ])->save();

        return $order;
    }

    private function createOrderEditHistory(Order $order, array $attributes): void
    {
        (new OrderEditHistory)->forceFill([
            'u_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'order_amount' => $order->order_amount,
            ...$attributes,
        ])->save();
    }

    private function createOrderDetail(Order $order, float $discount): void
    {
        $this->requireFixture(OrderDetail::query()->orderBy('id')->first(), 'order detail')->replicate()
            ->forceFill(['order_id' => $order->id, 'discount' => $discount])
            ->save();
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
