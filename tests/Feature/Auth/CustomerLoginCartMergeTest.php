<?php

namespace Tests\Feature\Auth;

use App\Listeners\CustomerLoginMergeCartListener;
use App\Models\Cart;
use App\Models\User;
use App\Services\New\CartService;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerLoginCartMergeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const GUEST_ID = 987654321;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipWhenApiDatabaseUnavailable();
    }

    public function test_the_listener_is_registered_on_login_and_is_synchronous(): void
    {
        Event::fake();

        Event::assertListening(Login::class, CustomerLoginMergeCartListener::class);
        $this->assertNotContains(ShouldQueue::class, class_implements(CustomerLoginMergeCartListener::class));
    }

    public function test_a_customer_guard_login_moves_the_session_guest_cart(): void
    {
        $customer = $this->createCustomer();
        $this->addGuestCartLine(productId: 11);

        $this->withSession(['guest_id' => self::GUEST_ID]);
        auth('customer')->login($customer);

        $this->assertSame(0, $this->guestLineCount());
        $this->assertSame(1, $this->customerLineCount(customerId: (int) $customer->id, productId: 11));
    }

    public function test_a_login_on_another_guard_leaves_the_guest_cart_alone(): void
    {
        $customer = $this->createCustomer();
        $this->addGuestCartLine(productId: 12);

        $this->withSession(['guest_id' => self::GUEST_ID]);
        app(CustomerLoginMergeCartListener::class)->handle(new Login('web', $customer, false));

        $this->assertSame(1, $this->guestLineCount());
    }

    public function test_a_login_without_a_guest_id_moves_nothing(): void
    {
        $customer = $this->createCustomer();
        $this->addGuestCartLine(productId: 13);

        auth('customer')->login($customer);

        $this->assertSame(1, $this->guestLineCount());
    }

    public function test_moving_the_same_guest_cart_twice_leaves_one_line_per_product(): void
    {
        $customer = $this->createCustomer();
        $this->addGuestCartLine(productId: 14);
        $service = app(CartService::class);

        $service->moveGuestCartToCustomer(guestId: self::GUEST_ID, customerId: (int) $customer->id);
        $service->moveGuestCartToCustomer(guestId: self::GUEST_ID, customerId: (int) $customer->id);
        $service->moveGuestCartToCustomer(guestId: null, customerId: (int) $customer->id);

        $this->assertSame(1, $this->customerLineCount(customerId: (int) $customer->id, productId: 14));
    }

    public function test_a_merged_line_replaces_the_customer_line_for_the_same_product(): void
    {
        $customer = $this->createCustomer();
        $this->addGuestCartLine(productId: 15);
        $this->addCustomerCartLine(customerId: (int) $customer->id, productId: 15);

        app(CartService::class)->moveGuestCartToCustomer(guestId: self::GUEST_ID, customerId: (int) $customer->id);

        $this->assertSame(1, $this->customerLineCount(customerId: (int) $customer->id, productId: 15));
    }

    private function createCustomer(): User
    {
        return User::query()->create([
            'name' => 'Cart',
            'f_name' => 'Cart',
            'l_name' => 'Merge',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(10).'@cart-merge.test',
            'password' => bcrypt('password'),
            'is_active' => 1,
        ]);
    }

    private function addGuestCartLine(int $productId): void
    {
        Cart::query()->create([
            'customer_id' => self::GUEST_ID,
            'is_guest' => CartService::GUEST,
            'cart_group_id' => CartService::GUEST_CART_GROUP_PREFIX.'-'.self::GUEST_ID,
            'product_id' => $productId,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'quantity' => 1,
            'variant' => '',
        ]);
    }

    private function addCustomerCartLine(int $customerId, int $productId): void
    {
        Cart::query()->create([
            'customer_id' => $customerId,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customerId.'-existing',
            'product_id' => $productId,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'quantity' => 1,
            'variant' => '',
        ]);
    }

    private function guestLineCount(): int
    {
        return Cart::query()->where(['customer_id' => self::GUEST_ID, 'is_guest' => CartService::GUEST])->count();
    }

    private function customerLineCount(int $customerId, int $productId): int
    {
        return Cart::query()->where(['customer_id' => $customerId, 'is_guest' => CartService::CUSTOMER, 'product_id' => $productId])->count();
    }
}
