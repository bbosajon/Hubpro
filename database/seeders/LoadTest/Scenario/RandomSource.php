<?php

namespace Database\Seeders\LoadTest\Scenario;

class RandomSource
{
    private readonly int $ceiling;

    public function __construct(int $seed)
    {
        mt_srand($seed);
        $this->ceiling = mt_getrandmax();
    }

    public function unit(): float
    {
        return mt_rand() / ($this->ceiling + 1);
    }

    public function int(int $min, int $max): int
    {
        return $max <= $min ? $min : mt_rand($min, $max);
    }

    public function float(float $min, float $max, int $decimals = 2): float
    {
        return round($min + $this->unit() * ($max - $min), $decimals);
    }

    public function chance(float $probability): bool
    {
        return $this->unit() < $probability;
    }

    public function pick(array $values): mixed
    {
        return $values[array_rand($values)];
    }

    public function pickMany(array $values, int $count): array
    {
        $count = min($count, count($values));

        if ($count <= 0) {
            return [];
        }

        $keys = (array) array_rand($values, $count);

        return array_map(static fn (int|string $key): mixed => $values[$key], $keys);
    }

    public function weighted(array $weightsByValue): string|int
    {
        $total = array_sum($weightsByValue);
        $target = $this->unit() * $total;

        foreach ($weightsByValue as $value => $weight) {
            $target -= $weight;

            if ($target < 0) {
                return $value;
            }
        }

        return array_key_last($weightsByValue);
    }

    public function skewedIndex(int $size, float $power = 2.0): int
    {
        return min((int) floor($size * ($this->unit() ** $power)), $size - 1);
    }

    public function token(int $length): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $token = '';

        for ($index = 0; $index < $length; $index++) {
            $token .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $token;
    }

    public function zipf(int $size, float $exponent = 1.07): ZipfSampler
    {
        return new ZipfSampler(random: $this, size: $size, exponent: $exponent);
    }
}
