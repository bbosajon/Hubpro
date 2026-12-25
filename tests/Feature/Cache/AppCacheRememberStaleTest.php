<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\FileStore;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mockery;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

use function Illuminate\Support\defer;

class AppCacheRememberStaleTest extends TestCase
{
    private const KEY = 'probes.stale';

    private int $builds = 0;

    private ?string $fileCacheDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        if ($this->fileCacheDirectory !== null) {
            File::deleteDirectory($this->fileCacheDirectory);
        }

        parent::tearDown();
    }

    public function test_a_current_hit_returns_the_cached_value_without_building_or_deferring(): void
    {
        $this->assertSame('built-1', $this->rememberStale());
        $this->assertSame('built-1', $this->rememberStale());

        $this->assertSame(1, $this->builds);
        $this->assertCount(0, defer());
    }

    public function test_a_miss_without_a_stale_copy_builds_synchronously_and_stores_both_copies(): void
    {
        $writes = $this->recordWrites();

        $this->assertSame('built-1', $this->rememberStale());

        $this->assertSame(1, $this->builds);
        $this->assertCount(0, defer(), 'With nothing to serve, the build must run inline.');
        $this->assertSame(CacheGroup::ttl(CacheGroup::CONTENT), $writes()['current']);
        $this->assertSame(CacheGroup::staleTtl(CacheGroup::CONTENT), $writes()['stale']);
        $this->assertGreaterThan(CacheGroup::ttl(CacheGroup::CONTENT), CacheGroup::staleTtl(CacheGroup::CONTENT));
    }

    public function test_a_rotation_drops_the_last_good_copy_so_the_next_read_is_exact(): void
    {
        $this->rememberStale();

        AppCache::forgetGroup(CacheGroup::CONTENT);

        $this->assertSame('built-2', $this->rememberStale(), 'After a write the next read must show the new data, not the previous copy.');
        $this->assertSame('built-2', $this->rememberStale());
        $this->assertSame(2, $this->builds);
        $this->assertCount(0, defer(), 'A rotation must rebuild inline, never defer.');
    }

    public function test_an_expiry_serves_the_last_good_copy_and_rebuilds_once_after_the_response(): void
    {
        $this->rememberStale();

        $this->expireCurrentEntry();

        $this->assertSame('built-1', $this->rememberStale(), 'After an expiry with no write the last good copy must be served.');
        $this->assertSame('built-1', $this->rememberStale());
        $this->assertSame(1, $this->builds, 'The visitor must not pay the rebuild.');
        $this->assertCount(1, defer(), 'Repeated reads in one request schedule a single refresh.');

        defer()->invoke();

        $this->assertSame(2, $this->builds);
        $this->assertSame('built-2', $this->rememberStale());
        $this->assertSame(2, $this->builds);
        $this->assertCount(0, defer());

        $this->expireCurrentEntry();

        $this->assertSame('built-2', $this->rememberStale(), 'The refresh must also update the last good copy.');
    }

    public function test_a_refresh_after_the_response_gets_the_lock_window_to_finish_but_an_unlimited_process_stays_unlimited(): void
    {
        $originalLimit = ini_get('max_execution_time');

        try {
            $this->rememberStale();
            $this->expireCurrentEntry();
            $this->rememberStale();

            set_time_limit(30);
            defer()->invoke();

            $this->assertSame('120', ini_get('max_execution_time'), 'A rebuild longer than a 30 s request limit must not be killed mid-refresh.');

            $this->expireCurrentEntry();
            $this->rememberStale();

            set_time_limit(0);
            defer()->invoke();

            $this->assertSame('0', ini_get('max_execution_time'), 'A console process without a limit must not gain one.');
        } finally {
            set_time_limit((int) $originalLimit);
        }
    }

    public function test_an_entry_past_its_group_ttl_is_served_stale_and_refreshed_after_the_response(): void
    {
        $this->rememberStale();

        $this->travel(CacheGroup::ttl(CacheGroup::CONTENT) + 1)->seconds();

        $this->assertSame('built-1', $this->rememberStale());

        defer()->invoke();

        $this->assertSame('built-2', $this->rememberStale());
    }

    public function test_a_refresh_already_running_elsewhere_is_not_repeated(): void
    {
        $writes = $this->recordWrites();
        $this->rememberStale();
        $this->expireCurrentEntry();

        $refreshLock = Cache::lock(AppCache::PREFIX.'refresh:'.$writes()['stale_key'], 120);
        $this->assertTrue($refreshLock->acquire());

        $this->assertSame('built-1', $this->rememberStale());
        defer()->invoke();

        $this->assertSame(1, $this->builds, 'Only the process holding the refresh lock may rebuild.');
        $this->assertSame('built-1', $this->rememberStale());

        $refreshLock->release();
        defer()->invoke();

        $this->assertSame(2, $this->builds);
        $this->assertSame('built-2', $this->rememberStale());
    }

    public function test_a_refresh_skips_the_build_when_the_current_entry_was_rebuilt_meanwhile(): void
    {
        $this->rememberStale();
        $this->expireCurrentEntry();

        $this->assertSame('built-1', $this->rememberStale());
        $this->assertSame('rebuilt-elsewhere', AppCache::remember(group: CacheGroup::CONTENT, key: self::KEY, build: fn (): string => 'rebuilt-elsewhere'));

        defer()->invoke();

        $this->assertSame(1, $this->builds);
        $this->assertSame('rebuilt-elsewhere', $this->rememberStale());
    }

    public function test_forget_all_drops_the_last_good_copy_of_an_expired_entry(): void
    {
        $this->rememberStale();
        $this->expireCurrentEntry();
        $this->assertSame('built-1', $this->rememberStale());
        defer()->forget(AppCache::PREFIX.'refresh:'.$this->staleKeyOf());

        AppCache::forgetAll();

        $this->assertSame('built-2', $this->rememberStale(), 'forgetAll() must drop the last good copy.');
        $this->assertCount(0, defer());
    }

    public function test_appcache_clear_drops_stale_copies_for_every_group_or_the_named_group_only(): void
    {
        $this->rememberStale();
        $this->rememberStale(group: CacheGroup::REPORTS);

        $this->artisan('appcache:clear', ['group' => CacheGroup::CONTENT])->assertSuccessful();

        $this->assertSame('built-3', $this->rememberStale());
        $this->assertSame('built-2', $this->rememberStale(group: CacheGroup::REPORTS));

        $this->artisan('appcache:clear')->assertSuccessful();

        $this->assertSame('built-4', $this->rememberStale(group: CacheGroup::REPORTS));
        $this->assertSame(4, $this->builds);
    }

    public function test_forget_drops_the_stale_copy_of_that_key(): void
    {
        $this->rememberStale();

        AppCache::forget(group: CacheGroup::CONTENT, key: self::KEY);

        $this->assertSame('built-2', $this->rememberStale());
        $this->assertCount(0, defer());
    }

    public function test_a_null_result_is_cached_and_served_stale_as_null(): void
    {
        $build = function (): ?string {
            $this->builds++;

            return null;
        };

        $this->assertNull(AppCache::rememberStale(group: CacheGroup::CONTENT, key: self::KEY, build: $build));
        $this->assertNull(AppCache::rememberStale(group: CacheGroup::CONTENT, key: self::KEY, build: $build));
        $this->assertSame(1, $this->builds);

        $this->expireCurrentEntry();

        $this->assertNull(AppCache::rememberStale(group: CacheGroup::CONTENT, key: self::KEY, build: $build));
        $this->assertSame(1, $this->builds, 'A cached null is a last good copy, not a miss.');

        defer()->invoke();

        $this->assertSame(2, $this->builds);
    }

    public function test_params_resolve_to_the_same_entry_as_remember_and_ignore_their_order(): void
    {
        $params = ['module' => 'retail', 'section' => 'discounted', 'ids' => range(1, 60)];

        $value = AppCache::rememberStale(group: [CacheGroup::PRODUCTS, CacheGroup::CATEGORIES], key: self::KEY, params: $params, build: fn (): string => 'shared');

        $this->assertSame('shared', AppCache::remember(group: [CacheGroup::PRODUCTS, CacheGroup::CATEGORIES], key: self::KEY, params: array_reverse($params, true), build: fn (): string => 'remember-must-hit'));
        $this->assertSame('shared', $value);
        $this->assertSame('shared', AppCache::rememberStale(group: [CacheGroup::PRODUCTS, CacheGroup::CATEGORIES], key: self::KEY, params: ['section' => 'discounted', 'module' => 'retail', 'ids' => range(1, 60)], build: fn (): string => 'must-hit'));
        $this->assertSame('other', AppCache::rememberStale(group: [CacheGroup::PRODUCTS, CacheGroup::CATEGORIES], key: self::KEY, params: [...$params, 'section' => 'just-for-you'], build: fn (): string => 'other'));
    }

    public function test_a_multi_group_entry_is_rebuilt_after_a_rotation_of_any_member_and_takes_the_shortest_stale_ttl(): void
    {
        $writes = $this->recordWrites();
        $groups = [CacheGroup::PRODUCTS, CacheGroup::REPORTS];

        $this->rememberStale(group: $groups);
        $this->assertSame(min(CacheGroup::staleTtl(CacheGroup::PRODUCTS), CacheGroup::staleTtl(CacheGroup::REPORTS)), $writes()['stale']);

        AppCache::forgetGroup(CacheGroup::REPORTS);

        $this->assertSame('built-2', $this->rememberStale(group: $groups));
        $this->assertCount(0, defer());
    }

    public function test_a_rotation_inside_a_transaction_keeps_serving_the_current_entry_until_commit(): void
    {
        $this->rememberStale();

        DB::transaction(function (): void {
            AppCache::forgetGroup(CacheGroup::CONTENT);

            $this->assertSame('built-1', $this->rememberStale());
            $this->assertCount(0, defer());
        });

        $this->assertSame('built-2', $this->rememberStale(), 'Once the write commits the next read must be exact.');
        $this->assertCount(0, defer());
    }

    public function test_an_http_request_gets_the_stale_copy_and_the_refresh_runs_after_its_response(): void
    {
        Route::get('/__stale-probe', fn (): string => (string) $this->rememberStale());

        $this->get('/__stale-probe')->assertOk()->assertSee('built-1');

        $this->expireCurrentEntry();
        RequestMemo::flush();

        $this->get('/__stale-probe')->assertOk()->assertSee('built-1');

        $this->assertSame(2, $this->builds, 'The refresh must run once the response is sent.');
        $this->get('/__stale-probe')->assertOk()->assertSee('built-2');
        $this->assertSame(2, $this->builds);
    }

    public function test_an_artisan_command_gets_the_stale_copy_and_the_refresh_runs_when_it_finishes(): void
    {
        $served = [];
        $readInsideCommand = function () use (&$served): void {
            $served[] = $this->rememberStale();
            $served[] = $this->builds;
        };

        Artisan::command('appcache:stale-probe', function () use ($readInsideCommand): int {
            $readInsideCommand();

            return 0;
        });

        $this->rememberStale();
        $this->expireCurrentEntry();

        $this->artisan('appcache:stale-probe')->assertSuccessful()->run();

        $this->assertSame(['built-1', 1], $served, 'The command must not pay the rebuild while it runs.');
        $this->assertSame(1, $this->builds);

        event(new CommandFinished('appcache:stale-probe', new ArrayInput([]), new NullOutput, 0));

        $this->assertSame(2, $this->builds, 'The refresh must run when the top-level command finishes.');
        $this->assertSame('built-2', $this->rememberStale());
    }

    public function test_a_queued_job_gets_the_stale_copy_and_the_refresh_runs_when_the_worker_finishes_the_job(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('hasFailed')->andReturn(false);

        $this->rememberStale();
        $this->expireCurrentEntry();
        $this->assertSame('built-1', $this->rememberStale());

        event(new JobAttempted('sync', $job));

        $this->assertSame(1, $this->builds, 'A sync job leaves the refresh to the request or command that ran it.');

        event(new JobAttempted('database', $job));

        $this->assertSame(2, $this->builds, 'A worker runs the refresh once the job is attempted.');
        $this->assertSame('built-2', $this->rememberStale());
    }

    public function test_without_a_deferred_callback_collection_the_rebuild_runs_inline(): void
    {
        $this->rememberStale();
        $this->expireCurrentEntry();

        unset($this->app[DeferredCallbackCollection::class]);

        $this->assertSame('built-2', $this->rememberStale());
        $this->assertSame(2, $this->builds);
    }

    public function test_appcache_prune_removes_a_stale_copy_only_once_it_expires(): void
    {
        $store = $this->useFileCacheStore();
        $this->rememberStale();
        $staleKey = $this->staleKeyOf();

        $this->travel(CacheGroup::ttl(CacheGroup::CONTENT) + 1)->seconds();
        $this->artisan('appcache:prune')->assertSuccessful();

        $this->assertFileExists($this->storedPath(store: $store, key: $staleKey), 'A stale copy must outlive the group TTL.');

        $this->travel(CacheGroup::staleTtl(CacheGroup::CONTENT))->seconds();
        $this->artisan('appcache:prune')->assertSuccessful();

        $this->assertFileDoesNotExist($this->storedPath(store: $store, key: $staleKey));
        $this->assertSame('built-2', $this->rememberStale());
        $this->assertCount(0, defer());
    }

    private function rememberStale(string|array $group = CacheGroup::CONTENT): ?string
    {
        return AppCache::rememberStale(group: $group, key: self::KEY, build: function (): string {
            $this->builds++;

            return 'built-'.$this->builds;
        });
    }

    private function expireCurrentEntry(): void
    {
        $this->travel(CacheGroup::ttl(CacheGroup::CONTENT) + 1)->seconds();
    }

    private function staleKeyOf(string $group = CacheGroup::CONTENT): string
    {
        return AppCache::PREFIX.'stale:'.$group.':'.Cache::get(AppCache::PREFIX.'stale-ver:'.$group).':'.self::KEY;
    }

    private function recordWrites(): Closure
    {
        $writes = [];

        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writes): void {
            if (! str_ends_with($event->key, ':'.self::KEY)) {
                return;
            }

            $kind = str_starts_with($event->key, AppCache::PREFIX.'stale:') ? 'stale' : 'current';
            $writes[$kind] = $event->seconds;
            $writes[$kind.'_key'] = $event->key;
        });

        return function () use (&$writes): array {
            return $writes;
        };
    }

    private function useFileCacheStore(): FileStore
    {
        $this->fileCacheDirectory = storage_path('framework/testing/appcache-stale-'.uniqid());

        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->fileCacheDirectory,
        ]);

        $manager = app('cache');
        $manager->forgetDriver('file');
        $manager->setDefaultDriver('file');
        Cache::clearResolvedInstances();
        RequestMemo::flush();

        return Cache::getStore();
    }

    private function storedPath(FileStore $store, string $key): string
    {
        $hash = sha1($store->getPrefix().$key);

        return $store->getDirectory().'/'.implode('/', array_slice(str_split($hash, 2), 0, 2)).'/'.$hash;
    }
}
