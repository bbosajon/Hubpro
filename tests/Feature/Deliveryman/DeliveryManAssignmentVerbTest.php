<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManAssignmentVerbTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        Queue::fake();
    }

    public static function assignmentRoutes(): array
    {
        return [
            'admin' => ['admin.retail.orders.add-delivery-man'],
            'vendor' => ['vendor.retail.orders.add-delivery-man'],
        ];
    }

    #[DataProvider('assignmentRoutes')]
    public function test_the_assignment_route_accepts_post_only(string $routeName): void
    {
        $route = Route::getRoutes()->getByName($routeName);

        $this->assertNotNull($route);
        $this->assertContains('POST', $route->methods());
        $this->assertNotContains('GET', $route->methods());
    }

    public function test_an_admin_get_link_does_not_assign_a_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $order = $this->createOrder(seller: null);

        $this->actingAs($this->admin(), 'admin')
            ->get('admin/retail/orders/add-delivery-man/'.$order->id.'/'.$deliveryMan->id)
            ->assertStatus(405);

        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
    }

    public function test_an_admin_assigns_a_delivery_man_with_post(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $order = $this->createOrder(seller: null);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.orders.add-delivery-man', ['order_id' => $order->id, 'd_man_id' => $deliveryMan->id]))
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertSame($deliveryMan->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
    }

    public function test_a_vendor_get_link_does_not_assign_a_delivery_man(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $order = $this->createOrder(seller: $seller);

        $this->actingAs($seller, 'seller')
            ->get('vendor/retail/orders/add-delivery-man/'.$order->id.'/'.$deliveryMan->id)
            ->assertStatus(405);

        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
    }

    public function test_both_panel_scripts_post_the_assignment_with_a_csrf_header(): void
    {
        foreach (['admin', 'vendor'] as $panel) {
            $script = file_get_contents(public_path('assets/back-end/js/'.$panel.'/order.js'));
            $start = strpos($script, '$("#addDeliveryMan").on(\'change\'');
            $handler = substr($script, $start, 600);

            $this->assertStringContainsString('type: "POST"', $handler, $panel);
            $this->assertStringContainsString("'X-CSRF-TOKEN'", $handler, $panel);
            $this->assertStringNotContainsString('type: "GET"', $handler, $panel);
        }
    }

    private function createOrder(?Seller $seller): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_id' => $seller?->id ?? self::IN_HOUSE_SELLER_ID,
            'seller_is' => $seller === null ? 'admin' : 'seller',
            'shipping_responsibility' => $seller === null ? 'inhouse_shipping' : 'sellerwise_shipping',
            'order_type' => 'default_type',
            'order_group_id' => 'assignment-verb-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'cause' => null,
            'is_pause' => 0,
            'created_at' => now(),
        ])->saveQuietly();

        return $order;
    }

    private function createCustomer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'assignment-verb-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Assign',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'assignment-verb-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
