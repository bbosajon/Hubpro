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

class VendorPosCouponTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const OTHER_VENDOR = 2;

    private const VENDOR_PRODUCT = 6;

    private const UNIT_PRICE = 100.0;

    private const WALK_IN_CART = 'walk-in-customer-vendorcoupon1';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->requireFixture(DB::table('products')->where(['id' => self::VENDOR_PRODUCT, 'added_by' => 'seller', 'user_id' => self::VENDOR])->first(), 'a vendor product');
        DB::table('products')->where('id', self::VENDOR_PRODUCT)->update(['current_stock' => 50, 'unit_price' => self::UNIT_PRICE, 'discount' => 0, 'discount_type' => 'flat']);
        DB::table('products_retail')->where('product_id', self::VENDOR_PRODUCT)->update(['variation' => json_encode([])]);
        DB::table('stock_clearance_products')->where('product_id', self::VENDOR_PRODUCT)->delete();
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);

        $this->actingAs(Seller::query()->findOrFail(self::VENDOR), 'seller');
        $this->withSession([
            SessionKey::CURRENT_USER => self::WALK_IN_CART,
            SessionKey::CART_NAME => [self::WALK_IN_CART],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_an_own_coupon_is_applied_with_the_server_discount(): void
    {
        $this->addToCart(quantity: 2);
        $code = $this->coupon(['discount_type' => 'percentage', 'discount' => 10, 'max_discount' => 15]);

        $this->applyCoupon(code: $code)->assertOk()->assertJsonPath('coupon', 'success');

        $cart = session(self::WALK_IN_CART);
        $this->assertSame($code, $cart['coupon_code']);
        $this->assertEqualsWithDelta(15, (float) $cart['coupon_discount'], 0.001);
    }

    public function test_another_vendors_coupon_is_refused(): void
    {
        $this->addToCart(quantity: 1);

        $this->applyCoupon(code: $this->coupon(['seller_id' => self::OTHER_VENDOR]))->assertOk()->assertJsonPath('coupon', 'coupon_invalid');

        $this->assertArrayNotHasKey('coupon_code', session(self::WALK_IN_CART));
    }

    public function test_a_coupon_worth_more_than_the_cart_is_refused(): void
    {
        $this->addToCart(quantity: 1);

        $this->applyCoupon(code: $this->coupon(['discount' => self::UNIT_PRICE * 2, 'max_discount' => self::UNIT_PRICE * 2]))
            ->assertOk()->assertJsonPath('coupon', 'amount_low');
    }

    public function test_a_coupon_on_an_empty_cart_is_refused(): void
    {
        $this->applyCoupon(code: $this->coupon())->assertOk()->assertJsonPath('coupon', 'cart_empty');
    }

    private function addToCart(int $quantity): void
    {
        $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => self::VENDOR_PRODUCT, 'quantity' => $quantity])->assertOk();
    }

    private function applyCoupon(string $code): TestResponse
    {
        return $this->postJson(route('vendor.retail.pos.coupon-discount'), ['coupon_code' => $code]);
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
