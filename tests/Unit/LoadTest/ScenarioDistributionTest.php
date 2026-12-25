<?php

namespace Tests\Unit\LoadTest;

use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Timeline;
use Database\Seeders\LoadTest\Scenario\Volume;
use PHPUnit\Framework\TestCase;

class ScenarioDistributionTest extends TestCase
{
    public function test_stage_two_places_two_million_orders_and_scales_the_rest_five_times(): void
    {
        $stageOne = Volume::forStage(1);
        $stageTwo = Volume::forStage(2);

        $this->assertSame(2000000, $stageTwo->count('retail_orders') + $stageTwo->count('wholesale_orders'));
        $this->assertSame(350000, $stageTwo->count('customers'));
        $this->assertSame(6000, $stageTwo->count('sellers'));
        $this->assertSame($stageOne->count('wishlists') * 5, $stageTwo->count('wishlists'));
        $this->assertSame($stageOne->count('mega_sellers'), $stageTwo->count('mega_sellers'));
        $this->assertSame($stageOne->count('flash_deals'), $stageTwo->count('flash_deals'));
    }

    public function test_a_count_override_wins_over_the_scale_and_fixed_counts(): void
    {
        $volume = new Volume(scale: 3.0, overrides: ['retail_orders' => 1500000, 'admins' => 40]);

        $this->assertSame(1500000, $volume->count('retail_orders'));
        $this->assertSame(40, $volume->count('admins'));
        $this->assertSame(150000, $volume->count('customers'));
        $this->assertSame(1500000, Volume::forStage(stage: 2, overrides: ['retail_orders' => 1500000])->count('retail_orders'));
    }

    public function test_keys_lists_every_volume(): void
    {
        $this->assertSame(Volume::keys(), array_keys((new Volume(scale: 1.0))->all()));
    }

    public function test_tiny_scales_still_produce_at_least_one_row_per_entity(): void
    {
        $volume = new Volume(scale: 0.0001);

        foreach ($volume->all() as $key => $count) {
            $this->assertGreaterThanOrEqual(1, $count, $key);
        }
    }

    public function test_zipf_sampler_favours_the_first_ranks_and_stays_in_range(): void
    {
        $random = new RandomSource(seed: 6);
        $sampler = $random->zipf(size: 1000, exponent: 1.0);
        $hits = array_fill(0, 1000, 0);

        for ($draw = 0; $draw < 20000; $draw++) {
            $hits[$sampler->sample()]++;
        }

        $this->assertGreaterThan(array_sum(array_slice($hits, 500)), array_sum(array_slice($hits, 0, 10)));
        $this->assertSame(20000, array_sum($hits));
    }

    public function test_the_same_seed_generates_the_same_sequence(): void
    {
        $first = new RandomSource(seed: 42);
        $firstDraws = [$first->int(1, 1000), $first->token(8), $first->float(0, 1, 4)];
        $second = new RandomSource(seed: 42);

        $this->assertSame($firstDraws, [$second->int(1, 1000), $second->token(8), $second->float(0, 1, 4)]);
    }

    public function test_timeline_moments_stay_inside_history_and_grow_over_time(): void
    {
        $now = strtotime('2026-11-11 12:00:00');
        $timeline = new Timeline(random: new RandomSource(seed: 6), now: $now);
        $midpoint = $timeline->startOfHistory() + intdiv($now - $timeline->startOfHistory(), 2);
        $recentHalf = 0;

        for ($draw = 0; $draw < 5000; $draw++) {
            $moment = $timeline->moment();
            $this->assertGreaterThanOrEqual($timeline->startOfHistory(), $moment);
            $this->assertLessThanOrEqual($now, $moment);
            $recentHalf += $moment >= $midpoint ? 1 : 0;
        }

        $this->assertGreaterThan(2500, $recentHalf);
    }

    public function test_moment_after_never_returns_an_earlier_time(): void
    {
        $now = strtotime('2026-11-11 12:00:00');
        $timeline = new Timeline(random: new RandomSource(seed: 6), now: $now);
        $earliest = $now - 3 * 86400;

        for ($draw = 0; $draw < 200; $draw++) {
            $this->assertGreaterThanOrEqual($earliest, $timeline->momentAfter($earliest));
        }
    }
}
