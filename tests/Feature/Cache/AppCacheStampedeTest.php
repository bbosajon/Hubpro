<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\DashboardChartService;
use App\Utils\RequestMemo;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AppCacheStampedeTest extends TestCase
{
    use DatabaseTransactions;

    private string $contentVersion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contentVersion = bin2hex(random_bytes(8));
        Cache::forever('6v:ver:'.CacheGroup::CONTENT, $this->contentVersion);
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    public function test_a_second_caller_waits_then_reads_the_cached_value_without_building(): void
    {
        Sleep::fake();

        $physicalKey = '6v:content:'.$this->contentVersion.':reports.slow';
        $calls = 0;
        $build = function () use (&$calls): string {
            $calls++;

            return 'built-value';
        };

        $lock = Cache::lock('6v:rebuild:'.$physicalKey, 10);
        $this->assertTrue($lock->acquire());

        Sleep::whenFakingSleep(function () use ($lock, $build, $physicalKey): void {
            Cache::put($physicalKey, $build(), 60);
            $lock->release();
        });

        $value = AppCache::remember(group: CacheGroup::CONTENT, key: 'reports.slow', build: $build);

        $this->assertSame('built-value', $value);
        $this->assertSame(1, $calls, 'Build must run only once across both callers.');
    }

    public function test_a_lock_timeout_builds_without_caching(): void
    {
        Sleep::fake(syncWithCarbon: true);

        $physicalKey = '6v:content:'.$this->contentVersion.':reports.stuck';
        $calls = 0;
        $build = function () use (&$calls): string {
            $calls++;

            return 'fallback-value';
        };

        $lock = Cache::lock('6v:rebuild:'.$physicalKey, 30);
        $this->assertTrue($lock->acquire());

        $value = AppCache::remember(group: CacheGroup::CONTENT, key: 'reports.stuck', build: $build);

        $this->assertSame('fallback-value', $value);
        $this->assertSame(1, $calls);
        $this->assertNull(Cache::get($physicalKey), 'A lock-timeout build must not be cached.');

        $lock->release();
    }

    public function test_an_entry_past_its_group_ttl_is_rebuilt_inline_once_without_a_deferred_refresh(): void
    {
        $calls = 0;
        $build = function () use (&$calls): string {
            $calls++;

            return 'value-'.$calls;
        };

        $this->assertSame('value-1', AppCache::remember(group: CacheGroup::PANEL, key: 'badges.expiring', build: $build));

        $this->travel(CacheGroup::ttl(CacheGroup::PANEL) - 1)->seconds();
        $this->assertSame('value-1', AppCache::remember(group: CacheGroup::PANEL, key: 'badges.expiring', build: $build));

        $this->travel(2)->seconds();
        $this->assertSame('value-2', AppCache::remember(group: CacheGroup::PANEL, key: 'badges.expiring', build: $build), 'Past the TTL the entry must be rebuilt, never served stale.');
        $this->assertSame('value-2', AppCache::remember(group: CacheGroup::PANEL, key: 'badges.expiring', build: $build));

        $this->assertSame(2, $calls);
        $this->assertCount(0, app(DeferredCallbackCollection::class), 'No background refresh may be scheduled.');
    }

    public function test_admin_year_charts_are_built_once_and_kept_for_the_reports_ttl(): void
    {
        $chartWrites = [];
        $staleChartWrites = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$chartWrites, &$staleChartWrites): void {
            if (! str_contains($event->key, ':dashboard-charts.year:')) {
                return;
            }

            if (str_starts_with($event->key, AppCache::PREFIX.'stale:')) {
                $staleChartWrites[$event->key] = $event->seconds;

                return;
            }

            $chartWrites[$event->key] = $event->seconds;
        });
        $chartService = app(DashboardChartService::class);

        $charts = $chartService->getCachedAdminYearCharts();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($charts, $chartService->getCachedAdminYearCharts());
        $warmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueries, 'A warm read must not query.');
        $this->assertCount(1, $chartWrites, 'The admin year charts must be cached once.');

        foreach ($chartWrites as $storedKey => $seconds) {
            $this->assertStringStartsWith('6v:'.CacheGroup::REPORTS.':', $storedKey);
            $this->assertSame(CacheGroup::ttl(CacheGroup::REPORTS), $seconds, "Key [{$storedKey}] must carry the reports TTL.");
        }

        $this->assertCount(1, $staleChartWrites, 'The admin year charts must keep one last good copy.');
        $this->assertSame([CacheGroup::staleTtl(CacheGroup::REPORTS)], array_values($staleChartWrites));
    }
}
