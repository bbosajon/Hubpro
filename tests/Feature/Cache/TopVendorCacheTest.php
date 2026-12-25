<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\ShopService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

use function Illuminate\Support\defer;

class TopVendorCacheTest extends TestCase
{
    use DatabaseTransactions;
    use ResolvesShopFigures;

    private const RANKING_QUERY_MARKER = 'AS positive_review_count';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_top_vendor_ranking_builds_once_and_a_warm_rail_skips_it(): void
    {
        $shopService = $this->app->make(ShopService::class);

        $this->assertSame(1, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())));
        $this->assertSame(0, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())));
        $this->assertSame(1, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 3, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())));
    }

    public function test_a_shops_rotation_rebuilds_the_ranking(): void
    {
        $shopService = $this->app->make(ShopService::class);
        $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts());

        AppCache::forgetGroup(CacheGroup::SHOPS);

        $this->assertSame(1, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())), 'The first read after a write must rebuild the ranking.');
        $this->assertCount(0, defer());
        $this->assertSame(0, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())));
    }

    public function test_saving_the_top_vendor_priority_rebuilds_the_ranking(): void
    {
        $shopService = $this->app->make(ShopService::class);
        $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts());

        $this->app->make(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => BusinessSettingService::TOP_VENDOR_LIST_PRIORITY],
            data: ['value' => json_encode(['custom_sorting_status' => 0])],
        );

        $this->assertSame(1, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())), 'The first read after a write must rebuild the ranking.');
        $this->assertCount(0, defer());
        $this->assertSame(0, $this->countRankingQueries(fn () => $shopService->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts())));
    }

    private function countRankingQueries(Closure $read): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        $rankingQueries = collect(DB::getQueryLog())
            ->filter(fn (array $entry): bool => str_contains($entry['query'], self::RANKING_QUERY_MARKER))
            ->count();
        DB::disableQueryLog();

        return $rankingQueries;
    }
}
