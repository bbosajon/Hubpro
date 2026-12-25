<?php

namespace Database\Seeders\LoadTest\Scenario;

class ZipfSampler
{
    private const BUYER_EXPONENT = 0.7;

    private const BUYER_HEAD_OFFSET_SHARE = 0.005;

    private const BUYER_ACTIVE_SHARE = 0.6;

    private array $cumulativeWeights = [];

    private float $totalWeight = 0.0;

    private readonly int $activeSize;

    public function __construct(
        private readonly RandomSource $random,
        private readonly int $size,
        float $exponent,
        float $headOffsetShare = 0.0,
        float $activeShare = 1.0,
    ) {
        $this->activeSize = max((int) round($size * $activeShare), min($size, 1));
        $headOffset = $size * $headOffsetShare;

        for ($rank = 1; $rank <= $this->activeSize; $rank++) {
            $this->totalWeight += 1 / (($rank + $headOffset) ** $exponent);
            $this->cumulativeWeights[] = $this->totalWeight;
        }
    }

    public static function forBuyers(RandomSource $random, int $size): self
    {
        return new self(random: $random, size: $size, exponent: self::BUYER_EXPONENT, headOffsetShare: self::BUYER_HEAD_OFFSET_SHARE, activeShare: self::BUYER_ACTIVE_SHARE);
    }

    public function sample(): int
    {
        $target = $this->random->unit() * $this->totalWeight;
        $low = 0;
        $high = $this->activeSize - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->cumulativeWeights[$middle] < $target) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
