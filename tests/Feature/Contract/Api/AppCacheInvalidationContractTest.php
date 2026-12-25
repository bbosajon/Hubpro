<?php

namespace Tests\Feature\Contract\Api;

use App\Enums\CacheGroup;
use App\Models\Currency;
use App\Services\Cache\AppCache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

class AppCacheInvalidationContractTest extends ContractTestCase
{
    private array $calls = [];

    #[Test]
    public function currency_write_clears_only_the_settings_group(): void
    {
        $this->warm('probes.settings', CacheGroup::SETTINGS);
        $this->warm('probes.catalog', CacheGroup::CATEGORIES);

        $currency = Currency::query()->first();
        $currency->exchange_rate = (float) $currency->exchange_rate + 1;
        $currency->save();

        $this->assertRecomputed('probes.settings', CacheGroup::SETTINGS, 'Currency write must clear the settings group.');
        $this->assertNotRecomputed('probes.catalog', CacheGroup::CATEGORIES, 'Currency write must NOT clear other groups.');
    }

    #[Test]
    public function forgetting_the_catalog_group_clears_only_the_catalog_group(): void
    {
        $this->warm('probes.catalog', CacheGroup::CATEGORIES);
        $this->warm('probes.settings', CacheGroup::SETTINGS);

        AppCache::forgetGroup(CacheGroup::CATEGORIES);

        $this->assertRecomputed('probes.catalog', CacheGroup::CATEGORIES, 'forgetGroup(categories) must clear the categories group.');
        $this->assertNotRecomputed('probes.settings', CacheGroup::SETTINGS, 'It must not clear unrelated groups.');
    }

    #[Test]
    public function command_clears_a_named_group_only(): void
    {
        $this->warm('probes.shipping', CacheGroup::SHIPPING);
        $this->warm('probes.settings', CacheGroup::SETTINGS);

        $this->artisan('appcache:clear', ['group' => CacheGroup::SHIPPING])
            ->assertSuccessful();

        $this->assertRecomputed('probes.shipping', CacheGroup::SHIPPING);
        $this->assertNotRecomputed('probes.settings', CacheGroup::SETTINGS);
    }

    #[Test]
    public function command_rejects_an_unknown_group(): void
    {
        $this->artisan('appcache:clear', ['group' => 'nope'])->assertFailed();
        $this->artisan('appcache:clear', ['group' => 'locale'])->assertFailed();
    }

    #[Test]
    public function command_without_argument_clears_every_group(): void
    {
        foreach (CacheGroup::ALL as $group) {
            $this->warm('probes.'.$group, $group);
        }

        $this->artisan('appcache:clear')->assertSuccessful();

        foreach (CacheGroup::ALL as $group) {
            $this->assertRecomputed('probes.'.$group, $group, "Group [{$group}] should be cleared.");
        }
    }

    private function warm(string $key, string $group): void
    {
        $this->calls[$key] = 0;

        AppCache::remember(group: $group, key: $key, build: fn (): string => $this->compute($key));

        $this->assertSame(1, $this->calls[$key], "Failed to warm {$key}.");
    }

    private function compute(string $key): string
    {
        $this->calls[$key]++;

        return $key.'-'.$this->calls[$key];
    }

    private function assertRecomputed(string $key, string $group, string $message = ''): void
    {
        AppCache::remember(group: $group, key: $key, build: fn (): string => $this->compute($key));

        $this->assertSame(2, $this->calls[$key], $message ?: "{$key} must have recomputed.");
    }

    private function assertNotRecomputed(string $key, string $group, string $message = ''): void
    {
        AppCache::remember(group: $group, key: $key, build: fn (): string => $this->compute($key));

        $this->assertSame(1, $this->calls[$key], $message ?: "{$key} must NOT have recomputed.");
    }
}
