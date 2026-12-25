<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerOrderOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const NOT_FOUND = 404;

    private const ORDER_NOT_FOUND_CODE = 'order_not_found_404';

    private User $attacker;

    private Order $victimOrder;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;

        $this->victimOrder = $this->requireFixture(
            Order::query()->where('is_guest', 0)->where('customer_id', '>', 0)->orderBy('id')->first(),
            'order placed by a registered customer',
        );
        $this->attacker = $this->requireFixture(
            User::query()->where('id', '>', 0)->whereKeyNot($this->victimOrder->customer_id)->orderBy('id')->first(),
            'second registered customer',
        );
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public static function readEndpoints(): array
    {
        return [
            'order details' => ['api/v6/customer/orders/{id}'],
            'order items' => ['api/v6/customer/orders/{id}/items'],
            'order invoice' => ['api/v6/customer/orders/{id}/invoice'],
        ];
    }

    public static function dueEndpoints(): array
    {
        return [
            'pay due by wallet' => ['api/v6/customer/orders/{id}/due-payments/wallet'],
            'pay due by cash on delivery' => ['api/v6/customer/orders/{id}/due-payments/cash-on-delivery'],
        ];
    }

    #[DataProvider('readEndpoints')]
    public function test_a_customer_cannot_read_another_customers_order(string $uri): void
    {
        $this->getJson($this->uriFor($uri), $this->actingAsCustomer($this->attacker))
            ->assertStatus(self::NOT_FOUND);
    }

    public function test_the_owner_can_read_their_own_order(): void
    {
        $owner = $this->requireFixture(User::query()->find($this->victimOrder->customer_id), 'owner of the order');

        $this->getJson($this->uriFor('api/v6/customer/orders/{id}'), $this->actingAsCustomer($owner))
            ->assertOk()
            ->assertJsonPath('content.data.id', $this->victimOrder->id);
    }

    public function test_a_customer_cannot_cancel_another_customers_order(): void
    {
        $statusBefore = $this->victimOrder->order_status;

        $this->putJson($this->uriFor('api/v6/customer/orders/{id}/cancel'), [], $this->actingAsCustomer($this->attacker))
            ->assertStatus(self::NOT_FOUND);

        $this->assertSame($statusBefore, Order::query()->whereKey($this->victimOrder->id)->value('order_status'));
    }

    #[DataProvider('dueEndpoints')]
    public function test_a_customer_cannot_pay_another_customers_due_amount(string $uri): void
    {
        $paymentBefore = Order::query()->whereKey($this->victimOrder->id)->first(['payment_status', 'payment_method'])->toArray();

        $this->postJson($this->uriFor($uri), [], $this->actingAsCustomer($this->attacker))
            ->assertStatus(self::NOT_FOUND)
            ->assertJsonPath('identical_code', self::ORDER_NOT_FOUND_CODE);

        $this->assertSame($paymentBefore, Order::query()->whereKey($this->victimOrder->id)->first(['payment_status', 'payment_method'])->toArray());
    }

    private function uriFor(string $uri): string
    {
        return '/'.str_replace('{id}', (string) $this->victimOrder->id, $uri);
    }
}
