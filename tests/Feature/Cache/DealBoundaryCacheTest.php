<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\DealType;
use App\Models\FlashDeal;
use App\Models\Product;
use App\Models\StockClearanceProduct;
use App\Models\StockClearanceSetup;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\Deal\FeaturedDealService;
use App\Services\New\Deal\FlashDealProductService;
use App\Services\New\Deal\FlashDealService;
use App\Utils\RequestMemo;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class DealBoundaryCacheTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function dealTypes(): array
    {
        return [
            'flash deal' => [DealType::FLASH, FlashDealService::class],
            'featured deal' => [DealType::FEATURED, FeaturedDealService::class],
        ];
    }

    #[DataProvider('dealTypes')]
    public function test_running_deal_stays_cached_until_the_scheduled_clear_passes_its_end(string $dealType, string $serviceClass): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 23, 30, 0));
        $day = Carbon::now()->toDateString();

        $deal = FlashDeal::create([
            'title' => 'Boundary deal',
            'start_date' => $day,
            'end_date' => $day,
            'status' => 1,
            'deal_type' => $dealType,
        ]);

        $service = $this->app->make($serviceClass);

        $this->assertTrue($service->getCachedRunningDeals()->contains('id', $deal->id));
        $this->runPromotionsDueSchedule();

        Carbon::setTestNow(Carbon::now()->endOfDay()->subMinutes(5));

        $this->assertSame(0, $this->countQueries(fn () => $this->assertTrue($service->getCachedRunningDeals()->contains('id', $deal->id))));

        Carbon::setTestNow(Carbon::now()->addDay()->startOfDay()->addSeconds(30));
        $this->runPromotionsDueSchedule();

        $this->assertFalse($service->getCachedRunningDeals()->contains('id', $deal->id));
    }

    public function test_next_schedule_change_is_the_nearest_flash_or_featured_deal_start_or_end(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 9, 0, 0));
        FlashDeal::query()->withoutGlobalScopes()->update(['status' => 0]);

        $service = $this->app->make(FlashDealService::class);

        $this->assertNull($service->getNextScheduleChangeAt());

        FlashDeal::create([
            'title' => 'Upcoming flash deal',
            'start_date' => '2026-03-12',
            'end_date' => '2026-03-15',
            'status' => 1,
            'deal_type' => DealType::FLASH,
        ]);

        $this->assertEquals(Carbon::create(2026, 3, 12)->startOfDay(), $service->getNextScheduleChangeAt());

        FlashDeal::create([
            'title' => 'Featured deal ending today',
            'start_date' => '2026-03-09',
            'end_date' => '2026-03-10',
            'status' => 1,
            'deal_type' => DealType::FEATURED,
        ]);

        $this->assertEquals(Carbon::create(2026, 3, 10)->endOfDay(), $service->getNextScheduleChangeAt());
        $this->assertEquals(Carbon::create(2026, 3, 10)->endOfDay(), $this->app->make(FeaturedDealService::class)->getNextScheduleChangeAt());
    }

    public function test_next_schedule_change_follows_the_clearance_duration_and_its_daily_window(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 9, 0, 0));
        StockClearanceSetup::query()->update(['is_active' => 0]);

        $service = $this->app->make(StockClearanceSetupService::class);

        $this->assertNull($service->getNextScheduleChangeAt());

        $this->createClearanceSetup(attributes: [
            'offer_active_time' => StockClearanceSetupService::OFFER_ACTIVE_SPECIFIC_TIME,
            'offer_active_range_start' => '14:00:00',
            'offer_active_range_end' => '18:00:00',
            'duration_start_date' => Carbon::create(2026, 3, 1),
            'duration_end_date' => Carbon::create(2026, 3, 20),
        ]);

        $this->assertEquals(Carbon::create(2026, 3, 10, 14, 0, 0), $service->getNextScheduleChangeAt());

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 15, 0, 0));
        $this->assertEquals(Carbon::create(2026, 3, 10, 18, 0, 1), $service->getNextScheduleChangeAt());

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 19, 0, 0));
        $this->assertEquals(Carbon::create(2026, 3, 11, 14, 0, 0), $service->getNextScheduleChangeAt());

        Carbon::setTestNow(Carbon::create(2026, 3, 20, 19, 0, 0));
        $this->assertEquals(Carbon::create(2026, 3, 20)->endOfDay(), $service->getNextScheduleChangeAt());

        Carbon::setTestNow(Carbon::create(2026, 2, 27, 19, 0, 0));
        $this->assertEquals(Carbon::create(2026, 2, 28, 14, 0, 0), $service->getNextScheduleChangeAt());
    }

    public function test_the_scheduled_clear_rotates_promotions_once_when_the_clearance_window_opens(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 13, 30, 0));
        StockClearanceSetup::query()->update(['is_active' => 0]);
        FlashDeal::query()->withoutGlobalScopes()->update(['status' => 0]);
        StockClearanceSetup::query()->where('setup_by', StockClearanceSetupService::SETUP_BY_ADMIN)->delete();

        $setup = $this->createClearanceSetup(attributes: [
            'offer_active_time' => StockClearanceSetupService::OFFER_ACTIVE_SPECIFIC_TIME,
            'offer_active_range_start' => '14:00:00',
            'offer_active_range_end' => '18:00:00',
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDay(),
        ]);
        $product = $this->createProduct();
        $this->attachClearanceProduct(setup: $setup, product: $product);

        $service = $this->app->make(StockClearanceSetupService::class);

        $this->assertSame([], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN));
        $this->runPromotionsDueSchedule();

        $rotationsBefore = $this->groupRotationCounts()[CacheGroup::PROMOTIONS];

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 13, 59, 0));
        $this->runPromotionsDueSchedule();

        $this->assertSame($rotationsBefore, $this->groupRotationCounts()[CacheGroup::PROMOTIONS]);
        $this->assertSame([], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN));

        Carbon::setTestNow(Carbon::create(2026, 3, 10, 14, 0, 20));
        $this->runPromotionsDueSchedule();
        $this->runPromotionsDueSchedule();

        $this->assertSame($rotationsBefore + 1, $this->groupRotationCounts()[CacheGroup::PROMOTIONS]);
        $this->assertSame([$product->id], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN));
    }

    public function test_flash_deal_and_featured_deal_never_share_a_running_deals_cache_key(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));
        $day = Carbon::now()->toDateString();

        $flashDeal = FlashDeal::create([
            'title' => 'Flash only',
            'start_date' => $day,
            'end_date' => $day,
            'status' => 1,
            'deal_type' => DealType::FLASH,
        ]);

        $featuredDeal = FlashDeal::create([
            'title' => 'Featured only',
            'start_date' => $day,
            'end_date' => $day,
            'status' => 1,
            'deal_type' => DealType::FEATURED,
        ]);

        $flashIds = $this->app->make(FlashDealService::class)->getCachedRunningDeals()->pluck('id');
        $featuredIds = $this->app->make(FeaturedDealService::class)->getCachedRunningDeals()->pluck('id');

        $this->assertContains($flashDeal->id, $flashIds);
        $this->assertNotContains($featuredDeal->id, $flashIds);
        $this->assertContains($featuredDeal->id, $featuredIds);
        $this->assertNotContains($flashDeal->id, $featuredIds);
    }

    public function test_disabling_a_running_flash_deal_clears_its_product_ids_immediately(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));
        $day = Carbon::now()->toDateString();

        $deal = FlashDeal::create([
            'title' => 'Disable me',
            'start_date' => $day,
            'end_date' => $day,
            'status' => 1,
            'deal_type' => DealType::FLASH,
        ]);

        $product = $this->createProduct();

        $productService = $this->app->make(FlashDealProductService::class);
        $productService->attach(dealId: $deal->id, productIds: [$product->id]);

        $this->assertSame([$product->id], $productService->getCachedProductIds(dealId: $deal->id));

        $this->assertSame(0, $this->countQueries(fn () => $this->assertSame([$product->id], $productService->getCachedProductIds(dealId: $deal->id))));

        $secondProduct = $this->createProduct();
        $productService->attach(dealId: $deal->id, productIds: [$secondProduct->id]);

        $this->assertEqualsCanonicalizing(
            [$product->id, $secondProduct->id],
            $productService->getCachedProductIds(dealId: $deal->id),
        );
    }

    public function test_running_clearance_setup_and_its_attached_ids_are_cached_and_cleared_on_disable(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));

        StockClearanceSetup::query()->where('setup_by', StockClearanceSetupService::SETUP_BY_ADMIN)->delete();

        $setup = StockClearanceSetup::create([
            'setup_by' => StockClearanceSetupService::SETUP_BY_ADMIN,
            'user_id' => 1,
            'shop_id' => 777,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'offer_active_time' => 'always',
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDay(),
        ]);

        $product = $this->createProduct();

        StockClearanceProduct::create([
            'added_by' => 'admin',
            'user_id' => 1,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'product_id' => $product->id,
            'setup_id' => $setup->id,
            'shop_id' => 777,
        ]);

        $service = $this->app->make(StockClearanceSetupService::class);

        $this->assertSame([$product->id], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN));

        $this->assertSame(0, $this->countQueries(fn () => $this->assertSame([$product->id], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN))));

        $service->updateStatus(id: $setup->id, status: false);

        $this->assertSame([], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_ADMIN));
    }

    public function test_running_vendor_setup_is_scoped_to_the_requested_vendor(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));

        StockClearanceSetup::query()->where('setup_by', StockClearanceSetupService::SETUP_BY_VENDOR)->delete();

        $vendorAProduct = $this->createProduct();
        $vendorBProduct = $this->createProduct();

        $setupA = StockClearanceSetup::create([
            'setup_by' => StockClearanceSetupService::SETUP_BY_VENDOR,
            'user_id' => 101,
            'shop_id' => 101,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'offer_active_time' => 'always',
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDay(),
        ]);
        $setupB = StockClearanceSetup::create([
            'setup_by' => StockClearanceSetupService::SETUP_BY_VENDOR,
            'user_id' => 102,
            'shop_id' => 102,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 15,
            'offer_active_time' => 'always',
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDay(),
        ]);

        StockClearanceProduct::create([
            'added_by' => 'vendor', 'user_id' => 101, 'is_active' => 1,
            'discount_type' => 'flat', 'discount_amount' => 10,
            'product_id' => $vendorAProduct->id, 'setup_id' => $setupA->id, 'shop_id' => 101,
        ]);
        StockClearanceProduct::create([
            'added_by' => 'vendor', 'user_id' => 102, 'is_active' => 1,
            'discount_type' => 'flat', 'discount_amount' => 15,
            'product_id' => $vendorBProduct->id, 'setup_id' => $setupB->id, 'shop_id' => 102,
        ]);

        $service = $this->app->make(StockClearanceSetupService::class);

        $this->assertSame([$vendorAProduct->id], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_VENDOR, vendorId: 101), 'findCachedRunningSetup must return vendor A\'s own setup, not an arbitrary vendor\'s.');
        $this->assertSame([$vendorBProduct->id], $service->getRunningSetupProductIds(StockClearanceSetupService::SETUP_BY_VENDOR, vendorId: 102));
    }

    public function test_running_setup_excludes_an_inactive_setup(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 10, 12, 0, 0));

        StockClearanceSetup::query()->where('setup_by', StockClearanceSetupService::SETUP_BY_VENDOR)->where('user_id', 201)->delete();

        $setup = StockClearanceSetup::create([
            'setup_by' => StockClearanceSetupService::SETUP_BY_VENDOR,
            'user_id' => 201,
            'shop_id' => 201,
            'is_active' => 0,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'offer_active_time' => 'always',
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDay(),
        ]);

        $service = $this->app->make(StockClearanceSetupService::class);

        $this->assertNull($service->findCachedRunningSetup(StockClearanceSetupService::SETUP_BY_VENDOR, vendorId: 201), 'An inactive setup must not be reported as running.');

        $service->updateStatus(id: $setup->id, status: true);

        $this->assertNotNull($service->findCachedRunningSetup(StockClearanceSetupService::SETUP_BY_VENDOR, vendorId: 201), 'The same setup must be reported as running once reactivated.');
    }

    private function runPromotionsDueSchedule(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => $event->description === 'appcache:promotions-due');

        $this->assertNotNull($event, 'The promotions due-clear must be scheduled.');

        $event->run($this->app);
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $count = count(DB::getQueryLog());

        DB::disableQueryLog();

        return $count;
    }

    private function createClearanceSetup(array $attributes): StockClearanceSetup
    {
        return StockClearanceSetup::create([
            'setup_by' => StockClearanceSetupService::SETUP_BY_ADMIN,
            'user_id' => 1,
            'shop_id' => 777,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'offer_active_time' => StockClearanceSetupService::OFFER_ACTIVE_ALWAYS,
            ...$attributes,
        ]);
    }

    private function attachClearanceProduct(StockClearanceSetup $setup, Product $product): void
    {
        StockClearanceProduct::create([
            'added_by' => 'admin',
            'user_id' => 1,
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 10,
            'product_id' => $product->id,
            'setup_id' => $setup->id,
            'shop_id' => 777,
        ]);
    }

    private function createProduct(): Product
    {
        static $sequence = 0;
        $sequence++;

        return Product::create([
            'business_module' => 'retail',
            'added_by' => 'admin',
            'user_id' => 1,
            'shop_id' => 1,
            'name' => 'Deal boundary product '.$sequence.'-'.uniqid(),
            'slug' => 'deal-boundary-product-'.$sequence.'-'.uniqid(),
            'category_id' => 1,
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 10,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
        ]);
    }
}
