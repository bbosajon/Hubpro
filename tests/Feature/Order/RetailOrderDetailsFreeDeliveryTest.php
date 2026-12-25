<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RetailOrderDetailsFreeDeliveryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SHIPPING_COST = 40;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/retail-order-details-free-delivery-views';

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

    public function test_the_admin_order_details_subtract_a_free_delivery(): void
    {
        $order = $this->retailOrder(sellerIs: 'admin', sellerId: 1, isShippingFree: true);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertSeeText(translate('Free delivery'));
    }

    public function test_the_vendor_order_details_subtract_a_free_delivery(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $order = $this->retailOrder(sellerIs: 'seller', sellerId: $seller->id, isShippingFree: true);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertSeeText(translate('Free delivery'));
    }

    public function test_a_paid_shipping_fee_shows_no_free_delivery_line(): void
    {
        $order = $this->retailOrder(sellerIs: 'admin', sellerId: 1, isShippingFree: false);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertDontSeeText(translate('Free delivery'));
    }

    private function retailOrder(string $sellerIs, int $sellerId, bool $isShippingFree): Order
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
            'shipping_cost' => self::SHIPPING_COST,
            'is_shipping_free' => $isShippingFree ? 1 : 0,
            'free_delivery_bearer' => $isShippingFree ? 'admin' : null,
            'extra_discount' => $isShippingFree ? self::SHIPPING_COST : 0,
            'extra_discount_type' => $isShippingFree ? 'free_shipping_over_order_amount' : null,
        ])->save();

        foreach ($template->details as $detail) {
            $line = $detail->replicate();
            $line->forceFill(['order_id' => $order->id, 'seller_id' => $sellerId])->save();
        }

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
