<?php

namespace Tests\Unit\Currency;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RoundMoneyTest extends TestCase
{
    public static function referenceValues(): array
    {
        return [
            '148.068 at 2' => [148.068, 2, 148.07],
            '10.268 at 2' => [10.268, 2, 10.27],
            '1.005 at 2' => [1.005, 2, 1.01],
            '2.675 at 2' => [2.675, 2, 2.68],
            '0.285 at 2' => [0.285, 2, 0.29],
            '10512.285 at 2' => [10512.285, 2, 10512.29],
            '-1.234 at 2' => [-1.234, 2, -1.23],
            '-0.001 at 2' => [-0.001, 2, 0.0],
            '450 usd at a bdt rate with noise' => [450 * 83.99999999832, 2, 37800.0],
            'a usd amount at rate 124 with noise' => [0.798387096774 * 124, 2, 99.0],
            '0.798387096774 at 2' => [0.798387096774, 2, 0.8],
            '2.395161290322 at 3' => [2.395161290322, 3, 2.395],
            '512088.1079897583 at 4' => [512088.1079897583, 4, 512088.108],
            '512088.1079897583 at 3' => [512088.1079897583, 3, 512088.108],
            '490297.4999901941 at 0' => [490297.4999901941, 0, 490297.0],
            '148.068 at 0' => [148.068, 0, 148.0],
        ];
    }

    #[Test]
    #[DataProvider('referenceValues')]
    public function it_rounds_half_away_from_zero_after_a_six_decimal_noise_step(float $value, int $decimals, float $expected): void
    {
        $this->assertSame($expected, roundMoney(value: $value, decimals: $decimals));
    }

    #[Test]
    public function a_rounded_away_negative_amount_is_a_plain_zero(): void
    {
        $this->assertSame('0', (string) roundMoney(value: -0.001, decimals: 2));
        $this->assertSame('0.00', number_format(roundMoney(value: -0.004, decimals: 2), 2));
    }

    #[Test]
    public function it_treats_null_as_zero_and_a_negative_decimal_count_as_none(): void
    {
        $this->assertSame(0.0, roundMoney(value: null, decimals: 2));
        $this->assertSame(149.0, roundMoney(value: 148.5, decimals: -1));
    }
}
