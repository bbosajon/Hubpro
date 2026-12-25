<?php

namespace Tests\Feature\Pos;

use App\Enums\SessionKey;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorCartPortTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const OTHER_VENDOR = 2;

    private const VENDOR_PRODUCT = 6;

    private const UNIT_PRICE = 100.0;

    private const STOCK = 50;

    private const WALK_IN_CART = 'walk-in-customer-vendorport01';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->requireFixture(DB::table('products')->where(['id' => self::VENDOR_PRODUCT, 'added_by' => 'seller', 'user_id' => self::VENDOR])->first(), 'a vendor product');
        DB::table('products')->where('id', self::VENDOR_PRODUCT)->update(['current_stock' => self::STOCK, 'unit_price' => self::UNIT_PRICE, 'discount' => 0, 'discount_type' => 'flat']);
        DB::table('products_retail')->where('product_id', self::VENDOR_PRODUCT)->update(['variation' => json_encode([])]);
        DB::table('stock_clearance_products')->where('product_id', self::VENDOR_PRODUCT)->delete();
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);

        $this->actingAs(Seller::query()->findOrFail(self::VENDOR), 'seller');
        $this->withSession([
            'local' => 'en',
            SessionKey::CURRENT_USER => self::WALK_IN_CART,
            SessionKey::CART_NAME => [self::WALK_IN_CART],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_coupon_survives_adding_another_unit_and_is_recomputed_on_the_new_total(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $code = $this->coupon(['discount_type' => 'percentage', 'discount' => 10, 'max_discount' => 100000]);
        $this->applyCoupon(code: $code)->assertOk()->assertJsonPath('coupon', 'success');
        $this->assertEqualsWithDelta(20, (float) $this->cart()['coupon_discount'], 0.001);

        $response = $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => self::VENDOR_PRODUCT, 'quantity' => 1, 'quantity_in_cart' => 3])->assertOk();

        $response->assertJsonPath('inCartData', 1)->assertJsonPath('adjustmentNotices', []);
        $this->assertSame($code, $this->cart()['coupon_code']);
        $this->assertEqualsWithDelta(30, (float) $this->cart()['coupon_discount'], 0.001);
        $this->assertSame(3, $this->lines()[0]['quantity']);
    }

    public function test_removing_a_line_below_the_coupon_minimum_purchase_drops_the_coupon_with_a_notice(): void
    {
        $secondProduct = $this->insertProductFor(vendorId: self::VENDOR);
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1);
        $this->addToCart(productId: $secondProduct, quantity: 1);
        $this->applyCoupon(code: $this->coupon(['min_purchase' => 150]))->assertOk()->assertJsonPath('coupon', 'success');

        $response = $this->post(route('vendor.retail.pos.cart-remove'), ['id' => $secondProduct, 'variant' => ''])->assertOk();

        $response->assertJsonPath('adjustmentNotices', ['Coupon removed because the cart no longer meets its minimum purchase']);
        $this->assertArrayNotHasKey('coupon_code', $this->cart());
        $this->assertArrayNotHasKey('coupon_discount', $this->cart());
        $this->assertCount(1, $this->lines());
    }

    public function test_an_amount_extra_discount_above_the_reduced_total_is_removed_with_a_notice(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $this->post(route('vendor.retail.pos.update-discount'), ['type' => 'amount', 'discount' => usdToDefaultCurrency(amount: 150)])
            ->assertOk()->assertJsonPath('extraDiscount', 'success');
        $storedDiscount = (float) $this->cart()['ext_discount'];
        $this->assertGreaterThan(self::UNIT_PRICE, $storedDiscount);
        $this->assertLessThan(self::UNIT_PRICE * 2, $storedDiscount);

        $response = $this->updateQuantity(quantity: 1)->assertOk();

        $response->assertJsonPath('quantityUpdate', 1)
            ->assertJsonPath('adjustmentNotices', ['Extra discount removed because it is more than the cart total']);
        $this->assertArrayNotHasKey('ext_discount', $this->cart());
        $this->assertArrayNotHasKey('ext_discount_type', $this->cart());
    }

    public function test_an_amount_extra_discount_still_below_the_reduced_total_is_kept(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $this->post(route('vendor.retail.pos.update-discount'), ['type' => 'amount', 'discount' => usdToDefaultCurrency(amount: 50)])
            ->assertOk()->assertJsonPath('extraDiscount', 'success');

        $this->updateQuantity(quantity: 1)->assertOk()->assertJsonPath('adjustmentNotices', []);

        $this->assertSame('amount', $this->cart()['ext_discount_type']);
    }

    public function test_remove_discount_clears_the_extra_discount(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $this->post(route('vendor.retail.pos.update-discount'), ['type' => 'percent', 'discount' => 10])
            ->assertOk()->assertJsonPath('extraDiscount', 'success');
        $this->assertSame('percent', $this->cart()['ext_discount_type']);

        $this->post(route('vendor.retail.pos.remove-discount'))->assertOk()->assertJsonPath('extraDiscount', 'success');

        $this->assertArrayNotHasKey('ext_discount', $this->cart());
        $this->assertArrayNotHasKey('ext_discount_type', $this->cart());
        $this->assertCount(1, $this->lines());
    }

    public function test_a_new_line_reports_its_quantity_for_the_quick_view_field(): void
    {
        $response = $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 4);

        $response->assertJsonPath('requestQuantity', 4);
        $this->assertSame(4, $this->lines()[0]['quantity']);
    }

    public function test_adding_a_zero_quantity_is_refused(): void
    {
        $this->postJson(route('vendor.retail.pos.add-to-cart'), ['id' => self::VENDOR_PRODUCT, 'quantity' => 0])->assertStatus(422);

        $this->assertSame([], $this->lines());
    }

    public function test_updating_a_line_to_a_zero_quantity_is_refused(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);

        $this->postJson(route('vendor.retail.pos.quantity-update'), ['key' => self::VENDOR_PRODUCT, 'quantity' => 0, 'variant' => ''])->assertStatus(422);

        $this->assertSame(2, $this->lines()[0]['quantity']);
    }

    public function test_a_percent_extra_discount_above_one_hundred_is_refused(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);

        $this->postJson(route('vendor.retail.pos.update-discount'), ['type' => 'percent', 'discount' => 150])->assertStatus(422);

        $this->assertArrayNotHasKey('ext_discount', $this->cart());
    }

    public function test_switching_to_a_customer_who_does_not_exist_is_refused(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1);
        $missingCustomerId = (int) DB::table('users')->max('id') + 1000;

        $this->postJson(route('vendor.retail.pos.change-customer'), ['user_id' => $missingCustomerId])->assertStatus(422);

        $this->assertSame(self::WALK_IN_CART, session(SessionKey::CURRENT_USER));
        $this->assertCount(1, $this->lines());
        $this->assertNull(session('saved-customer-'.$missingCustomerId));
    }

    public function test_cancelling_a_cart_that_is_not_on_hold_is_refused(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1);

        $this->postJson(route('vendor.retail.pos.cancel-order'), ['cart_id' => self::WALK_IN_CART])->assertStatus(422);

        $this->assertCount(1, $this->lines());
    }

    public function test_resuming_a_cart_that_is_not_on_hold_is_refused(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1);

        $this->get(route('vendor.retail.pos.change-cart', ['cart_id' => 'walk-in-customer-notonhold1']))
            ->assertRedirect()
            ->assertSessionHasErrors('cart_id');

        $this->assertSame(self::WALK_IN_CART, session(SessionKey::CURRENT_USER));
    }

    public function test_opening_the_pos_without_a_cart_registers_a_random_walk_in_cart(): void
    {
        session()->forget([SessionKey::CURRENT_USER, SessionKey::CART_NAME]);

        $this->get(route('vendor.retail.pos.index'))->assertOk();

        $cartId = session(SessionKey::CURRENT_USER);
        $this->assertMatchesRegularExpression('/^walk-in-customer-[a-z0-9]{10}$/', (string) $cartId);
        $this->assertSame([$cartId], session(SessionKey::CART_NAME));
    }

    public function test_a_walk_in_cart_is_carried_to_a_customer_without_a_cart(): void
    {
        $customerId = $this->customerIds(count: 1)[0];
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);

        $response = $this->changeCustomer(customerId: $customerId)->assertOk();

        $customerCartId = 'saved-customer-'.$customerId;
        $response->assertJsonPath('adjustmentNotices', [])->assertJsonPath('holdNotices', [])->assertJsonPath('totalHoldOrders', 0);
        $this->assertSame($customerCartId, session(SessionKey::CURRENT_USER));
        $this->assertNull(session(self::WALK_IN_CART));
        $customerLines = array_values(array_filter(session($customerCartId), 'is_array'));
        $this->assertCount(1, $customerLines);
        $this->assertSame(2, $customerLines[0]['quantity']);
        $this->assertEquals($customerId, $customerLines[0]['customerId']);
    }

    public function test_a_walk_in_coupon_is_dropped_with_a_notice_when_the_cart_moves_to_a_customer(): void
    {
        $customerId = $this->customerIds(count: 1)[0];
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $this->applyCoupon(code: $this->coupon())->assertOk()->assertJsonPath('coupon', 'success');

        $response = $this->changeCustomer(customerId: $customerId)->assertOk();

        $customerCartId = 'saved-customer-'.$customerId;
        $response->assertJsonPath('adjustmentNotices', ['Coupon removed because the customer changed. Apply it again for this customer']);
        $this->assertArrayNotHasKey('coupon_code', session($customerCartId));
        $this->assertArrayNotHasKey('coupon_discount', session($customerCartId));
        $this->assertCount(1, array_filter(session($customerCartId), 'is_array'));
    }

    public function test_switching_away_from_a_customer_cart_parks_it_on_hold(): void
    {
        [$firstCustomerId, $secondCustomerId] = $this->customerIds(count: 2);
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);
        $this->changeCustomer(customerId: $firstCustomerId)->assertOk();

        $response = $this->changeCustomer(customerId: $secondCustomerId)->assertOk();

        $firstCartId = 'saved-customer-'.$firstCustomerId;
        $response->assertJsonPath('totalHoldOrders', 1)->assertJsonPath('adjustmentNotices', []);
        $this->assertNotEmpty($response->json('holdNotices'));
        $this->assertSame('saved-customer-'.$secondCustomerId, session(SessionKey::CURRENT_USER));
        $parkedLines = array_values(array_filter(session($firstCartId), 'is_array'));
        $this->assertCount(1, $parkedLines);
        $this->assertTrue($parkedLines[0]['customerOnHold']);
    }

    public function test_a_held_cart_is_listed_and_can_be_cancelled(): void
    {
        $this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2);

        $this->get(route('vendor.retail.pos.new-cart-id'))->assertRedirect(route('vendor.retail.pos.index'));

        $this->assertNotSame(self::WALK_IN_CART, session(SessionKey::CURRENT_USER));
        $this->assertTrue($this->lines()[0]['customerOnHold']);
        $listing = $this->post(route('vendor.retail.pos.view-hold-orders'))->assertOk();
        $listing->assertJsonPath('totalHoldOrders', 1);
        $this->assertStringContainsString('data-cart-id="'.self::WALK_IN_CART.'"', (string) $listing->json('view'));

        $cancel = $this->postJson(route('vendor.retail.pos.cancel-order'), ['cart_id' => self::WALK_IN_CART])->assertOk();

        $cancel->assertJsonPath('message', 'Held order cancelled')->assertJsonPath('totalHoldOrders', 0);
        $this->assertNull(session(self::WALK_IN_CART));
    }

    public function test_holding_an_empty_cart_keeps_the_current_cart(): void
    {
        $this->get(route('vendor.retail.pos.new-cart-id'))->assertRedirect(route('vendor.retail.pos.index'));

        $this->assertSame(self::WALK_IN_CART, session(SessionKey::CURRENT_USER));
        $this->post(route('vendor.retail.pos.view-hold-orders'))->assertOk()->assertJsonPath('totalHoldOrders', 0);
    }

    public function test_another_vendors_line_smuggled_into_the_session_is_left_out_of_the_cart_total(): void
    {
        $ownPayable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1));
        $this->assertGreaterThan(0, $ownPayable);
        $otherVendorProduct = $this->insertProductFor(vendorId: self::OTHER_VENDOR, unitPrice: 9999);
        $cart = $this->cart();
        $cart[] = [...$this->lines()[0], 'id' => $otherVendorProduct, 'price' => 9999.0, 'name' => 'Smuggled product'];
        session()->put(self::WALK_IN_CART, $cart);

        $cartIdsPayable = $this->payableAmount($this->get(route('vendor.retail.pos.get-cart-ids'))->assertOk());
        $addPayable = $this->payableAmount($this->post(route('vendor.retail.pos.add-to-cart'), ['id' => self::VENDOR_PRODUCT, 'quantity' => 1, 'quantity_in_cart' => 1])->assertOk());

        $this->assertEqualsWithDelta($ownPayable, $cartIdsPayable, 0.001);
        $this->assertEqualsWithDelta($ownPayable, $addPayable, 0.001);
    }

    public function test_the_variant_price_clamps_the_requested_quantity_to_the_physical_stock(): void
    {
        $this->post(route('vendor.retail.pos.get-variant-price'), ['id' => self::VENDOR_PRODUCT, 'quantity' => 999])
            ->assertOk()
            ->assertJsonPath('requestQuantity', self::STOCK);
    }

    public function test_the_variant_price_of_another_vendors_product_is_not_found(): void
    {
        $otherVendorProduct = $this->insertProductFor(vendorId: self::OTHER_VENDOR);

        $this->post(route('vendor.retail.pos.get-variant-price'), ['id' => $otherVendorProduct, 'quantity' => 1])->assertNotFound();
    }

    private function addToCart(int $productId, int $quantity): TestResponse
    {
        return $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => $productId, 'quantity' => $quantity])->assertOk();
    }

    private function updateQuantity(int $quantity): TestResponse
    {
        return $this->post(route('vendor.retail.pos.quantity-update'), ['key' => self::VENDOR_PRODUCT, 'quantity' => $quantity, 'variant' => '']);
    }

    private function applyCoupon(string $code): TestResponse
    {
        return $this->postJson(route('vendor.retail.pos.coupon-discount'), ['coupon_code' => $code]);
    }

    private function changeCustomer(int $customerId): TestResponse
    {
        return $this->post(route('vendor.retail.pos.change-customer'), ['user_id' => $customerId]);
    }

    private function customerIds(int $count): array
    {
        $customerIds = DB::table('users')->where('id', '!=', 0)->orderBy('id')->limit($count)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->requireFixture(count($customerIds) === $count ? $customerIds : null, $count.' customers');

        return $customerIds;
    }

    private function insertProductFor(int $vendorId, float $unitPrice = self::UNIT_PRICE): int
    {
        $product = (array) DB::table('products')->where('id', self::VENDOR_PRODUCT)->first();
        unset($product['id']);

        return (int) DB::table('products')->insertGetId([
            ...$product,
            'user_id' => $vendorId,
            'added_by' => 'seller',
            'unit_price' => $unitPrice,
            'slug' => 'vendor-port-'.Str::lower(Str::random(10)),
            'current_stock' => self::STOCK,
        ]);
    }

    private function cart(): array
    {
        return session(self::WALK_IN_CART) ?? [];
    }

    private function lines(): array
    {
        return array_values(array_filter($this->cart(), 'is_array'));
    }

    private function payableAmount(TestResponse $response): float
    {
        preg_match('/name="amount"[^>]*value="([^"]*)"/', (string) $response->json('view'), $matches);

        return (float) ($matches[1] ?? -1);
    }

    private function coupon(array $overrides = []): string
    {
        $code = 'PW'.Str::upper(Str::random(10));

        DB::table('coupons')->insert([
            'added_by' => 'seller',
            'business_module' => 'retail',
            'coupon_type' => 'discount_on_purchase',
            'coupon_bearer' => 'seller',
            'seller_id' => self::VENDOR,
            'customer_id' => 0,
            'title' => 'POS coupon',
            'code' => $code,
            'start_date' => now()->subDay()->toDateString(),
            'expire_date' => now()->addDay()->toDateString(),
            'min_purchase' => 0,
            'max_discount' => 5,
            'discount' => 5,
            'discount_type' => 'amount',
            'status' => 1,
            'limit' => 10,
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ]);

        return $code;
    }
}
