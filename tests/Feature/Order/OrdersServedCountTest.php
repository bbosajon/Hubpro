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

class OrdersServedCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/orders-served-count-views';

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

    public function test_a_vendor_order_counts_only_the_vendors_own_delivered_orders_as_served(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $this->retailOrder(sellerIs: 'admin', sellerId: $seller->id, status: 'delivered');
        $this->retailOrder(sellerIs: 'seller', sellerId: $seller->id, status: 'delivered');
        $order = $this->retailOrder(sellerIs: 'seller', sellerId: $seller->id, status: 'confirmed');

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertViewHas('totalDelivered', $this->deliveredCount(sellerIs: 'seller', sellerId: $seller->id));
    }

    public function test_an_in_house_order_counts_only_in_house_delivered_orders_as_served(): void
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
        $this->retailOrder(sellerIs: 'seller', sellerId: 1, status: 'delivered');
        $this->retailOrder(sellerIs: 'admin', sellerId: 1, status: 'delivered');
        $order = $this->retailOrder(sellerIs: 'admin', sellerId: 1, status: 'confirmed');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->assertViewHas('totalDelivered', $this->deliveredCount(sellerIs: 'admin', sellerId: 1));
    }

    private function deliveredCount(string $sellerIs, int $sellerId): int
    {
        return Order::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->where(['seller_is' => $sellerIs, 'seller_id' => $sellerId, 'order_status' => 'delivered'])
            ->count();
    }

    private function retailOrder(string $sellerIs, int $sellerId, string $status): Order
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
            'order_status' => $status,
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
