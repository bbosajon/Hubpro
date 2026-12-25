<?php

namespace Database\Seeders\LoadTest;

use Illuminate\Support\Str;

class ColumnValueGenerator
{
    private const WORDS = ['alpha', 'bravo', 'cargo', 'delta', 'ember', 'falcon', 'garnet', 'harbor', 'indigo', 'jasper', 'kettle', 'lumen', 'meadow', 'nectar', 'onyx', 'pepper', 'quartz', 'raven', 'saffron', 'timber', 'umber', 'velvet', 'willow', 'xenon', 'yarrow', 'zephyr'];

    private const INTEGER_CEILINGS = [
        'tinyint' => 127,
        'smallint' => 32767,
        'mediumint' => 8388607,
        'int' => 2147483647,
        'integer' => 2147483647,
        'bigint' => PHP_INT_MAX,
    ];

    private const DEFAULT_INTEGER_CEILING = 1000;

    private const DEFAULT_DECIMAL_CEILING = 100000;

    private const MAX_FREE_TEXT_WORDS = 12;

    private const DATE_WINDOW_SECONDS = 31536000;

    private readonly int $now;

    public function __construct()
    {
        $this->now = time();
    }

    public function generate(array $column, int $sequence, array $parentIds): mixed
    {
        if ($parentIds !== []) {
            return $parentIds[array_rand($parentIds)];
        }

        $isInteger = array_key_exists($column['data_type'], self::INTEGER_CEILINGS);

        return match (true) {
            $column['column_type'] === 'tinyint(1)', $isInteger && $this->isFlagColumn($column['name']) => mt_rand(0, 1),
            $isInteger => $this->integerValue($column, $sequence),
            in_array($column['data_type'], ['decimal', 'float', 'double', 'real'], true) => $this->decimalValue($column),
            in_array($column['data_type'], ['char', 'varchar'], true) => $this->stringValue($column, $sequence),
            in_array($column['data_type'], ['tinytext', 'text', 'mediumtext', 'longtext'], true) => $this->textValue($column, $sequence),
            $column['data_type'] === 'json' => '[]',
            in_array($column['data_type'], ['enum', 'set'], true) => $this->enumValue($column),
            $column['data_type'] === 'date' => date('Y-m-d', $this->randomTimestamp()),
            in_array($column['data_type'], ['datetime', 'timestamp'], true) => date('Y-m-d H:i:s', $this->randomTimestamp()),
            $column['data_type'] === 'time' => date('H:i:s', $this->randomTimestamp()),
            $column['data_type'] === 'year' => (int) date('Y'),
            default => $column['is_nullable'] ? null : '',
        };
    }

    private function integerValue(array $column, int $sequence): int
    {
        $ceiling = self::INTEGER_CEILINGS[$column['data_type']] ?? self::DEFAULT_INTEGER_CEILING;

        if ($column['is_unique']) {
            return min($sequence, $ceiling);
        }

        $isUnsigned = str_contains($column['column_type'], 'unsigned');

        return mt_rand($isUnsigned ? 0 : 1, min(self::DEFAULT_INTEGER_CEILING, $ceiling));
    }

    private function decimalValue(array $column): float
    {
        $scale = $column['scale'] ?? 2;
        $integerDigits = max(($column['precision'] ?? 10) - $scale, 1);
        $ceiling = min(10 ** $integerDigits - 1, self::DEFAULT_DECIMAL_CEILING);

        return round(mt_rand(0, $ceiling * 100) / 100, min($scale, 2));
    }

    private function stringValue(array $column, int $sequence): string
    {
        $length = max($column['max_length'] ?? 191, 1);
        $name = $column['name'];

        $value = match (true) {
            $length === 36 && (str_contains($name, 'uuid') || $name === 'u_id') => (string) Str::uuid(),
            str_contains($name, 'email') => 'lt'.$sequence.'@loadtest.test',
            str_contains($name, 'phone') => '+880'.str_pad((string) ($sequence % 10000000000), 10, '0', STR_PAD_LEFT),
            str_contains($name, 'slug') => 'lt-'.$sequence.'-'.$this->words(3, '-'),
            $column['is_unique'] => 'lt'.$sequence.'-'.$this->words(2, '-'),
            in_array($name, config('load_test.json_text_columns'), true) => '[]',
            default => ucfirst($this->words(mt_rand(1, 4))),
        };

        return mb_substr($value, 0, $length);
    }

    private function textValue(array $column, int $sequence): string
    {
        if ($column['data_type'] === 'json' || in_array($column['name'], config('load_test.json_text_columns'), true)) {
            return '[]';
        }

        if ($column['is_unique']) {
            return 'lt'.$sequence.'-'.$this->words(4, '-');
        }

        return ucfirst($this->words(mt_rand(4, self::MAX_FREE_TEXT_WORDS))).'.';
    }

    private function enumValue(array $column): ?string
    {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $column['column_type'], $matches);

        if ($matches[1] === []) {
            return $column['is_nullable'] ? null : '';
        }

        return stripslashes($matches[1][array_rand($matches[1])]);
    }

    private function isFlagColumn(string $name): bool
    {
        return str_starts_with($name, 'is_') || str_starts_with($name, 'has_') || in_array($name, config('load_test.flag_columns'), true);
    }

    private function randomTimestamp(): int
    {
        return $this->now - mt_rand(0, self::DATE_WINDOW_SECONDS);
    }

    private function words(int $count, string $glue = ' '): string
    {
        $picked = [];

        for ($index = 0; $index < $count; $index++) {
            $picked[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
        }

        return implode($glue, $picked);
    }
}
