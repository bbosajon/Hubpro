<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Seller;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Modules\Wholesale\app\Services\OrderService as WholesaleOrderService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderSummaryDeliveryTaxTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DELIVERY_CHARGE_TAX = 2;

    private const STALE_INITIAL_AMOUNT = 987.65;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/order-summary-delivery-tax-views';

    private const STUB_LAYOUTS = ['layouts/admin/app', 'layouts/vendor/app'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->stubPanelLayouts();
    }

    protected function tearDown(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            if (is_file(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php')) {
                unlink(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php');
            }
        }

        parent::tearDown();
    }

    public function test_the_summary_splits_the_delivery_charge_tax_from_the_item_tax(): void
    {
        $order = $this->orderInMemory(lineTaxes: [102, 79.34], totalTax: 183.34);

        $summary = app(OrderService::class)->getTotalPriceSummary(order: $order);

        $this->assertEqualsWithDelta(181.34, $summary['itemTaxTotal'], 0.000001);
        $this->assertEqualsWithDelta(2.0, $summary['deliveryChargeTaxTotal'], 0.000001);
        $this->assertEqualsWithDelta(183.34, (float) $summary['taxTotal'], 0.000001);
    }

    public function test_a_legacy_order_storing_less_tax_than_its_lines_shows_no_delivery_charge_tax(): void
    {
        $order = $this->orderInMemory(lineTaxes: [25], totalTax: 0);

        $summary = app(OrderService::class)->getTotalPriceSummary(order: $order);

        $this->assertSame(0.0, $summary['deliveryChargeTaxTotal']);
        $this->assertSame(0.0, $summary['itemTaxTotal']);
    }

    public function test_the_wholesale_summaries_carry_the_same_split(): void
    {
        $order = $this->orderInMemory(lineTaxes: [10], totalTax: 12.5);

        $summary = app(WholesaleOrderService::class)->getTotalPriceSummaries(orders: [$order])[$order->id];

        $this->assertEqualsWithDelta(10.0, $summary['itemTaxTotal'], 0.000001);
        $this->assertEqualsWithDelta(2.5, $summary['deliveryChargeTaxTotal'], 0.000001);
    }

    public function test_the_admin_order_details_show_the_delivery_charge_tax_and_the_current_total(): void
    {
        $order = $this->retailOrder(sellerIs: 'admin', sellerId: 1);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertSeeText(translate('Tax on delivery charge'))
            ->assertDontSeeText((string) self::STALE_INITIAL_AMOUNT);
    }

    public function test_the_vendor_order_details_show_the_delivery_charge_tax_and_the_current_total(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $order = $this->retailOrder(sellerIs: 'seller', sellerId: $seller->id);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertSeeText(translate('Tax on delivery charge'))
            ->assertDontSeeText((string) self::STALE_INITIAL_AMOUNT);
    }

    public function test_an_order_without_delivery_charge_tax_shows_no_extra_row(): void
    {
        $order = $this->retailOrder(sellerIs: 'admin', sellerId: 1, deliveryChargeTax: 0);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertDontSeeText(translate('Tax on delivery charge'));
    }

    private function orderInMemory(array $lineTaxes, float $totalTax): Order
    {
        $order = (new Order)->forceFill([
            'id' => 1,
            'total_tax_amount' => $totalTax,
            'shipping_cost' => 25,
            'is_shipping_free' => 0,
            'extra_discount' => 0,
            'discount_amount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'paid_amount' => 0,
            'tax_model' => 'exclude',
        ]);

        return $order->setRelation('details', collect(array_map(
            static fn (float|int $tax): OrderDetail => (new OrderDetail)->forceFill(['qty' => 1, 'price' => 100, 'discount' => 0, 'tax' => $tax]),
            $lineTaxes,
        )));
    }

    private function retailOrder(string $sellerIs, int $sellerId, float $deliveryChargeTax = self::DELIVERY_CHARGE_TAX): Order
    {
        $template = $this->requireFixture(
            Order::query()->where('business_module', BusinessModule::RETAIL)->where('order_type', 'default_type')->whereHas('details')->whereNotNull('customer_id')->orderBy('id')->first(),
            'retail order with details',
        );
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + 1,
            'seller_is' => $sellerIs,
            'seller_id' => $sellerId,
            'order_status' => 'confirmed',
            'is_shipping_free' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'init_order_amount' => self::STALE_INITIAL_AMOUNT,
        ])->save();

        foreach ($template->details as $detail) {
            $line = $detail->replicate();
            $line->forceFill(['order_id' => $order->id, 'seller_id' => $sellerId])->save();
        }

        $order->forceFill(['total_tax_amount' => (float) $template->details->sum('tax') + $deliveryChargeTax])->save();

        return $order;
    }

    private function stubPanelLayouts(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            $path = self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php';

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, "@yield('content')@stack('script')");
        }

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
