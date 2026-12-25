<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Banner;
use App\Models\BusinessPage;
use App\Models\RobotsMetaContent;
use App\Services\Cache\AppCache;
use App\Services\New\BannerService;
use App\Services\New\BusinessPageService;
use App\Services\New\RobotsMetaContentService;
use App\Services\New\ShopService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\BannerService as WholesaleBannerService;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

class ContentCacheTest extends TestCase
{
    use DatabaseTransactions;
    use ResolvesShopFigures;

    private const BANNER_TYPE = 'Main Banner';

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::CONTENT);
    }

    public function test_retail_and_wholesale_banners_never_share_a_key(): void
    {
        $retailBanner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: theme_root_path());
        $wholesaleBanner = $this->createBanner(businessModule: BusinessModule::WHOLESALE, theme: theme_root_path());

        $retailIds = $this->app->make(BannerService::class)->getList(
            dataLimit: 'all',
            relations: ['storage'],
            filters: ['banner_type' => self::BANNER_TYPE, 'published' => 1, 'theme' => theme_root_path(), 'business_module' => BusinessModule::RETAIL],
        )->pluck('id');
        $wholesaleIds = $this->app->make(WholesaleBannerService::class)->getList(
            dataLimit: 'all',
            relations: ['storage'],
            filters: ['banner_type' => self::BANNER_TYPE, 'published' => 1],
        )->pluck('id');

        $this->assertContains($retailBanner->id, $retailIds);
        $this->assertNotContains($wholesaleBanner->id, $retailIds);
        $this->assertContains($wholesaleBanner->id, $wholesaleIds);
        $this->assertNotContains($retailBanner->id, $wholesaleIds);
    }

    public function test_default_and_theme_aster_banners_never_share_a_key(): void
    {
        $bannerService = $this->app->make(BannerService::class);

        $otherTheme = theme_root_path() === 'default' ? 'theme_aster' : 'default';
        $currentThemeBanner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: theme_root_path());
        $otherThemeBanner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: $otherTheme);

        $bannerIds = $bannerService->getList(
            dataLimit: 'all',
            relations: ['storage'],
            filters: ['banner_type' => self::BANNER_TYPE, 'published' => 1, 'theme' => theme_root_path(), 'business_module' => BusinessModule::RETAIL],
        )->pluck('id');

        $this->assertContains($currentThemeBanner->id, $bannerIds);
        $this->assertNotContains($otherThemeBanner->id, $bannerIds);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $warmIds = $bannerService->getList(
            dataLimit: 'all',
            relations: ['storage'],
            filters: ['banner_type' => self::BANNER_TYPE, 'published' => 1, 'theme' => theme_root_path(), 'business_module' => BusinessModule::RETAIL],
        )->pluck('id');

        $this->assertCount(0, DB::getQueryLog());
        $this->assertEquals($bannerIds, $warmIds);

        DB::disableQueryLog();
    }

    public function test_home_page_robots_meta_runs_one_query_cold_none_warm_and_reflects_a_save(): void
    {
        $robotsMetaContentService = $this->app->make(RobotsMetaContentService::class);
        RobotsMetaContent::query()->where('page_name', RobotsMetaContentService::DEFAULT_PAGE_NAME)->delete();
        $record = $robotsMetaContentService->create(data: [
            'page_name' => RobotsMetaContentService::DEFAULT_PAGE_NAME,
            'page_title' => 'Home',
            'meta_title' => 'Original title',
        ]);

        AppCache::forgetGroup(CacheGroup::CONTENT);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $cold = $robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::DEFAULT_PAGE_NAME]);

        $this->assertSame(['robots_meta_contents', 'storages'], $this->queriedTables());

        DB::flushQueryLog();

        $warm = $robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::DEFAULT_PAGE_NAME]);
        $fallback = $robotsMetaContentService->findByPageNameOrDefault(pageName: RobotsMetaContentService::DEFAULT_PAGE_NAME);

        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame('Original title', $cold->meta_title);
        $this->assertSame($cold->id, $warm->id);
        $this->assertSame($cold->id, $fallback->id);

        $robotsMetaContentService->update(id: $record->id, data: ['meta_title' => 'Updated title']);

        $this->assertSame(
            'Updated title',
            $robotsMetaContentService->findBy(params: ['page_name' => RobotsMetaContentService::DEFAULT_PAGE_NAME])->meta_title,
        );
    }

    public function test_missing_published_banner_is_cached_as_null_until_a_banner_is_saved(): void
    {
        $bannerService = $this->app->make(BannerService::class);
        Banner::query()->where('banner_type', self::BANNER_TYPE)->delete();
        AppCache::forgetGroup(CacheGroup::CONTENT);

        $this->assertNull($bannerService->findCachedPublishedByType(type: self::BANNER_TYPE));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertNull($bannerService->findCachedPublishedByType(type: self::BANNER_TYPE));
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        $banner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: theme_root_path());

        $this->assertSame($banner->id, $bannerService->findCachedPublishedByType(type: self::BANNER_TYPE)?->id);
    }

    public function test_a_single_banner_slot_shows_the_newest_published_banner_cached_or_not(): void
    {
        $bannerService = $this->app->make(BannerService::class);
        Banner::query()->where('banner_type', self::BANNER_TYPE)->delete();

        $olderBanner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: theme_root_path());
        $newerBanner = $this->createBanner(businessModule: BusinessModule::RETAIL, theme: theme_root_path());
        AppCache::forgetGroup(CacheGroup::CONTENT);

        $cached = $bannerService->findBy(params: ['banner_type' => self::BANNER_TYPE, 'published' => 1], relations: ['storage']);
        $uncached = $bannerService->findBy(params: ['banner_type' => self::BANNER_TYPE, 'published' => 1, 'resource_type' => BannerService::RESOURCE_CUSTOM]);

        $this->assertSame($newerBanner->id, $cached?->id);
        $this->assertSame($newerBanner->id, $uncached?->id);
        $this->assertNotSame($olderBanner->id, $cached?->id);
    }

    public function test_business_pages_build_once_and_rebuild_after_a_page_is_saved(): void
    {
        $businessPageService = $this->app->make(BusinessPageService::class);

        $cold = $businessPageService->getCachedList();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $warm = $businessPageService->getCachedList();

        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertEquals($cold->pluck('id'), $warm->pluck('id'));

        $page = BusinessPage::query()->create([
            'title' => 'Cache probe page',
            'slug' => 'cache-probe-page',
            'description' => 'Probe',
            'status' => 1,
            'default_status' => 0,
        ]);

        $this->assertContains($page->id, $businessPageService->getCachedList()->pluck('id'));
    }

    public function test_shop_list_page_two_is_rebuilt_with_the_current_query_string(): void
    {
        $this->createApprovedVendorShops(count: 4);
        $shopService = $this->app->make(ShopService::class);

        $this->useRequest(uri: '/vendors?order_by=asc&page=2');

        $cold = $shopService->getCachedVendorDirectory(shopName: null, orderBy: ShopService::VENDOR_ORDER_NAME_ASC, inHouseShop: null, perPage: 2, sellerOrderCounts: $this->sellerOrderCounts(), page: 2);

        $this->assertCount(2, $cold->items());

        $this->useRequest(uri: '/stores?order_by=asc&campaign=summer&page=2');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $warm = $shopService->getCachedVendorDirectory(shopName: null, orderBy: ShopService::VENDOR_ORDER_NAME_ASC, inHouseShop: null, perPage: 2, sellerOrderCounts: $this->sellerOrderCounts(), page: 2);

        $warmQueryCount = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame(5, $warmQueryCount);
        $this->assertSame(collect($cold->items())->pluck('id')->all(), collect($warm->items())->pluck('id')->all());
        $this->assertSame($cold->total(), $warm->total());
        $this->assertSame(2, $warm->currentPage());
        $this->assertSame(url('/stores'), $warm->path());

        $nextPageUrl = $warm->withQueryString()->url(3);

        $this->assertStringStartsWith(url('/stores'), $nextPageUrl);
        $this->assertStringContainsString('campaign=summer', $nextPageUrl);
        $this->assertStringContainsString('page=3', $nextPageUrl);
    }

    /**
     * @return array<int, string>
     */
    private function queriedTables(): array
    {
        return collect(DB::getQueryLog())
            ->map(fn (array $entry): string => preg_match('/from `([a-z_]+)`/', $entry['query'], $matches) === 1 ? $matches[1] : $entry['query'])
            ->all();
    }

    private function createBanner(string $businessModule, string $theme): Banner
    {
        return Banner::query()->create([
            'banner_type' => self::BANNER_TYPE,
            'business_module' => $businessModule,
            'theme' => $theme,
            'published' => 1,
            'resource_type' => BannerService::RESOURCE_CUSTOM,
            'url' => 'https://example.com',
        ]);
    }

    private function createApprovedVendorShops(int $count): void
    {
        foreach (range(1, $count) as $position) {
            $suffix = uniqid();
            $sellerId = DB::table('sellers')->insertGetId([
                'f_name' => 'Directory',
                'l_name' => 'Vendor '.$position,
                'email' => 'directory-'.$suffix.'@example.test',
                'password' => bcrypt('password'),
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('shops')->insert([
                'seller_id' => $sellerId,
                'name' => 'Directory Shop '.$position.' '.$suffix,
                'slug' => 'directory-shop-'.$suffix,
                'address' => 'Address',
                'contact' => '0100000000'.$position,
                'banner' => 'def.png',
                'author_type' => 'seller',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function useRequest(string $uri): void
    {
        $this->app->instance('request', Request::create($uri));
    }
}
