<?php

namespace Tests\Feature\Providers;

use App\Http\Middleware\CurrencySessionMiddleware;
use App\Models\Currency;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CurrencySessionMiddlewareTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROBE_URI = 'api/v6/currency-session-probe';

    private const WEB_PROBE_URI = 'currency-session-probe';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Route::middleware('web')->get(self::WEB_PROBE_URI, fn () => response()->json(session()->only(['currency_code', 'currency_symbol'])));
        Route::middleware('api')->get(self::PROBE_URI, fn () => response()->json([
            'code' => Helpers::currency_code(),
            'converted' => currencyConverter(amount: 100.0),
            'usd' => Helpers::convert_currency_to_usd(100),
            'session' => session()->only(['currency_code', 'currency_symbol', 'currency_exchange_rate', 'usd']),
            'default' => session('system_default_currency_info')?->id,
        ]));
    }

    public function test_api_group_fills_the_currency_session_like_the_old_boot_did(): void
    {
        $this->withoutMiddleware(CurrencySessionMiddleware::class);
        Helpers::currency_load();
        $legacyBody = $this->getJson(self::PROBE_URI)->assertOk()->getContent();

        session()->flush();
        RequestMemo::flush();
        $this->withMiddleware(CurrencySessionMiddleware::class);
        $body = $this->getJson(self::PROBE_URI)->assertOk()->getContent();

        $this->assertSame($legacyBody, $body);
        $this->assertNotNull(json_decode($body, true)['default']);
    }

    public function test_storefront_currency_switch_persists_across_pages(): void
    {
        $default = $this->getJson(self::WEB_PROBE_URI)->assertOk()->json('currency_code');
        $other = Currency::query()->where('code', '!=', $default)->first();

        if ($other === null) {
            $this->markTestSkipped('Test database has a single currency.');
        }

        $this->postJson(route('currency.update'), ['currency_code' => $other->code])->assertOk();

        foreach (range(1, 2) as $page) {
            $this->getJson(self::WEB_PROBE_URI)
                ->assertOk()
                ->assertJsonPath('currency_code', $other->code)
                ->assertJsonPath('currency_symbol', $other->symbol);
        }
    }
}
