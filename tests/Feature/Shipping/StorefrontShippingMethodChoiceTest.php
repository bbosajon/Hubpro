<?php

namespace Tests\Feature\Shipping;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\Seller;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\ShippingMethodService;
use App\Services\New\ShippingTypeService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class StorefrontShippingMethodChoiceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const IN_HOUSE_SELLER_ID = 1;

    private Seller $seller;

    private Seller $otherSeller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->pinSellerwiseShipping();

        $sellers = Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->whereHas('shops')->orderBy('id')->limit(2)->get();

        if ($sellers->count() < 2) {
            $this->markTestSkipped('Test database needs two approved sellers with a shop.');
        }

        [$this->seller, $this->otherSeller] = [$sellers[0], $sellers[1]];
        ShippingType::query()->where(['seller_id' => $this->seller->id, 'context' => BusinessModule::RETAIL])->delete();
        ShippingType::query()->create(['seller_id' => $this->seller->id, 'context' => BusinessModule::RETAIL, 'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE]);
    }

    public function test_a_shopper_cannot_pick_another_vendors_shipping_method(): void
    {
        $customer = $this->customer();
        $cartGroupId = $this->cartRow(customer: $customer)->cart_group_id;
        $otherVendorsMethod = $this->shippingMethod(sellerId: (int) $this->otherSeller->id, cost: 0);

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $otherVendorsMethod->id]))
            ->assertJson(['status' => 0]);

        $this->assertFalse(DB::table('cart_shippings')->where('cart_group_id', $cartGroupId)->exists());
    }

    public function test_a_shopper_cannot_pick_an_inactive_shipping_method(): void
    {
        $customer = $this->customer();
        $cartGroupId = $this->cartRow(customer: $customer)->cart_group_id;
        $inactiveMethod = $this->shippingMethod(sellerId: (int) $this->seller->id, cost: 0, status: 0);

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $inactiveMethod->id]))
            ->assertJson(['status' => 0]);

        $this->assertFalse(DB::table('cart_shippings')->where('cart_group_id', $cartGroupId)->exists());
    }

    public function test_a_shopper_cannot_set_the_shipping_of_someone_elses_cart_group(): void
    {
        $owner = $this->customer();
        $cartGroupId = $this->cartRow(customer: $owner)->cart_group_id;
        $method = $this->shippingMethod(sellerId: (int) $this->seller->id, cost: 7);

        $this->actingAs($this->customer(), 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertJson(['status' => 0]);

        $this->assertFalse(DB::table('cart_shippings')->where('cart_group_id', $cartGroupId)->exists());
    }

    public function test_a_shopper_picks_an_offered_method_for_their_own_group(): void
    {
        $customer = $this->customer();
        $cartGroupId = $this->cartRow(customer: $customer)->cart_group_id;
        $method = $this->shippingMethod(sellerId: (int) $this->seller->id, cost: 7);

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertJson(['status' => 1]);

        $this->assertEqualsWithDelta(7, (float) DB::table('cart_shippings')->where('cart_group_id', $cartGroupId)->value('shipping_cost'), 0.0001);
    }

    public function test_checkout_asks_again_when_the_chosen_method_is_turned_off(): void
    {
        $customer = $this->customer();
        $cartGroupId = $this->cartRow(customer: $customer)->cart_group_id;
        $chosenMethod = $this->shippingMethod(sellerId: (int) $this->seller->id, cost: 7);
        $this->shippingMethod(sellerId: (int) $this->seller->id, cost: 9);

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $chosenMethod->id]))
            ->assertJson(['status' => 1]);

        $this->assertNotContains(CartService::REASON_SHOP_SHIPPING_METHOD_REQUIRED, $this->checkoutBlockerReasons(customer: $customer));

        app(ShippingMethodService::class)->updateStatus(id: $chosenMethod->id, status: false);

        $this->assertContains(CartService::REASON_SHOP_SHIPPING_METHOD_REQUIRED, $this->checkoutBlockerReasons(customer: $customer));
    }

    /** @return array<int, string> */
    private function checkoutBlockerReasons(User $customer): array
    {
        $checkout = app(CartService::class)->getCheckoutBlockers(
            customerId: $customer->id,
            sessionGuestId: null,
            requestGuestId: null,
            activeShippingMethodCounts: app(ShippingMethodService::class)->getActiveMethodCountsByCreator(),
        );

        return array_column($checkout['blockers'], 'reason');
    }

    private function shippingMethod(int $sellerId, float $cost, int $status = 1): ShippingMethod
    {
        return ShippingMethod::query()->create([
            'creator_id' => $sellerId,
            'creator_type' => 'seller',
            'title' => 'Choice test '.Str::random(6),
            'cost' => $cost,
            'duration' => '2 days',
            'status' => $status,
            'context' => BusinessModule::RETAIL,
        ]);
    }

    private function cartRow(User $customer): Cart
    {
        $product = $this->requireFixture(Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)->orderBy('id')->first(), 'retail physical product');

        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-'.Str::random(5).'-choice',
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => 1,
            'price' => 100,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => $this->seller->id,
            'seller_is' => 'seller',
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }

    private function customer(): User
    {
        return User::query()->create([
            'name' => 'Shipping Choice',
            'f_name' => 'Shipping',
            'l_name' => 'Choice',
            'email' => 'shipping-choice-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}
