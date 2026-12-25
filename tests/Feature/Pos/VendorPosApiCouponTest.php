<?php

namespace Tests\Feature\Pos;

use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPosApiCouponTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const OTHER_VENDOR = 2;

    private const VENDOR_PRODUCT = 6;

    private const CUSTOMER = 2;

    private const OTHER_CUSTOMER = 4;

    private const UNIT_PRICE = 100.0;

    private const ORDER_ENDPOINT = 'api/v6/seller/pos/orders';

    private const TAX_ENDPOINT = 'api/v6/seller/pos/tax-amount';

    private const CHECK_ENDPOINT = 'api/v6/seller/coupons/check';

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->requireFixture(DB::table('users')->where('id', self::CUSTOMER)->first(), 'a registered customer');
        $this->requireFixture(DB::table('products')->where(['id' => self::VENDOR_PRODUCT, 'added_by' => 'seller', 'user_id' => self::VENDOR])->first(), 'a vendor product');
        DB::table('products')->where('id', self::VENDOR_PRODUCT)->update([
            'current_stock' => 50,
            'unit_price' => self::UNIT_PRICE,
            'discount' => 0,
            'discount_type' => 'flat',
        ]);
        DB::table('products_retail')->where('product_id', self::VENDOR_PRODUCT)->update(['variation' => json_encode([])]);
        DB::table('stock_clearance_products')->where('product_id', self::VENDOR_PRODUCT)->delete();
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1, 'auth_token' => Str::random(50)]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);

        $this->seller = Seller::query()->findOrFail(self::VENDOR);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_valid_coupon_applies_the_server_discount_even_when_the_client_posts_another_amount(): void
    {
        $code = $this->coupon(['discount_type' => 'amount', 'discount' => 15, 'max_discount' => 15]);
        $modifiedCart = $this->taxedCart(quantity: 2, couponDiscountAmount: 15);
        $serverTotal = $this->cartTotal($modifiedCart);

        $response = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => ceil($serverTotal) + 10,
            'coupon_code' => $code,
            'coupon_discount_amount' => 999,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk()->assertJsonPath('identical_code', 'pos_order_placed_200');
        $order = DB::table('orders')->where('id', $response->json('content.data.order_id'))->first();
        $this->assertEqualsWithDelta(15, (float) $order->discount_amount, 0.001);
        $this->assertSame($code, $order->coupon_code);
        $this->assertSame('coupon_discount', $order->discount_type);
        $this->assertSame('seller', $order->coupon_discount_bearer);
        $this->assertEqualsWithDelta($serverTotal, (float) $order->order_amount, 0.01);
    }

    public function test_a_percentage_coupon_is_capped_at_its_maximum_discount(): void
    {
        $code = $this->coupon(['discount_type' => 'percentage', 'discount' => 50, 'max_discount' => 20]);
        $modifiedCart = $this->taxedCart(quantity: 1, couponDiscountAmount: 20);

        $response = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_code' => $code,
            'coupon_discount_amount' => 50,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk();
        $this->assertEqualsWithDelta(20, (float) DB::table('orders')->where('id', $response->json('content.data.order_id'))->value('discount_amount'), 0.001);
    }

    public function test_a_coupon_share_inflated_on_the_lines_is_refused(): void
    {
        $code = $this->coupon(['discount_type' => 'amount', 'discount' => 5, 'max_discount' => 5]);
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_code' => $code,
            'coupon_discount_amount' => 60,
            'modified_cart' => $this->taxedCart(quantity: 1, couponDiscountAmount: 60),
        ])->assertStatus(409)->assertJsonPath('identical_code', 'pos_order_cart_changed_409');

        $this->assertSame($ordersBefore, $this->orderCount());
    }

    public function test_a_coupon_discount_without_a_coupon_code_is_not_applied(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_discount_amount' => 60,
            'modified_cart' => $this->taxedCart(quantity: 1, couponDiscountAmount: 60),
        ])->assertStatus(409)->assertJsonPath('identical_code', 'pos_order_cart_changed_409');

        $this->assertSame($ordersBefore, $this->orderCount());
    }

    public function test_an_order_without_a_coupon_still_places_and_stores_no_discount(): void
    {
        $modifiedCart = $this->taxedCart(quantity: 1, couponDiscountAmount: 0);

        $response = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_discount_amount' => 0,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk()->assertJsonPath('identical_code', 'pos_order_placed_200');
        $order = DB::table('orders')->where('id', $response->json('content.data.order_id'))->first();
        $this->assertNull($order->coupon_code);
        $this->assertNull($order->discount_type);
        $this->assertEqualsWithDelta(0, (float) $order->discount_amount, 0.001);
    }

    public function test_an_admin_coupon_for_every_vendor_borne_by_the_vendor_is_accepted(): void
    {
        $code = $this->coupon(['added_by' => 'admin', 'seller_id' => 0, 'discount_type' => 'amount', 'discount' => 10, 'max_discount' => 10]);

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_code' => $code,
            'modified_cart' => $this->taxedCart(quantity: 1, couponDiscountAmount: 10),
        ])->assertOk()->assertJsonPath('identical_code', 'pos_order_placed_200');
    }

    public function test_an_unknown_coupon_is_refused(): void
    {
        $this->assertCouponRefused(code: 'NOPE'.Str::upper(Str::random(6)), identicalCode: 'coupon_unusable_422');
    }

    public function test_an_inactive_coupon_is_refused(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['status' => 0]), identicalCode: 'coupon_unusable_422');
    }

    public function test_an_expired_coupon_is_refused(): void
    {
        $this->assertCouponRefused(
            code: $this->coupon(['start_date' => now()->subDays(10)->toDateString(), 'expire_date' => now()->subDay()->toDateString()]),
            identicalCode: 'coupon_unusable_422',
        );
    }

    public function test_a_coupon_that_has_not_started_is_refused(): void
    {
        $this->assertCouponRefused(
            code: $this->coupon(['start_date' => now()->addDay()->toDateString(), 'expire_date' => now()->addDays(10)->toDateString()]),
            identicalCode: 'coupon_unusable_422',
        );
    }

    public function test_another_vendors_coupon_is_refused(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['seller_id' => self::OTHER_VENDOR]), identicalCode: 'coupon_unusable_422');
    }

    public function test_an_admin_borne_coupon_is_refused(): void
    {
        $this->assertCouponRefused(
            code: $this->coupon(['added_by' => 'admin', 'coupon_bearer' => 'inhouse', 'seller_id' => self::VENDOR]),
            identicalCode: 'coupon_unusable_422',
        );
    }

    public function test_a_free_delivery_coupon_is_refused(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['coupon_type' => 'free_delivery']), identicalCode: 'coupon_unusable_422');
    }

    public function test_a_wholesale_coupon_is_refused(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['business_module' => 'wholesale']), identicalCode: 'coupon_unusable_422');
    }

    public function test_a_coupon_for_another_customer_is_refused(): void
    {
        $this->assertCouponRefused(
            code: $this->coupon(['customer_id' => self::OTHER_CUSTOMER]),
            identicalCode: 'coupon_customer_mismatch_422',
            customerId: self::CUSTOMER,
        );
    }

    public function test_a_coupon_for_a_named_customer_is_refused_for_a_walk_in_sale(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['customer_id' => self::CUSTOMER]), identicalCode: 'coupon_customer_mismatch_422');
    }

    public function test_a_coupon_the_customer_used_up_is_refused(): void
    {
        $code = $this->coupon(['limit' => 1]);
        $usedOrderId = DB::table('orders')->where('customer_id', self::CUSTOMER)->value('id');
        $this->requireFixture($usedOrderId, 'an order of the customer');
        DB::table('orders')->where('id', $usedOrderId)->update(['coupon_code' => $code, 'customer_type' => 'customer', 'business_module' => 'retail']);

        $this->assertCouponRefused(code: $code, identicalCode: 'coupon_limit_reached_422', customerId: self::CUSTOMER);
    }

    public function test_a_coupon_is_refused_below_its_minimum_purchase(): void
    {
        $this->assertCouponRefused(code: $this->coupon(['min_purchase' => self::UNIT_PRICE * 5]), identicalCode: 'coupon_min_purchase_not_met_422');
    }

    public function test_a_coupon_worth_more_than_the_order_is_refused(): void
    {
        $this->assertCouponRefused(
            code: $this->coupon(['discount_type' => 'amount', 'discount' => self::UNIT_PRICE * 3, 'max_discount' => self::UNIT_PRICE * 3]),
            identicalCode: 'coupon_exceeds_order_total_422',
        );
    }

    public function test_the_coupon_check_answers_the_same_rule_as_placement(): void
    {
        $this->postJson(self::CHECK_ENDPOINT, ['code' => $this->coupon(['seller_id' => self::OTHER_VENDOR]), 'order_amount' => 100], $this->sellerHeaders($this->seller))
            ->assertUnprocessable()->assertJsonPath('identical_code', 'coupon_unusable_422');

        $this->postJson(self::CHECK_ENDPOINT, ['code' => $this->coupon(['discount_type' => 'amount', 'discount' => 150, 'max_discount' => 150]), 'order_amount' => 100], $this->sellerHeaders($this->seller))
            ->assertUnprocessable()->assertJsonPath('identical_code', 'coupon_exceeds_order_total_422');

        $this->postJson(self::CHECK_ENDPOINT, ['code' => $this->coupon(['discount_type' => 'percentage', 'discount' => 10, 'max_discount' => 100]), 'order_amount' => 100], $this->sellerHeaders($this->seller))
            ->assertOk()->assertJsonPath('content.coupon_discount_amount', 10);
    }

    private function assertCouponRefused(string $code, string $identicalCode, int $customerId = 0): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => $customerId,
            'payment_method' => 'cash',
            'paid_amount' => 1000,
            'coupon_code' => $code,
            'coupon_discount_amount' => 5,
            'modified_cart' => $this->taxedCart(quantity: 1, couponDiscountAmount: 5),
        ])->assertUnprocessable()->assertJsonPath('identical_code', $identicalCode);

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(50, (int) DB::table('products')->where('id', self::VENDOR_PRODUCT)->value('current_stock'));
    }

    private function coupon(array $overrides = []): string
    {
        $code = 'PC'.Str::upper(Str::random(10));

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

    private function taxedCart(int $quantity, float $couponDiscountAmount): array
    {
        $response = $this->postJson(self::TAX_ENDPOINT, [
            'cart' => [['id' => self::VENDOR_PRODUCT, 'quantity' => $quantity]],
            'coupon_discount_amount' => $couponDiscountAmount,
        ], $this->sellerHeaders($this->seller))->assertOk();

        return array_map(static fn (array $line): array => array_intersect_key($line, array_flip([
            'id', 'quantity', 'price', 'discounted_price', 'discount', 'applied_tax_amount', 'coupon_discount', 'extra_discount', 'variant', 'variant_key',
        ])), $response->json('content.data.modified_cart'));
    }

    private function cartTotal(array $modifiedCart): float
    {
        return array_sum(array_map(static fn (array $line): float => $line['discounted_price'] * $line['quantity'] + $line['applied_tax_amount'] - ($line['coupon_discount'] ?? 0) - ($line['extra_discount'] ?? 0), $modifiedCart));
    }

    private function placeOrder(array $payload): TestResponse
    {
        return $this->postJson(self::ORDER_ENDPOINT, $payload, $this->sellerHeaders($this->seller));
    }

    private function orderCount(): int
    {
        return DB::table('orders')->count();
    }
}
