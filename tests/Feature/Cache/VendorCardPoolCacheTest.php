<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\VendorStatus;
use App\Models\Review;
use App\Models\Seller;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\VendorService;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VendorCardPoolCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const POOL_CACHE_KEY = 'vendors.card-pool';

    private const POOL_GROUPS = [CacheGroup::SHOPS, CacheGroup::PRODUCTS];

    private const POOL_SIZE = 50;

    private const MORE_VENDORS_LIMIT = 8;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_the_pool_is_stored_under_one_key_and_a_warm_pick_runs_no_query(): void
    {
        $this->requireEligibleVendors();

        [$cold, $coldQueries] = $this->countQueries(fn (): Collection => $this->vendorService()->getRandomApprovedVendors(limit: self::MORE_VENDORS_LIMIT));
        [$warm, $warmQueries] = $this->countQueries(fn (): Collection => $this->vendorService()->getRandomApprovedVendors(limit: self::MORE_VENDORS_LIMIT));

        $pool = AppCache::get(group: self::POOL_GROUPS, key: self::POOL_CACHE_KEY);

        $this->assertIsArray($pool);
        $this->assertCount(min(self::POOL_SIZE, $this->countEligibleVendors()), $pool);
        $this->assertGreaterThan(0, $coldQueries);
        $this->assertSame(0, $warmQueries);
        $this->assertNotEmpty($cold);
        $this->assertCount(min(self::MORE_VENDORS_LIMIT, count($pool)), $warm);
    }

    public function test_picked_vendors_are_distinct_approved_have_a_shop_and_carry_the_card_figures(): void
    {
        $this->requireEligibleVendors();

        $vendors = $this->vendorService()->getRandomApprovedVendors(limit: self::MORE_VENDORS_LIMIT);
        $vendorIds = $vendors->pluck('id')->all();

        $this->assertLessThanOrEqual(self::MORE_VENDORS_LIMIT, count($vendorIds));
        $this->assertSame($vendorIds, array_values(array_unique($vendorIds)));

        $vendors->each(function (Seller $vendor): void {
            $this->assertSame(VendorStatus::APPROVED, Seller::query()->whereKey($vendor->id)->value('status'));
            $this->assertNotNull($vendor->shop);
            $this->assertSame($vendor->id, (int) $vendor->shop->seller_id);
            $this->assertSame(Shop::query()->where('seller_id', $vendor->id)->value('slug'), $vendor->shop->slug);
            $this->assertSame($this->getExpectedCardFigures(vendorId: $vendor->id), [
                'product_count' => $vendor->product_count,
                'review_count' => $vendor->review_count,
                'average_rating' => $vendor->average_rating,
            ]);
        });
    }

    public function test_every_pooled_vendor_carries_the_per_vendor_figures(): void
    {
        $this->requireEligibleVendors();

        $vendors = $this->vendorService()->getRandomApprovedVendors(limit: self::POOL_SIZE);

        $this->assertCount(min(self::POOL_SIZE, $this->countEligibleVendors()), $vendors);

        $vendors->each(fn (Seller $vendor) => $this->assertSame($this->getExpectedCardFigures(vendorId: $vendor->id), [
            'product_count' => $vendor->product_count,
            'review_count' => $vendor->review_count,
            'average_rating' => $vendor->average_rating,
        ]));
    }

    public function test_a_seller_status_change_rotates_the_pool(): void
    {
        $this->requireEligibleVendors();

        $suspendedId = (int) $this->vendorService()->getRandomApprovedVendors(limit: self::POOL_SIZE)->first()->id;

        Seller::query()->findOrFail($suspendedId)->update(['status' => VendorStatus::SUSPENDED]);

        $pooledIds = $this->vendorService()->getRandomApprovedVendors(limit: self::POOL_SIZE)->pluck('id')->all();

        $this->assertNotContains($suspendedId, $pooledIds);
    }

    public function test_a_review_status_change_rotates_the_pool_figures(): void
    {
        $review = $this->requireFixture(
            fixture: Review::withoutGlobalScope('active')
                ->where('reviews.status', 1)
                ->whereHas('product', fn (Builder $product) => $product
                    ->where('added_by', 'seller')
                    ->whereIn('user_id', Seller::query()->approved()->whereHas('shop')->select('id')))
                ->first(),
            description: 'approved vendor review',
        );
        $vendorId = (int) DB::table('products')->where('id', $review->product_id)->value('user_id');

        $this->keepOnlyVendorEligible(vendorId: $vendorId);

        $before = $this->findPooledVendor(vendorId: $vendorId);
        $review->update(['status' => 0]);
        $after = $this->findPooledVendor(vendorId: $vendorId);

        $this->assertSame($before->review_count - 1, $after->review_count);
        $this->assertSame($this->getExpectedCardFigures(vendorId: $vendorId)['review_count'], $after->review_count);
    }

    public function test_granting_and_revoking_the_verified_badge_rotates_the_pool(): void
    {
        $this->requireEligibleVendors();

        $vendorId = (int) Seller::query()->approved()->whereHas('shop')->orderBy('id')->value('id');
        DB::table('sellers')->where('id', $vendorId)->update(['is_verified' => 0]);
        $this->keepOnlyVendorEligible(vendorId: $vendorId);

        $this->assertFalse($this->findPooledVendor(vendorId: $vendorId)->hasVerifiedBadge());

        $this->vendorService()->grantVerifiedBadge(ids: [$vendorId]);
        $this->assertTrue($this->findPooledVendor(vendorId: $vendorId)->hasVerifiedBadge());

        $this->vendorService()->revokeVerifiedBadge(id: $vendorId);
        $this->assertFalse($this->findPooledVendor(vendorId: $vendorId)->hasVerifiedBadge());
    }

    private function vendorService(): VendorService
    {
        return $this->app->make(VendorService::class);
    }

    private function requireEligibleVendors(): void
    {
        if ($this->countEligibleVendors() === 0) {
            $this->markTestSkipped('Test database has no approved vendor with a shop.');
        }
    }

    private function requireFixture(mixed $fixture, string $description): mixed
    {
        if ($fixture === null) {
            $this->markTestSkipped('Test database has no '.$description.'.');
        }

        return $fixture;
    }

    private function countEligibleVendors(): int
    {
        return Seller::query()->approved()->whereHas('shop')->count();
    }

    private function keepOnlyVendorEligible(int $vendorId): void
    {
        DB::table('sellers')
            ->where('id', '!=', $vendorId)
            ->where('status', VendorStatus::APPROVED)
            ->update(['status' => VendorStatus::SUSPENDED]);

        AppCache::forgetAll();
    }

    private function findPooledVendor(int $vendorId): Seller
    {
        $vendor = $this->vendorService()->getRandomApprovedVendors(limit: self::POOL_SIZE)->firstWhere('id', $vendorId);

        $this->assertNotNull($vendor);

        return $vendor;
    }

    /** @return array{product_count: int, review_count: int, average_rating: mixed} */
    private function getExpectedCardFigures(int $vendorId): array
    {
        $vendor = Seller::query()
            ->whereKey($vendorId)
            ->withCount([
                'product' => fn (Builder $builder) => $builder->active(),
                'reviews as review_count' => fn (Builder $builder) => $builder
                    ->withoutGlobalScope('active')
                    ->where('reviews.status', 1),
            ])
            ->withAvg(['reviews as average_rating' => fn (Builder $builder) => $builder
                ->withoutGlobalScope('active')
                ->where('reviews.status', 1)], 'rating')
            ->firstOrFail();

        return [
            'product_count' => (int) $vendor->product_count,
            'review_count' => (int) $vendor->review_count,
            'average_rating' => $vendor->average_rating,
        ];
    }

    /** @return array{0: mixed, 1: int} */
    private function countQueries(Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $value = $read();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$value, $queries];
    }
}
