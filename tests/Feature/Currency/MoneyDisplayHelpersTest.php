<?php

namespace Tests\Feature\Currency;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class MoneyDisplayHelpersTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use PinsCurrencies;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function singleCurrencyAmounts(): array
    {
        return [
            'rounds half up instead of down' => [148.068, 148.07],
            'rounds a third decimal of 8 up' => [10.268, 10.27],
            'rounds a binary half up' => [1.005, 1.01],
            'keeps a whole amount' => [450, 450.0],
        ];
    }

    #[Test]
    #[DataProvider('singleCurrencyAmounts')]
    public function single_currency_mode_rounds_the_stored_amount_to_the_decimal_setting(float|int $usdAmount, float $expected): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency');

        $this->assertSame($expected, (float) usdToDefaultCurrency(amount: $usdAmount));
    }

    public static function multiCurrencyAmounts(): array
    {
        return [
            'default usd at rate 1' => [['USD' => 1], 'USD', 148.068, 148.07],
            'bdt at a rate with float noise' => [['USD' => 1, 'BDT' => 83.99999999832], 'BDT', 450, 37800.0],
            'a currency at rate 124' => [['USD' => 1, 'ALT' => 124], 'ALT', 0.798387096774, 99.0],
        ];
    }

    #[Test]
    #[DataProvider('multiCurrencyAmounts')]
    public function multi_currency_mode_converts_at_full_precision_and_rounds_once(array $rates, string $defaultCode, float|int $usdAmount, float $expected): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $this->assertSame($expected, (float) usdToDefaultCurrency(amount: $usdAmount));
    }

    #[Test]
    public function the_storefront_and_panel_converters_round_the_same_way(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1, 'BDT' => 83.99999999832], defaultCode: 'BDT');
        $this->useSessionCurrency(code: 'BDT');

        $this->assertSame(37800.0, (float) webCurrencyConverterOnlyDigit(amount: 450));
        $this->assertSame(37800.0, (float) usdToAnotherCurrencyConverter(currencyCode: 'BDT', amount: 450));
        $this->assertSame(setCurrencySymbol(amount: usdToDefaultCurrency(amount: 450), currencyCode: 'BDT'), webCurrencyConverter(amount: 450));
    }

    public static function symbolFormats(): array
    {
        return [
            'left, two decimals' => ['left', 2, 1234.5, '$1,234.50'],
            'right, two decimals' => ['right', 2, 1234.5, '1,234.50$'],
            'left, no decimals' => ['left', 0, 148.5, '$149'],
            'left, three decimals' => ['left', 3, 2.3951, '$2.395'],
            'left, four decimals keeps commas out of the decimals' => ['left', 4, 512088.1079897583, '$512,088.1080'],
            'left, negative puts the minus before the symbol' => ['left', 2, -5, '-$5.00'],
            'right, negative puts the minus first' => ['right', 2, -5, '-5.00$'],
            'a negative that rounds to zero has no minus' => ['left', 2, -0.001, '$0.00'],
        ];
    }

    #[Test]
    #[DataProvider('symbolFormats')]
    public function the_currency_symbol_formatter_follows_the_settings(string $position, int $decimals, float|int $amount, string $expected): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: $decimals);
        DB::table('currencies')->where('code', 'USD')->update(['symbol' => '$']);
        $this->pinBusinessSetting(type: 'currency_symbol_position', value: $position);
        $this->forgetCurrencyState();

        $this->assertSame($expected, setCurrencySymbol(amount: $amount));
    }

    public static function missingDecimalSettings(): array
    {
        return [
            'an empty setting' => [''],
            'a null setting' => [null],
        ];
    }

    #[Test]
    #[DataProvider('missingDecimalSettings')]
    public function a_missing_decimal_setting_falls_back_to_two(?string $storedValue): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency');
        DB::table('currencies')->where('code', 'USD')->update(['symbol' => '$']);
        $this->pinBusinessSetting(type: 'currency_symbol_position', value: 'left');
        DB::table('business_settings')->where('type', 'decimal_point_settings')->update(['value' => $storedValue]);
        $this->forgetCurrencyState();

        $this->assertSame(2, getMoneyDecimals());
        $this->assertSame('$148.07', setCurrencySymbol(amount: 148.068));
        $this->assertSame(148.07, (float) usdToDefaultCurrency(amount: 148.068));
    }

    #[Test]
    public function an_absent_decimal_setting_falls_back_to_two_and_zero_stays_zero(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: 0);

        $this->assertSame(0, getMoneyDecimals());
        $this->assertSame(148.0, (float) usdToDefaultCurrency(amount: 148.068));

        DB::table('business_settings')->where('type', 'decimal_point_settings')->delete();
        $this->forgetCurrencyState();

        $this->assertSame(2, getMoneyDecimals());
    }

    public static function headlineFormats(): array
    {
        return [
            'below a thousand uses the decimal setting' => [3, 148.0684, '148.068'],
            'below a thousand at no decimals' => [0, 148.5, '149'],
            'below a thousand rounds half up' => [2, 10.268, '10.27'],
            'a thousand or more keeps the short form' => [2, 3924.18, '3.9K+'],
            'a million or more keeps the short form' => [2, 1250000, '1.3M+'],
        ];
    }

    #[Test]
    #[DataProvider('headlineFormats')]
    public function the_report_headline_format_uses_the_decimal_setting_below_a_thousand(int $decimals, float|int $amount, string $expected): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: $decimals);

        $this->assertSame($expected, getFormatCurrency(amount: $amount));
    }
}
