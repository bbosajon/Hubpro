<?php

namespace Tests\Feature\Cache;

use App\Console\Commands\AppCacheWarm;
use App\Enums\CacheGroup;
use App\Events\AppCacheWarmRequestedEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

use function Illuminate\Support\defer;

class AppCacheWarmTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PROBE_KEY = 'probes.warm';

    private const WARMED_PAGE_KEYS = [
        'products.priority-section-ids',
        'products.section-ids',
        'products.discounted-count',
        'products.discounted-candidate-ids',
        'categories.menu-roots',
        'categories.header',
        'categories.home',
        'categories.home-section-ids',
        'categories.facet-tree',
        'categories.facet-roots',
        'brands.active',
        'brands.menu',
        'brands.facets',
        'authors.ranked',
        'publishing-houses.ranked',
        'shops.top-vendors',
        'shops.product-figures',
        'shops.order-count',
        'shops.directory',
    ];

    private int $probeBuilds = 0;

    private int $probeWarmerRuns = 0;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    public function test_a_warm_runs_every_registered_warmer_and_a_quiet_store_then_does_no_work(): void
    {
        $this->registerProbeWarmer();

        $this->artisan('appcache:warm')->assertSuccessful();
        $this->assertSame(1, $this->probeBuilds);

        $this->artisan('appcache:warm')
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();
        $this->assertSame(1, $this->probeBuilds, 'With no watched group rotated the warm must skip every warmer.');
    }

    public function test_a_rotated_watched_group_triggers_the_next_warm(): void
    {
        $this->registerProbeWarmer();
        $this->artisan('appcache:warm')->assertSuccessful();

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->artisan('appcache:warm')->assertSuccessful();

        $this->assertSame(2, $this->probeWarmerRuns);
        $this->assertSame(2, $this->probeBuilds);
        $this->assertSame('built-2', $this->readProbe());
        $this->assertSame(2, $this->probeBuilds, 'A page read after the warm must hit the rebuilt entry.');
    }

    public function test_warming_rebuilds_a_rotated_entry_inline_instead_of_serving_the_stale_copy(): void
    {
        $this->assertSame('built-1', $this->readProbe());

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame('built-2', AppCache::warm(fn (): string => $this->readProbe()));
        $this->assertCount(0, defer(), 'The warm must build the current entry now, not defer it.');
        $this->assertSame('built-2', $this->readProbe());
        $this->assertSame(2, $this->probeBuilds);

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame('built-3', $this->readProbe(), 'Outside a warm a rotation is rebuilt inline too.');
        $this->assertCount(0, defer());
    }

    public function test_an_unwatched_group_rotation_does_not_trigger_a_warm(): void
    {
        $this->registerProbeWarmer();
        $this->artisan('appcache:warm')->assertSuccessful();

        AppCache::forgetGroup(CacheGroup::PANEL);

        $this->artisan('appcache:warm')->assertSuccessful();

        $this->assertNotContains(CacheGroup::PANEL, AppCacheWarm::WATCHED_GROUPS);
        $this->assertSame(1, $this->probeBuilds);
    }

    public function test_force_runs_the_warmers_even_when_no_watched_group_changed(): void
    {
        $this->registerProbeWarmer();
        $this->artisan('appcache:warm')->assertSuccessful();
        $this->artisan('appcache:warm', ['--force' => true])->assertSuccessful();

        $this->assertSame(2, $this->probeWarmerRuns);
        $this->assertSame(1, $this->probeBuilds, 'A forced warm keeps an entry that is already current.');
    }

    public function test_a_failing_warmer_does_not_stop_the_others_and_is_retried_next_run(): void
    {
        Event::listen(AppCacheWarmRequestedEvent::class, function (AppCacheWarmRequestedEvent $event): void {
            $event->addWarmer(name: 'probe.broken', warm: fn () => throw new RuntimeException('Warm probe failed.'));
        });
        $this->registerProbeWarmer();

        $this->artisan('appcache:warm')
            ->expectsOutputToContain('probe.broken')
            ->assertFailed();
        $this->assertSame(1, $this->probeBuilds);

        $this->artisan('appcache:warm')->assertFailed();
        $this->assertSame(2, $this->probeWarmerRuns, 'A failed run must be retried on the next run.');
        $this->assertSame(1, $this->probeBuilds, 'The working warmer keeps its current entry on the retry.');
        $this->assertSame([], AppCache::warmedVersions(), 'A failed run must not mark the versions as warmed.');
    }

    public function test_appcache_clear_warms_only_when_asked(): void
    {
        $this->registerProbeWarmer();

        $this->artisan('appcache:clear')->assertSuccessful();
        $this->assertSame(0, $this->probeBuilds);

        $this->artisan('appcache:clear', ['--warm' => true])->assertSuccessful();
        $this->assertSame(1, $this->probeBuilds);

        $this->artisan('appcache:clear', ['group' => CacheGroup::PRODUCTS, '--warm' => true])->assertSuccessful();
        $this->assertSame(2, $this->probeBuilds);
    }

    public function test_the_warm_is_scheduled_every_minute_on_one_server_without_overlapping(): void
    {
        $warm = collect($this->app->make(Schedule::class)->events())
            ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'appcache:warm'));

        $this->assertNotNull($warm, 'appcache:warm must be scheduled.');
        $this->assertSame('* * * * *', $warm->expression);
        $this->assertTrue($warm->withoutOverlapping);
        $this->assertTrue($warm->onOneServer);
    }

    public function test_the_storefront_registers_its_warmers(): void
    {
        $event = new AppCacheWarmRequestedEvent;
        event($event);

        foreach (['storefront.menus', 'storefront.home-sections', 'storefront.shop-figures', 'storefront.vendor-directory'] as $name) {
            $this->assertArrayHasKey($name, $event->warmers);
        }
    }

    public function test_the_admin_reports_register_their_warmers_and_warm_without_errors(): void
    {
        $event = new AppCacheWarmRequestedEvent;
        event($event);

        DB::beginTransaction();

        foreach (['admin.dashboard-charts', 'admin.product-analytics', 'admin.vendor-verification-candidates'] as $name) {
            $this->assertArrayHasKey($name, $event->warmers);

            ($event->warmers[$name])();
        }

        DB::rollBack();
    }

    #[RunInSeparateProcess]
    public function test_after_a_warm_the_home_and_vendor_pages_build_none_of_the_warmed_entries(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->bootDefaultTheme();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $this->artisan('appcache:warm', ['--force' => true])->assertSuccessful();

        $writtenKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writtenKeys): void {
            $writtenKeys[] = $event->key;
        });

        $this->get(route('home'))->assertOk();
        $this->get(route('vendors'));

        $rebuiltWarmedKeys = array_values(array_filter(
            $writtenKeys,
            fn (string $key): bool => collect(self::WARMED_PAGE_KEYS)->contains(fn (string $warmedKey): bool => str_contains($key, ':'.$warmedKey.':') || str_ends_with($key, ':'.$warmedKey)),
        ));

        $this->assertSame([], $rebuiltWarmedKeys, 'A page rebuilt an entry the warm should have built with the same key.');
    }

    private function registerProbeWarmer(): void
    {
        Event::listen(AppCacheWarmRequestedEvent::class, function (AppCacheWarmRequestedEvent $event): void {
            $event->addWarmer(name: 'probe', warm: function (): void {
                $this->probeWarmerRuns++;
                $this->readProbe();
            });
        });
    }

    private function readProbe(): string
    {
        return AppCache::rememberStale(
            group: CacheGroup::PRODUCTS,
            key: self::PROBE_KEY,
            build: fn (): string => 'built-'.(++$this->probeBuilds),
        );
    }

    private function bootDefaultTheme(): void
    {
        $themePath = base_path('resources/themes/default');

        config(['app.theme' => 'default']);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
        Cache::flush();
    }
}
