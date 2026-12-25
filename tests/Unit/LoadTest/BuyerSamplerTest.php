<?php

namespace Tests\Unit\LoadTest;

use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\ZipfSampler;
use PHPUnit\Framework\TestCase;

class BuyerSamplerTest extends TestCase
{
    private const CUSTOMER_COUNT = 500000;

    private const ORDER_COUNT = 1700000;

    public function test_buyer_sampler_spreads_orders_over_roughly_half_of_the_customers_without_a_dominant_buyer(): void
    {
        $sampler = ZipfSampler::forBuyers(random: new RandomSource(seed: 6), size: self::CUSTOMER_COUNT);
        $hits = [];
        $lowest = PHP_INT_MAX;
        $highest = PHP_INT_MIN;

        for ($draw = 0; $draw < self::ORDER_COUNT; $draw++) {
            $id = $sampler->sample();
            $hits[$id] = ($hits[$id] ?? 0) + 1;
            $lowest = min($lowest, $id);
            $highest = max($highest, $id);
        }

        $distinctShare = count($hits) / self::CUSTOMER_COUNT;

        $this->assertGreaterThanOrEqual(0, $lowest);
        $this->assertLessThan(self::CUSTOMER_COUNT, $highest);
        $this->assertGreaterThanOrEqual(0.40, $distinctShare);
        $this->assertLessThanOrEqual(0.65, $distinctShare);
        $this->assertLessThanOrEqual(0.001, max($hits) / self::ORDER_COUNT);
    }

    public function test_buyer_sampler_keeps_the_same_shape_at_a_smaller_scale(): void
    {
        $size = 20000;
        $sampleCount = 68000;
        $sampler = ZipfSampler::forBuyers(random: new RandomSource(seed: 11), size: $size);
        $hits = [];

        for ($draw = 0; $draw < $sampleCount; $draw++) {
            $id = $sampler->sample();
            $this->assertGreaterThanOrEqual(0, $id);
            $this->assertLessThan($size, $id);
            $hits[$id] = ($hits[$id] ?? 0) + 1;
        }

        $distinctShare = count($hits) / $size;

        $this->assertGreaterThanOrEqual(0.40, $distinctShare);
        $this->assertLessThanOrEqual(0.65, $distinctShare);
    }

    public function test_buyer_sampler_with_a_single_customer_always_returns_that_customer(): void
    {
        $sampler = ZipfSampler::forBuyers(random: new RandomSource(seed: 3), size: 1);

        for ($draw = 0; $draw < 50; $draw++) {
            $this->assertSame(0, $sampler->sample());
        }
    }

    public function test_the_default_sampler_still_reaches_every_rank_with_no_head_offset(): void
    {
        $size = 50;
        $sampleCount = 40000;
        $sampler = (new RandomSource(seed: 6))->zipf(size: $size, exponent: 1.0);
        $hits = array_fill(0, $size, 0);

        for ($draw = 0; $draw < $sampleCount; $draw++) {
            $hits[$sampler->sample()]++;
        }

        $harmonicNumber = array_sum(array_map(static fn (int $rank): float => 1 / $rank, range(1, $size)));

        $this->assertSame($sampleCount, array_sum($hits));
        $this->assertNotContains(0, $hits);
        $this->assertSame(0, array_search(max($hits), $hits, true));
        $this->assertEqualsWithDelta(1 / $harmonicNumber, $hits[0] / $sampleCount, 0.01);
    }

    public function test_random_source_zipf_matches_a_sampler_built_with_the_default_shares(): void
    {
        $viaRandomSource = (new RandomSource(seed: 21))->zipf(size: 1000, exponent: 1.07);
        $firstDraws = array_map(static fn (): int => $viaRandomSource->sample(), range(1, 200));
        $direct = new ZipfSampler(random: new RandomSource(seed: 21), size: 1000, exponent: 1.07, headOffsetShare: 0.0, activeShare: 1.0);

        $this->assertSame($firstDraws, array_map(static fn (): int => $direct->sample(), range(1, 200)));
    }
}
