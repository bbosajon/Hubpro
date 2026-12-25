<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Events\AppCacheWarmRequestedEvent;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\AdminDashboardBuilder;
use App\Utils\RequestMemo;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportCacheRefreshTest extends TestCase
{
    use DatabaseTransactions;

    private const STALE_FIGURES = ['order' => -1];

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    #[Test]
    public function a_reports_refresh_replaces_an_entry_that_is_still_cached(): void
    {
        $this->putStaleOrderStatusFigures();

        $this->artisan('appcache:warm', ['--group' => CacheGroup::REPORTS])->assertSuccessful();

        $figures = AppCache::get(group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS, key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY, params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE));

        $this->assertNotSame(self::STALE_FIGURES, $figures);
        $this->assertArrayHasKey('delivered', $figures);
    }

    #[Test]
    public function a_plain_warm_keeps_an_entry_that_is_still_cached(): void
    {
        $this->putStaleOrderStatusFigures();

        $this->artisan('appcache:warm', ['--force' => true]);

        $this->assertSame(self::STALE_FIGURES, AppCache::get(group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS, key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY, params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE)));
    }

    #[Test]
    public function a_reports_refresh_runs_only_the_report_warmers(): void
    {
        $event = new AppCacheWarmRequestedEvent(group: CacheGroup::REPORTS);
        event($event);

        $this->assertEqualsCanonicalizing(['admin.dashboard-charts', 'admin.dashboard-statistics', 'admin.product-analytics', 'admin.vendor-verification-candidates', 'wholesale.admin-dashboard'], array_keys($event->warmers));
    }

    #[Test]
    public function a_refresh_rebuilds_only_entries_of_its_own_group(): void
    {
        AppCache::put(group: CacheGroup::PRODUCTS, key: 'probes.refresh', value: 'cached');
        AppCache::put(group: CacheGroup::REPORTS, key: 'probes.refresh', value: 'cached');

        AppCache::refresh(group: CacheGroup::REPORTS, callback: function (): void {
            AppCache::remember(group: CacheGroup::PRODUCTS, key: 'probes.refresh', build: fn (): string => 'rebuilt');
            AppCache::rememberStale(group: CacheGroup::REPORTS, key: 'probes.refresh', build: fn (): string => 'rebuilt');
        });

        $this->assertSame('cached', AppCache::get(group: CacheGroup::PRODUCTS, key: 'probes.refresh'));
        $this->assertSame('rebuilt', AppCache::get(group: CacheGroup::REPORTS, key: 'probes.refresh'));
    }

    #[Test]
    public function an_unknown_group_is_refused(): void
    {
        Event::fake([AppCacheWarmRequestedEvent::class]);

        $this->artisan('appcache:warm', ['--group' => 'nope'])
            ->expectsOutputToContain('Unknown cache group')
            ->assertFailed();

        Event::assertNotDispatched(AppCacheWarmRequestedEvent::class);
    }

    #[Test]
    public function the_reports_refresh_is_scheduled_inside_the_reports_ttl(): void
    {
        $refresh = collect($this->app->make(Schedule::class)->events())
            ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'appcache:warm') && str_contains((string) $event->command, '--group'));

        $this->assertNotNull($refresh, 'The reports refresh must be scheduled.');
        $this->assertStringContainsString(CacheGroup::REPORTS, (string) $refresh->command);
        $this->assertSame('*/8 * * * *', $refresh->expression);
        $this->assertLessThan(CacheGroup::ttl(CacheGroup::REPORTS), 8 * 60);
        $this->assertTrue($refresh->withoutOverlapping);
        $this->assertTrue($refresh->onOneServer);
    }

    #[Test]
    public function the_dashboard_top_vendors_are_served_from_the_reports_cache(): void
    {
        $builder = app(AdminDashboardBuilder::class);
        $first = $builder->getTopVendors();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $builder->getTopVendors();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_VENDORS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_VENDORS_CACHE_KEY));
        $this->assertSame(array_keys($first), array_keys($second));
        $this->assertTrue($queries->every(fn (string $query): bool => ! str_contains($query, 'total_earning') && ! str_contains($query, 'wishlist_count')));
    }

    #[Test]
    public function the_dashboard_statistics_warmer_builds_the_default_keys(): void
    {
        $event = new AppCacheWarmRequestedEvent(group: CacheGroup::REPORTS);
        event($event);

        ($event->warmers['admin.dashboard-statistics'])();

        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS, key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY, params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE)));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_SELLING_RANKS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_SELLING_RANKS_CACHE_KEY));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::MOST_RATED_RANKS_CACHE_GROUPS, key: AdminDashboardBuilder::MOST_RATED_RANKS_CACHE_KEY));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_CUSTOMERS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_CUSTOMERS_CACHE_KEY));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_DELIVERY_MEN_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_DELIVERY_MEN_CACHE_KEY));
        $this->assertNotNull(AppCache::get(group: AdminDashboardBuilder::TOP_VENDORS_CACHE_GROUPS, key: AdminDashboardBuilder::TOP_VENDORS_CACHE_KEY));
    }

    private function putStaleOrderStatusFigures(): void
    {
        AppCache::put(
            group: AdminDashboardBuilder::ORDER_STATUS_CACHE_GROUPS,
            key: AdminDashboardBuilder::ORDER_STATUS_CACHE_KEY,
            value: self::STALE_FIGURES,
            params: AdminDashboardBuilder::orderStatusCacheParams(statisticsType: AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE),
        );
    }
}
