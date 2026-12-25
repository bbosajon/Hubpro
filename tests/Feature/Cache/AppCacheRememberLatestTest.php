<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Tests\TestCase;

use function Illuminate\Support\defer;

class AppCacheRememberLatestTest extends TestCase
{
    private const KEY = 'probes.latest';

    private int $builds = 0;

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
        AppCache::forgetLatest(...CacheGroup::ALL);
    }

    protected function tearDown(): void
    {
        AppCache::keepCatalogCopiesAcrossWrites(isKept: false);

        parent::tearDown();
    }

    public function test_a_write_serves_the_last_copy_and_rebuilds_once_after_the_response(): void
    {
        $this->assertSame('built-1', $this->rememberLatest());

        AppCache::forgetGroup(CacheGroup::REPORTS);

        $this->assertSame('built-1', $this->rememberLatest(), 'After a write the previous figures must be shown while they rebuild.');
        $this->assertSame('built-1', $this->rememberLatest());
        $this->assertSame(1, $this->builds, 'The viewer must not pay the rebuild.');
        $this->assertCount(1, defer(), 'Repeated reads in one request schedule a single refresh.');

        defer()->invoke();

        $this->assertSame(2, $this->builds);
        $this->assertSame('built-2', $this->rememberLatest());
        $this->assertSame(2, $this->builds);
    }

    public function test_a_first_read_with_no_last_copy_builds_inline(): void
    {
        $this->assertSame('built-1', $this->rememberLatest());
        $this->assertSame(1, $this->builds);
        $this->assertCount(0, defer());
    }

    public function test_clearing_the_group_drops_the_last_copy_so_the_next_read_is_exact(): void
    {
        $this->rememberLatest();

        $this->artisan('appcache:clear', ['group' => CacheGroup::REPORTS])->assertSuccessful();
        RequestMemo::flush();

        $this->assertSame('built-2', $this->rememberLatest());
        $this->assertCount(0, defer(), 'An explicit clear must rebuild inline, never defer.');
    }

    public function test_remember_stale_still_rebuilds_inline_after_a_write(): void
    {
        AppCache::rememberStale(group: CacheGroup::REPORTS, key: self::KEY, build: fn (): string => 'stale-1');

        AppCache::forgetGroup(CacheGroup::REPORTS);

        $this->assertSame('stale-2', AppCache::rememberStale(group: CacheGroup::REPORTS, key: self::KEY, build: fn (): string => 'stale-2'));
        $this->assertCount(0, defer());
    }

    public function test_a_catalog_write_keeps_the_storefront_stale_copy_and_rebuilds_after_the_response(): void
    {
        AppCache::keepCatalogCopiesAcrossWrites(isKept: true);
        $this->assertSame('storefront-1', $this->rememberStorefront());

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame('storefront-1', $this->rememberStorefront(), 'After a product write the storefront keeps the previous copy while it rebuilds.');
        $this->assertCount(1, defer());

        defer()->invoke();

        $this->assertSame('storefront-2', $this->rememberStorefront());
    }

    public function test_a_catalog_write_rebuilds_inline_outside_a_storefront_request(): void
    {
        $this->rememberStorefront();

        AppCache::forgetGroup(CacheGroup::PRODUCTS);

        $this->assertSame('storefront-2', $this->rememberStorefront(), 'Panels, APIs and the console must see a product write on the next read.');
        $this->assertCount(0, defer());
    }

    public function test_a_settings_write_still_rebuilds_the_storefront_copy_inline(): void
    {
        AppCache::keepCatalogCopiesAcrossWrites(isKept: true);
        $this->rememberStorefront();

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        $this->assertSame('storefront-2', $this->rememberStorefront(), 'A settings change must show on the next read.');
        $this->assertCount(0, defer());
    }

    private function rememberStorefront(): string
    {
        return AppCache::rememberStale(group: [CacheGroup::PRODUCTS, CacheGroup::SHOPS, CacheGroup::SETTINGS], key: self::KEY.'.storefront', build: function (): string {
            $this->builds++;

            return 'storefront-'.$this->builds;
        });
    }

    private function rememberLatest(): string
    {
        return AppCache::rememberLatest(group: CacheGroup::REPORTS, key: self::KEY, build: function (): string {
            $this->builds++;

            return 'built-'.$this->builds;
        });
    }
}
