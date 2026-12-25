<?php

namespace Tests\Feature\Builder;

use App\Builder\CustomerAuthProvider;
use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use App\Services\New\CartService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BuilderLoginGuestCartMergeTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'builder-merge-pass-1';

    private const GROUP_SUFFIX = '-builder-merge';

    public function test_password_login_moves_the_guest_cart_onto_the_customer(): void
    {
        $customer = $this->customer();
        $product = $this->product();
        $guestId = $this->guestId();
        $guestCartId = $this->insertCart(customerId: $guestId, isGuest: true, product: $product, cartGroupId: CartService::GUEST_CART_GROUP_PREFIX.self::GROUP_SUFFIX);
        session(['guest_id' => $guestId]);

        app(CustomerAuthProvider::class)->loginWithPassword(emailOrPhone: $customer->email, password: self::PASSWORD, fieldType: 'email');

        $cart = Cart::query()->find($guestCartId);
        $this->assertSame($customer->id, Auth::guard('customer')->id());
        $this->assertSame($customer->id, (int) $cart->customer_id);
        $this->assertSame(CartService::CUSTOMER, (int) $cart->is_guest);
        $this->assertSame($customer->id.self::GROUP_SUFFIX, $cart->cart_group_id);
    }

    public function test_login_joins_the_customers_existing_cart_group_and_replaces_the_same_line(): void
    {
        $customer = $this->customer();
        $product = $this->product();
        $guestId = $this->guestId();
        $existingGroupId = $customer->id.'-existing'.self::GROUP_SUFFIX;
        $customerCartId = $this->insertCart(customerId: $customer->id, isGuest: false, product: $product, cartGroupId: $existingGroupId);
        $guestCartId = $this->insertCart(customerId: $guestId, isGuest: true, product: $product, cartGroupId: CartService::GUEST_CART_GROUP_PREFIX.self::GROUP_SUFFIX);
        session(['guest_id' => $guestId]);

        app(CustomerAuthProvider::class)->loginWithPassword(emailOrPhone: $customer->email, password: self::PASSWORD, fieldType: 'email');

        $this->assertNull(Cart::query()->find($customerCartId));
        $cart = Cart::query()->find($guestCartId);
        $this->assertSame($customer->id, (int) $cart->customer_id);
        $this->assertSame($existingGroupId, $cart->cart_group_id);
    }

    private function customer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->whereNotNull('email')->where('email', '!=', '')->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer with an email.');
        }

        $customer->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
        Cart::query()->where(['customer_id' => $customer->id, 'is_guest' => CartService::CUSTOMER])->delete();

        return $customer;
    }

    private function product(): Product
    {
        $product = Product::query()->where('status', 1)->orderBy('id')->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail product.');
        }

        return $product;
    }

    private function guestId(): int
    {
        return (int) DB::table('guest_users')->insertGetId(['ip_address' => '127.0.0.1', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function insertCart(int $customerId, bool $isGuest, Product $product, string $cartGroupId): int
    {
        return (int) Cart::query()->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customerId,
            'is_guest' => $isGuest ? CartService::GUEST : CartService::CUSTOMER,
            'cart_group_id' => $cartGroupId,
            'product_id' => $product->id,
            'product_type' => 'physical',
            'variant' => '',
            'quantity' => 1,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'seller_id' => $product->user_id,
            'seller_is' => $product->added_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
