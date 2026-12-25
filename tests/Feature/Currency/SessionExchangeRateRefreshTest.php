<?php

namespace Tests\Feature\Currency;

use App\Services\Cache\AppCache;
use App\Services\New\CurrencyService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SessionExchangeRateRefreshTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_rate_edited_by_the_admin_reaches_a_session_that_already_chose_the_currency(): void
    {
        DB::table('currencies')->insert(['name' => 'Session test', 'symbol' => 'S$', 'code' => 'QSR', 'exchange_rate' => 2, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->flushCurrencyCaches();
        Helpers::currency_load();
        session()->put('currency_code', 'QSR');
        session()->put('currency_exchange_rate', 2);
        Helpers::currency_load();
        $this->assertEqualsWithDelta(2, (float) session('currency_exchange_rate'), 0.0001);

        app(CurrencyService::class)->updateExchangeRates(exchangeRates: ['QSR' => 3]);
        $this->flushCurrencyCaches();
        Helpers::currency_load();

        $this->assertSame('QSR', session('currency_code'));
        $this->assertEqualsWithDelta(3, (float) session('currency_exchange_rate'), 0.0001);
    }

    public function test_the_storefront_refuses_an_inactive_currency(): void
    {
        DB::table('currencies')->insert(['name' => 'Retired test', 'symbol' => 'R$', 'code' => 'QRT', 'exchange_rate' => 4, 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->flushCurrencyCaches();

        $this->postJson(route('currency.update'), ['currency_code' => 'QRT'])
            ->assertUnprocessable();

        $this->assertNotSame('QRT', session('currency_code'));
    }

    private function flushCurrencyCaches(): void
    {
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
