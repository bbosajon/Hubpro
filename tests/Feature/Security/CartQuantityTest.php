<?php

namespace Tests\Feature\Security;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\CartShippingService;
use App\Services\New\ShippingMethodService;
use App\Services\New\ShippingTypeService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CartQuantityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private User $customer;

    private Model $product;

    private Cart $row;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        RequestMemo::flush();

        $this->customer = $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->first(), 'active customer');
        $this->product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->active()
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where('added_by', 'admin')
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('unit_price', '>', 0)
                ->where('current_stock', '>', 5)
                ->first(),
            'active in-house retail physical product without variations',
        );

        Cart::query()->where('customer_id', $this->customer->id)->delete();
        $this->row = $this->addRow(quantity: 2);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public static function invalidQuantities(): array
    {
        return [
            'negative' => [-1],
            'zero' => [0],
            'fraction' => [1.5],
        ];
    }

    #[DataProvider('invalidQuantities')]
    public function test_the_api_refuses_an_invalid_quantity_and_keeps_the_stored_one(int|float $quantity): void
    {
        $this->putJson('/api/v6/customer/cart/items/'.$this->row->id, ['quantity' => $quantity], $this->actingAsCustomer($this->customer))
            ->assertStatus(422);

        $this->assertSame(2, (int) $this->row->fresh()->quantity);
    }

    #[DataProvider('invalidQuantities')]
    public function test_the_api_refuses_an_invalid_quantity_when_adding_to_the_cart(int|float $quantity): void
    {
        $this->postJson('/api/v6/customer/cart/items', ['id' => $this->product->id, 'quantity' => $quantity], $this->actingAsCustomer($this->customer))
            ->assertStatus(422);

        $this->assertSame(1, Cart::query()->where('customer_id', $this->customer->id)->count());
    }

    #[DataProvider('invalidQuantities')]
    public function test_the_web_endpoint_refuses_an_invalid_quantity_and_keeps_the_stored_one(int|float $quantity): void
    {
        $this->actingAs($this->customer, 'customer')
            ->postJson('/cart/update-quantity', ['key' => $this->row->id, 'quantity' => $quantity])
            ->assertStatus(422);

        $this->assertSame(2, (int) $this->row->fresh()->quantity);
    }

    #[DataProvider('invalidQuantities')]
    public function test_the_web_add_to_cart_endpoint_refuses_an_invalid_quantity(int|float $quantity): void
    {
        $this->actingAs($this->customer, 'customer')
            ->postJson('/cart/add', ['id' => $this->product->id, 'quantity' => $quantity])
            ->assertStatus(422);

        $this->assertSame(1, Cart::query()->where('customer_id', $this->customer->id)->count());
    }

    #[DataProvider('invalidQuantities')]
    public function test_the_guest_web_endpoint_refuses_an_invalid_quantity_and_keeps_the_stored_one(int|float $quantity): void
    {
        $guestRow = $this->addGuestRow(guestId: 'guest-qty-'.Str::random(8), quantity: 2);

        $this->withSession(['guest_id' => $guestRow->customer_id])
            ->postJson('/cart/update-quantity-guest', ['key' => $guestRow->id, 'quantity' => $quantity])
            ->assertStatus(422);

        $this->assertSame(2, (int) $guestRow->fresh()->quantity);
    }

    public function test_the_guest_web_endpoint_accepts_a_valid_quantity(): void
    {
        $guestRow = $this->addGuestRow(guestId: 'guest-qty-'.Str::random(8), quantity: 2);

        $this->withSession(['guest_id' => $guestRow->customer_id])
            ->postJson('/cart/update-quantity-guest', ['key' => $guestRow->id, 'quantity' => 3])
            ->assertOk();

        $this->assertSame(3, (int) $guestRow->fresh()->quantity);
    }

    public function test_the_service_refuses_a_quantity_below_the_minimum_order_quantity(): void
    {
        $result = app(CartService::class)->updateItemQuantity(
            cartItem: $this->row,
            product: $this->product,
            quantity: 0,
            isBuyNow: false,
            customerId: $this->customer->id,
            guestId: null,
        );

        $this->assertSame(CartService::STATUS_FAILED, $result['status']);
        $this->assertSame(CartService::REASON_BELOW_MINIMUM_ORDER_QUANTITY, $result['reason']);
        $this->assertSame(2, (int) $this->row->fresh()->quantity);
    }

    public function test_a_valid_quantity_is_accepted_as_an_integer_or_a_numeric_string(): void
    {
        $headers = $this->actingAsCustomer($this->customer);

        $this->putJson('/api/v6/customer/cart/items/'.$this->row->id, ['quantity' => 3], $headers)->assertOk();
        $this->assertSame(3, (int) $this->row->fresh()->quantity);

        $this->putJson('/api/v6/customer/cart/items/'.$this->row->id, ['quantity' => '4'], $headers)->assertOk();
        $this->assertSame(4, (int) $this->row->fresh()->quantity);
    }

    #[DataProvider('forcedQuantities')]
    public function test_a_cart_row_forced_below_the_minimum_blocks_checkout(int $quantity): void
    {
        Cart::query()->whereKey($this->row->id)->update(['quantity' => $quantity]);

        $blockers = app(CartService::class)->getCheckoutBlockers(
            customerId: $this->customer->id,
            sessionGuestId: null,
            requestGuestId: null,
            activeShippingMethodCounts: [],
        );

        $this->assertSame(CartService::STATUS_FAILED, $blockers['status']);
        $reasons = array_column($blockers['blockers'], 'reason');
        $this->assertContains(CartService::REASON_BELOW_MINIMUM_ORDER_QUANTITY, $reasons);
        $this->assertNotContains(CartService::REASON_UNAVAILABLE_PRODUCT, $reasons);

        $blocker = collect($blockers['blockers'])->firstWhere('reason', CartService::REASON_BELOW_MINIMUM_ORDER_QUANTITY);
        $this->assertSame($this->product->name, $blocker['product_name']);
        $this->assertGreaterThanOrEqual(1, $blocker['minimum_order_qty']);
    }

    public static function forcedQuantities(): array
    {
        return [
            'negative' => [-3],
            'zero' => [0],
        ];
    }

    public function test_the_wallet_placement_api_refuses_a_non_positive_payable_amount(): void
    {
        $balanceBefore = $this->customer->wallet_balance;
        $this->satisfyPlacementPreconditions();

        $this->app->bind(CartService::class, fn ($app) => new class(cart: $app->make(Cart::class), shippingTypeService: $app->make(ShippingTypeService::class), cartShippingService: $app->make(CartShippingService::class)) extends CartService
        {
            public function getPayableAmount(iterable $vendorWiseCartList): float
            {
                return -10.0;
            }
        });

        $this->postJson('/api/v6/customer/orders/wallet', [], $this->actingAsCustomer($this->customer))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'order_payable_amount_invalid_422');

        $this->assertEquals($balanceBefore, $this->customer->fresh()->wallet_balance);
    }

    private function satisfyPlacementPreconditions(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'minimum_order_amount_status'], ['value' => 0]);
        DB::table('cart_shippings')->insert([
            'cart_group_id' => $this->row->cart_group_id,
            'shipping_method_id' => $this->activeInHouseShippingMethodId(),
            'shipping_cost' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function activeInHouseShippingMethodId(): int
    {
        return (int) ShippingMethod::query()->create([
            'creator_id' => ShippingMethodService::IN_HOUSE_CREATOR_ID,
            'creator_type' => ShippingMethodService::CREATOR_ADMIN,
            'title' => 'Cart quantity shipping fixture',
            'duration' => '3 days',
            'cost' => 0,
            'status' => 1,
            'context' => BusinessModule::RETAIL,
        ])->id;
    }

    private function addRow(int $quantity): Cart
    {
        return $this->createRow(ownerId: $this->customer->id, isGuest: CartService::CUSTOMER, quantity: $quantity);
    }

    private function addGuestRow(string $guestId, int $quantity): Cart
    {
        return $this->createRow(ownerId: $guestId, isGuest: CartService::GUEST, quantity: $quantity);
    }

    private function createRow(int|string $ownerId, int|string $isGuest, int $quantity): Cart
    {
        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $ownerId,
            'is_guest' => $isGuest,
            'cart_group_id' => $ownerId.'-'.Str::random(5).'-'.time(),
            'product_id' => $this->product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => $quantity,
            'price' => $this->product->unit_price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $this->product->slug,
            'name' => $this->product->name,
            'thumbnail' => $this->product->thumbnail,
            'seller_id' => CartService::IN_HOUSE_CART_SELLER_ID,
            'seller_is' => 'admin',
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }
}
