<?php

namespace Tests\Feature\Currency;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class RoundedDownLimitTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const COLLECTED_CASH = 10.005;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: 2);
    }

    public function test_a_limit_is_rounded_down_while_the_same_figure_is_displayed_half_up(): void
    {
        $this->assertSame(10.01, usdToDefaultCurrency(amount: self::COLLECTED_CASH));
        $this->assertSame(10.0, usdToDefaultCurrencyRoundedDown(amount: self::COLLECTED_CASH));
        $this->assertSame(10.0, usdToDefaultCurrencyRoundedDown(amount: 10.0));
    }

}
