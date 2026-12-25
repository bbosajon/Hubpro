<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\CouponService;
use App\Services\New\ReviewService;
use App\Services\New\ShippingMethodService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QueryBuilderWriteInvalidationTest extends TestCase
{
    use DatabaseTransactions;

    private const PROBE_KEY = 'probes.query-builder-write';

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
    }

    public function test_brand_status_toggle_serves_a_fresh_catalog_read(): void
    {
        $brandId = DB::table('brands')->insertGetId([
            'name' => 'Query builder brand',
            'slug' => 'query-builder-brand-'.uniqid(),
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->warmProbes(groups: [CacheGroup::BRANDS, CacheGroup::PRODUCTS]);

        $this->assertTrue(app(BrandService::class)->updateStatus(id: $brandId, status: false));

        $this->assertProbesAreFresh(groups: [CacheGroup::BRANDS, CacheGroup::PRODUCTS]);
    }

    public function test_shipping_method_status_toggle_serves_a_fresh_shipping_read(): void
    {
        $shippingMethodId = DB::table('shipping_methods')->insertGetId([
            'creator_type' => ShippingMethodService::CREATOR_ADMIN,
            'title' => 'Query builder shipping',
            'cost' => 10,
            'duration' => '2 days',
            'status' => 1,
            'context' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->warmProbes(groups: [CacheGroup::SHIPPING]);

        $this->assertTrue(app(ShippingMethodService::class)->updateStatus(id: $shippingMethodId, status: false));

        $this->assertProbesAreFresh(groups: [CacheGroup::SHIPPING]);
    }

    public function test_review_status_toggle_serves_a_fresh_products_read(): void
    {
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => null,
            'customer_id' => 1,
            'comment' => 'Query builder review',
            'rating' => 4,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->warmProbes(groups: [CacheGroup::PRODUCTS]);

        $this->assertTrue(app(ReviewService::class)->updateStatus(id: $reviewId, status: false));

        $this->assertProbesAreFresh(groups: [CacheGroup::PRODUCTS]);
    }

    public function test_coupon_mass_delete_serves_a_fresh_promotions_read(): void
    {
        $sellerId = (int) DB::table('coupons')->max('seller_id') + 1000;

        DB::table('coupons')->insert([
            'added_by' => CouponService::ADDED_BY_SELLER,
            'business_module' => BusinessModule::RETAIL,
            'coupon_bearer' => CouponService::BEARER_SELLER,
            'seller_id' => $sellerId,
            'title' => 'Query builder coupon',
            'code' => 'QBW'.random_int(10000, 99999),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->warmProbes(groups: [CacheGroup::PROMOTIONS]);

        $deletedCount = app(CouponService::class)->deleteBy(params: [
            'coupon_bearer' => CouponService::BEARER_SELLER,
            'seller_id' => $sellerId,
        ]);

        $this->assertSame(1, $deletedCount);
        $this->assertProbesAreFresh(groups: [CacheGroup::PROMOTIONS]);
    }

    private function warmProbes(array $groups): void
    {
        foreach ($groups as $group) {
            AppCache::remember(group: $group, key: self::PROBE_KEY, build: fn (): string => 'stale');

            $this->assertSame('stale', AppCache::remember(group: $group, key: self::PROBE_KEY, build: fn (): string => 'fresh'));
        }
    }

    private function assertProbesAreFresh(array $groups): void
    {
        foreach ($groups as $group) {
            $this->assertSame('fresh', AppCache::remember(group: $group, key: self::PROBE_KEY, build: fn (): string => 'fresh'), "The {$group} group still served the value cached before the write.");
        }
    }
}
