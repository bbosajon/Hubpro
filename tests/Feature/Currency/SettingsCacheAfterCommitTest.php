<?php

namespace Tests\Feature\Currency;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\CurrencyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsCacheAfterCommitTest extends TestCase
{
    use DatabaseTransactions;

    private const CACHE_KEY = 'settings-after-commit-probe';

    public function test_settings_and_rate_writes_flush_the_settings_cache_only_after_commit(): void
    {
        config(['cache.default' => 'array']);
        $this->rememberProbe(value: 'before');

        DB::transaction(function (): void {
            app(BusinessSettingService::class)->updateWhere(params: ['type' => 'currency_model'], data: ['value' => 'multi_currency']);
            app(CurrencyService::class)->updateExchangeRates(exchangeRates: ['USD' => 1]);

            $this->assertSame('before', $this->rememberProbe(value: 'inside'));
        });

        $this->assertSame('after', $this->rememberProbe(value: 'after'));
    }

    private function rememberProbe(string $value): string
    {
        return AppCache::remember(group: CacheGroup::SETTINGS, key: self::CACHE_KEY, build: fn (): string => $value);
    }
}
