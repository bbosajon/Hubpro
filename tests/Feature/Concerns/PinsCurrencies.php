<?php

namespace Tests\Feature\Concerns;

use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;

trait PinsCurrencies
{
    protected const RATES_QUOTED_AGAINST_DEFAULT = ['LRC' => 1, 'USD' => 3.25, 'ALT' => 2, 'BDT' => 0.5];

    protected const RATES_QUOTED_AGAINST_USD = ['USD' => 1, 'BDT' => 84, 'ALT' => 2];

    protected function pinCurrencies(array $rates, string $defaultCode, string $currencyModel = 'multi_currency', int $decimals = 2): void
    {
        foreach ($rates as $code => $rate) {
            DB::table('currencies')->updateOrInsert(
                ['code' => $code],
                ['name' => $code, 'symbol' => $code, 'exchange_rate' => $rate, 'status' => 1, 'updated_at' => now()],
            );
        }

        $settings = [
            'currency_model' => $currencyModel,
            'system_default_currency' => DB::table('currencies')->where('code', $defaultCode)->value('id'),
            'decimal_point_settings' => $decimals,
        ];

        foreach ($settings as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value, 'updated_at' => now()]);
        }

        $this->forgetCurrencyState();
    }

    protected function pinCurrencyRate(string $code, float $rate): void
    {
        DB::table('currencies')->updateOrInsert(
            ['code' => $code],
            ['name' => $code, 'symbol' => $code, 'exchange_rate' => $rate, 'status' => 1, 'updated_at' => now()],
        );

        $this->forgetCurrencyState();
    }

    protected function useSessionCurrency(string $code): void
    {
        loadCurrency();
        $currency = DB::table('currencies')->where('code', $code)->first();

        session()->put([
            'currency_code' => $currency->code,
            'currency_symbol' => $currency->symbol,
            'currency_exchange_rate' => $currency->exchange_rate,
        ]);
    }

    protected function forgetCurrencyState(): void
    {
        forgetWebConfig();
        $this->app['cache']->flush();
        AppCache::forgetAll();
        RequestMemo::flush();
        session()->forget(['default', 'usd', 'system_default_currency_info', 'currency_code', 'currency_symbol', 'currency_exchange_rate']);
    }
}
