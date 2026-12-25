<?php

namespace Tests\Feature\Security;

use App\Events\OrderStatusEvent;
use App\Models\Order;
use App\Models\User;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerOrderCancelVerbTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private User $owner;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Event::fake([OrderStatusEvent::class]);

        $this->owner = $this->createCustomer();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_cancel_route_is_post_only(): void
    {
        $route = Route::getRoutes()->getByName('order-cancel');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
    }

    public function test_a_get_request_answers_405_and_leaves_the_order_pending(): void
    {
        $order = $this->createOrder(customer: $this->owner);

        $this->actingAs($this->owner, 'customer')
            ->get('customer/orders/cancel/'.$order->id)
            ->assertStatus(405);

        $this->assertSame(OrderService::STATUS_PENDING, $order->refresh()->order_status);
        $this->assertDatabaseMissing('order_status_histories', ['order_id' => $order->id, 'status' => OrderService::STATUS_CANCELED]);
    }

    public function test_the_legacy_get_url_no_longer_reaches_the_cancel_action(): void
    {
        $order = $this->createOrder(customer: $this->owner);

        $this->actingAs($this->owner, 'customer')->get('order-cancel/'.$order->id)->assertNotFound();

        $this->assertSame(OrderService::STATUS_PENDING, $order->refresh()->order_status);
    }

    public function test_the_owner_cancels_a_pending_cash_on_delivery_order_with_post(): void
    {
        $order = $this->createOrder(customer: $this->owner);

        $this->actingAs($this->owner, 'customer')
            ->post(route('order-cancel', ['id' => $order->id]))
            ->assertRedirect();

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'status' => OrderService::STATUS_CANCELED,
            'user_type' => 'customer',
            'user_id' => $this->owner->id,
        ]);
    }

    public function test_another_customer_cannot_cancel_the_order_with_post(): void
    {
        $order = $this->createOrder(customer: $this->owner);

        $this->actingAs($this->createCustomer(), 'customer')
            ->post(route('order-cancel', ['id' => $order->id]))
            ->assertRedirect();

        $this->assertSame(OrderService::STATUS_PENDING, $order->refresh()->order_status);
    }

    public function test_both_themes_post_the_cancel_with_the_csrf_helper(): void
    {
        $views = [
            'resources/themes/default/web-views/users-profile/account-order-details.blade.php' => 'data-method="post"',
            'resources/themes/theme_aster/theme-views/users-profile/account-order-details/account-order-summary.blade.php' => 'data-method="POST"',
        ];

        foreach ($views as $path => $methodAttribute) {
            $source = file_get_contents(base_path($path));
            $routeAt = strpos($source, "route('order-cancel'");

            $this->assertNotFalse($routeAt, $path);
            $this->assertStringContainsString($methodAttribute, substr($source, max(0, $routeAt - 400), 400), $path);
        }
    }

    private function createOrder(User $customer): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'order_type' => 'default_type',
            'order_group_id' => 'cancel-verb-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'created_at' => now(),
        ])->save();

        return $order;
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Cancel Verb',
            'f_name' => 'Cancel',
            'l_name' => 'Verb',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}
