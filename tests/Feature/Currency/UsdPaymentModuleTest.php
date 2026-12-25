<?php

namespace Tests\Feature\Currency;

use App\Services\New\CurrencyService;
use App\Utils\Convert;
use App\Utils\Helpers;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class UsdPaymentModuleTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const DELTA = 0.000001;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function conversionCases(): array
    {
        return [
            'rates against a default stronger than usd, default currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 10, 'LRC', 32.5],
            'rates against a default stronger than usd, other currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 64, 'ALT', 104],
            'rates against a default stronger than usd, weaker currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 5, 'BDT', 32.5],
            'rates against usd, default currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 8400, 'BDT', 100],
            'rates against usd, other currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 64, 'ALT', 32],
            'default usd, other currency' => [['USD' => 1, 'ALT' => 2], 'USD', 64, 'ALT', 32],
            'usd input is returned unchanged' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 10, 'USD', 10],
            'a lower-case padded code is honoured' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 64, ' alt ', 104],
            'lower-case usd is returned unchanged' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 10, 'usd', 10],
            'no currency reads the default currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 10, null, 32.5],
            'a blank currency reads the default currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 8400, '', 100],
            'an unknown currency reads the default currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 8400, 'XYZ', 100],
        ];
    }

    #[Test]
    #[DataProvider('conversionCases')]
    public function multi_currency_amounts_become_usd_as_amount_times_usd_rate_over_currency_rate(array $rates, string $defaultCode, float $amount, ?string $currency, float $expectedUsd): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $this->assertEqualsWithDelta($expectedUsd, Convert::usdPaymentModule(amount: $amount, currency: $currency), self::DELTA);
    }

    #[Test]
    public function a_zero_rate_currency_reads_the_default_currency(): void
    {
        $this->pinCurrencies(rates: [...self::RATES_QUOTED_AGAINST_USD, 'ZRO' => 0], defaultCode: 'BDT');

        $this->assertEqualsWithDelta(100, Convert::usdPaymentModule(amount: 8400, currency: 'ZRO'), self::DELTA);
    }

    #[Test]
    public function an_inactive_currency_converts_at_its_own_rate(): void
    {
        $this->pinCurrencies(rates: [...self::RATES_QUOTED_AGAINST_USD, 'OFF' => 4], defaultCode: 'BDT');
        DB::table('currencies')->where('code', 'OFF')->update(['status' => 0]);
        $this->forgetCurrencyState();

        $this->assertEqualsWithDelta(25, Convert::usdPaymentModule(amount: 100, currency: 'OFF'), self::DELTA);
    }

    #[Test]
    public function the_ai_budget_conversion_returns_single_currency_amounts_unchanged(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'BDT', currencyModel: 'single_currency');

        $this->assertSame(8400.0, app(CurrencyService::class)->convertToBaseUsd(amount: 8400, currencyCode: 'BDT'));
    }

    #[Test]
    public function single_currency_amounts_are_returned_unchanged(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'BDT', currencyModel: 'single_currency');

        foreach (['BDT', 'ALT', 'USD', null] as $currency) {
            $this->assertSame(8400.0, Convert::usdPaymentModule(amount: 8400, currency: $currency));
        }
    }

    #[Test]
    #[DataProvider('quotingStyles')]
    public function the_default_currency_agrees_with_convert_usd_and_inverts_convert_default(array $rates, string $defaultCode): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $this->assertEqualsWithDelta(Convert::usd(amount: 123.45), Convert::usdPaymentModule(amount: 123.45, currency: $defaultCode), self::DELTA);
        $this->assertEqualsWithDelta(77.7, Convert::usdPaymentModule(amount: Convert::default(amount: 77.7), currency: $defaultCode), 0.01);
    }

    #[Test]
    #[DataProvider('quotingStyles')]
    public function usd_to_any_currency_and_back_returns_the_original_usd_within_rounding(array $rates, string $defaultCode): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);
        $originalUsd = 57.31;

        foreach (array_keys($rates) as $code) {
            $gatewayAmount = (float) usdToAnotherCurrencyConverter(currencyCode: $code, amount: $originalUsd);
            $halfMinorUnitInUsd = 0.005 * exchangeRate(USD) / exchangeRate($code);

            $this->assertEqualsWithDelta($originalUsd, Convert::usdPaymentModule(amount: $gatewayAmount, currency: $code), $halfMinorUnitInUsd + self::DELTA, $code);
        }
    }

    #[Test]
    #[DataProvider('quotingStyles')]
    public function the_session_currency_display_converts_back_to_the_stored_usd(array $rates, string $defaultCode): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        foreach (array_keys($rates) as $code) {
            $this->useSessionCurrency(code: $code);
            $displayed = (float) webCurrencyConverterOnlyDigit(amount: 40);

            $this->assertEqualsWithDelta(40, Convert::usdPaymentModule(amount: $displayed, currency: session('currency_code')), 0.005 * exchangeRate(USD) / exchangeRate($code) + self::DELTA, $code);
            $this->assertEqualsWithDelta(40, Helpers::convert_currency_to_usd(price: $displayed), 0.005 * exchangeRate(USD) / exchangeRate($code) + self::DELTA, $code);
        }
    }

    #[Test]
    public function the_ai_budget_conversion_converts_like_usd_payment_module(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $currencyService = app(CurrencyService::class);

        $this->assertEqualsWithDelta(32.5, $currencyService->convertToBaseUsd(amount: 10, currencyCode: 'LRC'), self::DELTA);
        $this->assertEqualsWithDelta(104, $currencyService->convertToBaseUsd(amount: 64, currencyCode: 'ALT'), self::DELTA);
        $this->assertEqualsWithDelta(10, $currencyService->convertToBaseUsd(amount: 10, currencyCode: 'USD'), self::DELTA);
    }

    public static function quotingStyles(): array
    {
        return [
            'rates quoted against a default stronger than usd' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC'],
            'rates quoted against usd' => [self::RATES_QUOTED_AGAINST_USD, 'BDT'],
            'default usd' => [['USD' => 1, 'ALT' => 2, 'BDT' => 84], 'USD'],
        ];
    }
}
