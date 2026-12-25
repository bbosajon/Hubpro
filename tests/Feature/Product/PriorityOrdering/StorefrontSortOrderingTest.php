<?php

namespace Tests\Feature\Product\PriorityOrdering;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
class StorefrontSortOrderingTest extends PriorityOrderingTestCase
{
    #[DataProvider('storefrontSortCases')]
    public function test_each_storefront_sort_and_rating_band_keeps_its_current_order(string $group, array $settings, array $expected): void
    {
        $this->applySettings($settings);

        $surfaces = $this->surfaces($group);
        $actual = array_map(fn (callable $resolve): array => $resolve(), $surfaces);

        $this->assertSame(array_keys($expected), array_keys($actual));

        foreach ($expected as $surface => $order) {
            $this->assertOrderWithTies(expected: $order, actual: $actual[$surface], surface: $surface);
        }
    }

    public function test_rating_counts_bucket_each_product_by_its_average_rating(): void
    {
        $products = $this->service()->getStorefrontList(filters: ['brand_ids' => [$this->brandId]]);

        $this->assertSame(
            ['rating_1' => 0, 'rating_2' => 1, 'rating_3' => 1, 'rating_4' => 2, 'rating_5' => 1],
            $this->service()->getRatingCounts($products),
        );
    }

    public static function storefrontSortCases(): array
    {
        return PriorityOrderingCases::storefrontSorts();
    }

    /** @return array<string, callable(): array<int, string>> */
    private function surfaces(string $group): array
    {
        [$kind, $value] = explode(':', $group, 2);

        return match ($kind) {
            'sort' => [
                'storefront' => fn () => $this->storefront(filters: [], sortBy: $value),
                'shop_grid' => fn () => $this->shopGrid(['sort_by' => $value]),
            ],
            'ranked' => [
                'storefront' => fn () => $this->storefront(filters: ['data_from' => $value], sortBy: 'latest'),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => $value, 'sort_by' => 'latest']),
            ],
            'clearance' => [
                'storefront' => fn () => $this->inactiveClearanceStorefront(sortBy: $value),
            ],
            'rating' => [
                'storefront' => fn () => $this->storefront(['rating' => array_map('intval', explode(',', $value))]),
                'shop_grid' => fn () => $this->shopGrid(['rating' => array_map('intval', explode(',', $value))]),
            ],
        };
    }

    /** @return array<int, string> */
    private function inactiveClearanceStorefront(string $sortBy): array
    {
        DB::table('stock_clearance_products')->where('product_id', $this->productIds['apple'])->update(['is_active' => 0]);

        return $this->storefront(
            filters: ['offer_type' => 'clearance_sale', 'clearance_product_ids' => array_values($this->productIds)],
            sortBy: $sortBy,
        );
    }
}
