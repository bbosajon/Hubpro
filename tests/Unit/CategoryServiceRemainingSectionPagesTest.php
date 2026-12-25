<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Services\New\CategoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CategoryServiceRemainingSectionPagesTest extends TestCase
{
    public static function sectionPages(): array
    {
        return [
            'seven sections from the first page' => [7, 2, 1, [2 => 2, 3 => 2, 4 => 1]],
            'an exact multiple' => [6, 2, 1, [2 => 2, 3 => 2]],
            'every section on the first page' => [2, 2, 1, []],
            'no sections' => [0, 6, 1, []],
            'seven sections from the third page' => [7, 2, 3, [4 => 1]],
            'a page past the last one' => [7, 2, 9, []],
            'a zero page size counts as one' => [2, 0, 1, [2 => 1]],
        ];
    }

    #[DataProvider('sectionPages')]
    public function test_remaining_pages_hold_every_later_section_once(int $sectionCount, int $perPage, int $page, array $expected): void
    {
        $service = new CategoryService(new Category);

        $this->assertSame($expected, $service->getRemainingSectionPageSizes(sectionCount: $sectionCount, perPage: $perPage, page: $page));
    }
}
