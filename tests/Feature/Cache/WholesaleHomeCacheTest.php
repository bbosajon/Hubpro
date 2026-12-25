<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Models\Category;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\ShopService as RetailShopService;
use Carbon\Carbon;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Enums\CampaignShopStatus;
use Modules\Wholesale\app\Models\Campaign;
use Modules\Wholesale\app\Models\CampaignShop;
use Modules\Wholesale\app\Models\CampaignShopProduct;
use Modules\Wholesale\app\Services\Campaign\CampaignService;
use Modules\Wholesale\app\Services\HeroSectionService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\ShopService;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleHomeCacheTest extends TestCase
{
    use DatabaseTransactions;
    use RequiresWholesaleAddon;
    use ResolvesShopFigures;

    private Seller $seller;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $user = User::create([
            'name' => 'Wholesale Cache Seller',
            'email' => 'wholesale-cache-seller@example.test',
            'phone' => '10000000187',
            'password' => bcrypt('password'),
            'user_type' => 'seller',
        ]);

        $this->seller = Seller::create([
            'id' => $user->id,
            'email' => 'wholesale-cache-seller@example.test',
            'f_name' => 'Wholesale',
            'l_name' => 'Cache',
            'phone' => '10000000187',
            'password' => bcrypt('password'),
            'status' => 'approved',
        ]);

        Shop::create([
            'seller_id' => $this->seller->id,
            'name' => 'Wholesale Cache Shop',
            'address' => 'Wholesale Cache Address',
            'contact' => '10000000187',
            'banner' => 'banner.png',
            'image' => 'shop.png',
        ]);

        $this->category = Category::create([
            'name' => 'Wholesale Cache Category',
            'slug' => 'wholesale-cache-category-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_campaign_appears_at_its_start_and_disappears_at_its_end_through_the_scheduled_rotation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 10, 0, 0));

        $campaign = $this->createRunnableCampaign(
            startsAt: Carbon::create(2026, 3, 10, 12, 0, 0),
            endsAt: Carbon::create(2026, 3, 10, 23, 59, 59),
        );

        $service = $this->app->make(CampaignService::class);

        $this->runWholesaleDueRotation();

        $this->assertFalse($service->getCachedStorefrontList()->contains('id', $campaign->id));
        $this->assertNull($service->findRunningBySlug(slug: $campaign->slug));

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 10, 30, 0));
        $this->runWholesaleDueRotation();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertFalse($service->getCachedStorefrontList()->contains('id', $campaign->id));
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));
        $this->runWholesaleDueRotation();

        $this->assertTrue($service->getCachedStorefrontList()->contains('id', $campaign->id));
        $this->assertSame($campaign->id, $service->findRunningBySlug(slug: $campaign->slug)?->id);

        Carbon::setTestNow(Carbon::create(2026, 3, 11, 0, 0, 0));
        $this->runWholesaleDueRotation();

        $this->assertFalse($service->getCachedStorefrontList()->contains('id', $campaign->id));
        $this->assertNull($service->findRunningBySlug(slug: $campaign->slug));
    }

    public function test_next_schedule_change_is_the_nearest_upcoming_start_end_or_daily_window_edge(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 10, 0, 0));

        $service = $this->app->make(CampaignService::class);
        $baseline = $service->getNextScheduleChangeAt();

        $campaign = $this->createRunnableCampaign(
            startsAt: Carbon::create(2026, 3, 10, 12, 0, 0),
            endsAt: Carbon::create(2026, 3, 12, 23, 59, 59),
        );

        $expectedStart = Carbon::create(2026, 3, 10, 12, 0, 0);
        $this->assertTrue($service->getNextScheduleChangeAt()->equalTo($baseline !== null && $baseline->lessThan($expectedStart) ? $baseline : $expectedStart));

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 13, 0, 0));
        $campaign->update(['daily_start_time' => '14:00:00', 'daily_end_time' => '16:00:00']);
        $baselineAfterStart = $this->baselineExcluding(service: $service, campaign: $campaign);

        $expectedDailyStart = Carbon::create(2026, 3, 10, 14, 0, 0);
        $this->assertTrue($service->getNextScheduleChangeAt()->equalTo($baselineAfterStart !== null && $baselineAfterStart->lessThan($expectedDailyStart) ? $baselineAfterStart : $expectedDailyStart));
    }

    public function test_the_wholesale_due_rotation_is_scheduled_every_minute(): void
    {
        $event = $this->wholesaleDueRotationEvent();

        $this->assertSame('* * * * *', $event->expression);
    }

    public function test_campaign_participation_save_is_reflected_on_the_next_call(): void
    {
        $campaign = $this->createRunnableCampaign(startsAt: now()->subDay(), endsAt: now()->addWeek());
        $service = $this->app->make(CampaignService::class);

        $this->assertTrue($service->getCachedStorefrontList()->contains('id', $campaign->id));

        CampaignShop::query()->where('campaign_id', $campaign->id)->first()->update(['status' => CampaignShopStatus::DENIED]);

        $this->assertFalse($service->getCachedStorefrontList()->contains('id', $campaign->id));
    }

    public function test_wholesale_and_retail_top_shop_rankings_are_cached_under_different_keys(): void
    {
        $this->createWholesaleProduct(name: 'Top Shop Cache Item');

        $keys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
            $keys[] = $event->key;
        });

        $this->app->make(RetailShopService::class)->getCachedTopVendorRail(limit: 6, productSample: 4, sellerOrderCounts: $this->sellerOrderCounts());
        $wholesalers = $this->app->make(ShopService::class)->getCachedTopWholesalers(dataLimit: 6, page: 1);

        $wholesaleKeys = array_filter($keys, static fn (string $key): bool => str_contains($key, 'top-wholesalers'));
        $retailKeys = array_filter($keys, static fn (string $key): bool => str_contains($key, 'top-vendors'));

        $this->assertNotEmpty($wholesaleKeys);
        $this->assertNotEmpty($retailKeys);
        $this->assertSame([], array_intersect($wholesaleKeys, $retailKeys));

        $cachedWholesalers = $this->app->make(ShopService::class)->getCachedTopWholesalers(dataLimit: 6, page: 1);

        $this->assertSame($wholesalers->pluck('id')->all(), $cachedWholesalers->pluck('id')->all());
        $this->assertSame($wholesalers->total(), $cachedWholesalers->total());
    }

    public function test_hero_section_save_is_reflected_on_the_next_call(): void
    {
        $service = $this->app->make(HeroSectionService::class);

        $this->saveHeroTitle(service: $service, title: 'First wholesale headline');

        $this->assertSame('First wholesale headline', $service->getCachedStorefrontSection(section: HeroSectionService::SECTION_PRODUCTS, locale: 'en')['title']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame('First wholesale headline', $service->getCachedStorefrontSection(section: HeroSectionService::SECTION_PRODUCTS, locale: 'en')['title']);
        $this->assertCount(0, DB::getQueryLog());

        DB::disableQueryLog();

        $this->saveHeroTitle(service: $service, title: 'Second wholesale headline');

        $this->assertSame('Second wholesale headline', $service->getCachedStorefrontSection(section: HeroSectionService::SECTION_PRODUCTS, locale: 'en')['title']);
    }

    public function test_cached_storefront_list_hydrates_the_same_rows_with_one_product_query_and_translations_without_review_rows(): void
    {
        $this->createWholesaleProduct(name: 'Cheapest Cache Item A', unitPrice: 5.0);
        $this->createWholesaleProduct(name: 'Cheapest Cache Item B', unitPrice: 7.0);

        $service = $this->app->make(ProductWholesaleService::class);
        $filters = [ProductWholesaleService::FILTER_ACTIVE => true];

        $first = $service->getList(dataLimit: 10, filters: $filters, sortBy: ProductWholesaleService::SORT_PRICE_ASC);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $second = $service->getList(dataLimit: 10, filters: $filters, sortBy: ProductWholesaleService::SORT_PRICE_ASC);

        $queries = array_column(DB::getQueryLog(), 'query');

        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from `reviews`'))));
        $this->assertStringContainsString('review_summary_count', $queries[0]);
        $this->assertSame($first->pluck('id')->all(), $second->pluck('id')->all());
        $this->assertSame($first->total(), $second->total());
        $this->assertSame($first->pluck('name')->all(), $second->pluck('name')->all());
        $this->assertSame($first->pluck('total_reviews')->all(), $second->pluck('total_reviews')->all());
    }

    public function test_home_category_section_ids_are_cached_and_regrouped_by_category(): void
    {
        $product = $this->createWholesaleProduct(name: 'Category Section Cache Item');
        $service = $this->app->make(ProductWholesaleService::class);

        $first = $service->getCachedActiveListGroupedByCategory(categoryIds: [$this->category->id], limitPerCategory: 6);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $second = $service->getCachedActiveListGroupedByCategory(categoryIds: [$this->category->id], limitPerCategory: 6);

        $this->assertCount(3, DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertTrue($second->has($this->category->id));
        $this->assertContains($product->id, $second->get($this->category->id)->pluck('id')->all());
        $this->assertSame($first->map(fn ($products) => $products->pluck('id')->all())->all(), $second->map(fn ($products) => $products->pluck('id')->all())->all());
    }

    private function runWholesaleDueRotation(): void
    {
        $this->wholesaleDueRotationEvent()->run($this->app);
    }

    private function wholesaleDueRotationEvent(): CallbackEvent
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event): bool => $event instanceof CallbackEvent && $event->description === 'appcache:wholesale-due');

        $this->assertNotNull($event, 'The appcache:wholesale-due schedule is not registered.');

        return $event;
    }

    private function baselineExcluding(CampaignService $service, Campaign $campaign): ?Carbon
    {
        $campaign->updateQuietly(['status' => false]);
        $baseline = $service->getNextScheduleChangeAt();
        $campaign->updateQuietly(['status' => true]);

        return $baseline;
    }

    private function saveHeroTitle(HeroSectionService $service, string $title): void
    {
        $data = [];

        foreach (HeroSectionService::SECTIONS as $section) {
            $data["{$section}_lang"] = ['en'];
            $data["{$section}_name"] = [$title];
            $data["{$section}_sub_title"] = ['Sub title'];
            $data["{$section}_trust_section"] = ['Trusted'];
        }

        $service->updateSections(data: $data);
    }

    private function createRunnableCampaign(Carbon $startsAt, Carbon $endsAt): Campaign
    {
        $product = $this->createWholesaleProduct(name: 'Campaign Cache Item');

        $campaign = Campaign::create([
            'business_module' => BusinessModule::WHOLESALE,
            'title' => 'Campaign Cache '.uniqid(),
            'slug' => 'campaign-cache-'.uniqid(),
            'min_discount' => 0,
            'max_discount' => 100,
            'start_date' => $startsAt,
            'end_date' => $endsAt,
            'status' => true,
        ]);

        $campaignShop = CampaignShop::create([
            'campaign_id' => $campaign->id,
            'seller_id' => $this->seller->id,
            'status' => CampaignShopStatus::APPROVED,
            'is_active' => true,
            'joined_at' => $startsAt,
        ]);

        CampaignShopProduct::create([
            'campaign_shop_id' => $campaignShop->id,
            'product_id' => $product->id,
            'discount' => 20,
        ]);

        return $campaign;
    }

    private function createWholesaleProduct(string $name, float $unitPrice = 100.0): Product
    {
        $product = Product::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'category_ids' => json_encode([['id' => (string) $this->category->id, 'position' => 1]]),
            'unit_price' => $unitPrice,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'current_stock' => 500,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
            'product_type' => 'physical',
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
        ]);

        $product->wholesaleDetail()->create([
            'variation_based_price' => false,
            'quantity_based_price' => true,
            'variation_type' => null,
            'price_setup' => [
                'rows' => [[
                    'variation_value' => null,
                    'unit_price' => null,
                    'discount' => null,
                    'tiers' => [['min_qty' => '1', 'max_qty' => '', 'unit_price' => $unitPrice, 'discount' => 0]],
                ]],
            ],
        ]);

        return $product->fresh();
    }
}
