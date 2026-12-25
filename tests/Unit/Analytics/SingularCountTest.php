<?php

namespace Tests\Unit\Analytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SingularCountTest extends TestCase
{
    public static function counts(): array
    {
        return [
            'one' => [1, true],
            'formatted one' => ['1', true],
            'one more' => ['+1', true],
            'one fewer' => ['-1', true],
            'zero' => [0, false],
            'two' => ['2', false],
            'eleven' => ['11', false],
            'one thousand' => ['1,000', false],
            'compact one thousand' => ['1.0K', false],
            'one and a half' => [1.5, false],
        ];
    }

    #[DataProvider('counts')]
    public function test_only_exactly_one_is_singular(int|float|string $count, bool $isSingular): void
    {
        $this->assertSame($isSingular, isSingularCount($count));
    }
}
