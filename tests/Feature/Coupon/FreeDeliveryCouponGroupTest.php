<?php

namespace Tests\Feature\Coupon;

use App\Enums\BusinessModule;
use App\Services\New\CouponService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class FreeDeliveryCouponGroupTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const COUPON_SELLER_ID = 9001;

    private const OTHER_SELLER_ID = 9002;

    private const GROUP_SHIPPING_COST = 30.0;

    private string $couponCode;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        $this->couponCode = 'FD'.Str::upper(Str::random(8));
        DB::table('coupons')->insert([
            'added_by' => 'seller',
            'business_module' => BusinessModule::RETAIL,
            'coupon_type' => CouponService::TYPE_FREE_DELIVERY,
            'coupon_bearer' => 'seller',
            'seller_id' => self::COUPON_SELLER_ID,
            'customer_id' => 0,
            'title' => 'Free delivery group test',
            'code' => $this->couponCode,
            'start_date' => now()->subDay()->toDateString(),
            'expire_date' => now()->addDay()->toDateString(),
            'min_purchase' => 0,
            'max_discount' => 0,
            'discount' => 0,
            'discount_type' => 'amount',
            'status' => 1,
            'limit' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_coupon_covers_the_shipping_of_its_own_vendor_group(): void
    {
        $result = $this->groupDiscount(sellerId: self::COUPON_SELLER_ID);

        $this->assertSame(CouponService::TYPE_FREE_DELIVERY, $result['coupon_type']);
        $this->assertEqualsWithDelta(self::GROUP_SHIPPING_COST, (float) $result['discount'], 0.0001);
    }

    public function test_another_vendor_group_gets_no_coupon_at_all(): void
    {
        $result = $this->groupDiscount(sellerId: self::OTHER_SELLER_ID);

        $this->assertNull($result['coupon_type']);
        $this->assertEqualsWithDelta(0, (float) $result['discount'], 0.0001);
    }

    private function groupDiscount(int $sellerId): array
    {
        return app(CouponService::class)->calculateGroupCouponDiscount(
            couponCode: $this->couponCode,
            customerId: 1,
            customerCouponOrderGroupCount: 0,
            applicableAmount: 100,
            discountAmount: self::GROUP_SHIPPING_COST,
            groupCartItems: [['seller_id' => $sellerId, 'seller_is' => 'seller', 'price' => 100, 'discount' => 0, 'quantity' => 1]],
            groupShippingCost: self::GROUP_SHIPPING_COST,
        );
    }
}
