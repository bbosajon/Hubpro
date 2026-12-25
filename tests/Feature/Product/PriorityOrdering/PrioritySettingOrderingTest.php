<?php

namespace Tests\Feature\Product\PriorityOrdering;

use App\Services\New\ProductRetailService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
class PrioritySettingOrderingTest extends PriorityOrderingTestCase
{
    #[DataProvider('prioritySettingCases')]
    public function test_each_priority_setting_option_keeps_its_current_order(string $group, array $settings, array $expected): void
    {
        $this->applySettings($settings);

        $surfaces = $this->surfaces($group);
        $actual = array_map(fn (callable $resolve): array => $resolve(), $surfaces);

        $this->assertSame(array_keys($expected), array_keys($actual));

        foreach ($expected as $surface => $order) {
            $this->assertOrderWithTies(expected: $order, actual: $actual[$surface], surface: $surface);
        }
    }

    public static function prioritySettingCases(): array
    {
        return PriorityOrderingCases::settings();
    }

    /**
     * @return array<string, callable(): array<int, string>>
     */
    private function surfaces(string $group): array
    {
        $allIds = array_values($this->productIds);

        return match ($group) {
            'featured' => [
                'storefront' => fn () => $this->storefront(['data_from' => 'featured']),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => 'featured']),
                'section' => fn () => $this->section(ProductRetailService::SECTION_FEATURED),
                'home_rail' => fn () => $this->homeFeaturedRail(),
            ],
            'top_rated' => [
                'storefront' => fn () => $this->storefront(['data_from' => 'top-rated']),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => 'top-rated']),
                'section' => fn () => $this->section(ProductRetailService::SECTION_TOP_RATED),
            ],
            'best_selling' => [
                'storefront' => fn () => $this->storefront(['data_from' => 'best-selling']),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => 'best-selling']),
                'section' => fn () => $this->section(ProductRetailService::SECTION_BEST_SELLING),
            ],
            'featured_deal' => [
                'storefront' => fn () => $this->storefront(['offer_type' => 'featured_deal', 'featured_deal_product_ids' => $allIds]),
                'shop_grid' => fn () => $this->shopGrid(['offer_type' => 'featured_deal']),
                'home_rail' => fn () => $this->labels(getFeaturedDealsProductList()),
            ],
            'flash_deal' => [
                'storefront' => fn () => $this->storefront(
                    filters: ['offer_type' => 'flash-deals', 'flash_deals_id' => $this->flashDealId, 'flash_deal_product_ids' => $allIds],
                    type: ProductRetailService::OFFER_FLASH_DEALS,
                ),
            ],
            'clearance' => [
                'storefront' => fn () => $this->storefront(['offer_type' => 'clearance_sale', 'clearance_product_ids' => $allIds]),
                'shop_grid' => fn () => $this->shopGrid(['offer_type' => 'clearance_sale']),
                'home_rail' => fn () => $this->homeClearanceRail(),
            ],
            'vendor_list' => [
                'storefront' => fn () => $this->storefront(filters: [], sellerId: $this->sellerIds['open'], addedBy: 'seller'),
                'shop_grid' => fn () => $this->shopGrid([], $this->sellerIds['open'], 'seller'),
            ],
            'search' => [
                'storefront' => fn () => $this->storefront(['data_from' => 'search', 'name' => self::SEARCH_KEYWORD, 'search' => self::SEARCH_KEYWORD]),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => 'search', 'name' => self::SEARCH_KEYWORD, 'search' => self::SEARCH_KEYWORD]),
                'section' => fn () => $this->section(ProductRetailService::SECTION_SEARCH, ['search' => self::SEARCH_KEYWORD]),
            ],
            'category' => [
                'storefront' => fn () => $this->storefront(['data_from' => 'category']),
                'shop_grid' => fn () => $this->shopGrid(['data_from' => 'category']),
            ],
            'new_arrival' => [
                'section' => fn () => $this->section(ProductRetailService::SECTION_NEW_ARRIVAL),
                'home_rail' => fn () => $this->homeNewArrivalRail(),
            ],
        };
    }
}
