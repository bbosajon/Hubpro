<?php

namespace Tests\Feature\Product;

use App\Services\New\BusinessSettingService;
use App\Services\New\ProductRetailService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Product\PriorityOrdering\PriorityOrderingTestCase;

#[RunTestsInSeparateProcesses]
class StorefrontListPaginationTest extends PriorityOrderingTestCase
{
    private const NAME_ORDER = ['apple', 'banana', 'item1', 'item10', 'item2upper', 'item2lower'];

    public function test_storefront_list_selects_one_page_in_sql(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = $this->service()->getStorefrontList(
            filters: ['brand_ids' => [$this->brandId]],
            sortBy: ProductRetailService::SORT_NAME_A_TO_Z,
            dataLimit: 2,
            page: 2,
        );

        $productQueries = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => str_contains($sql, '`products`') && ! str_contains($sql, 'count(*) as aggregate'),
        );

        $this->assertInstanceOf(LengthAwarePaginator::class, $products);
        $this->assertSame(6, $products->total());
        $this->assertSame(3, $products->lastPage());
        $this->assertSame(['item1', 'item10'], $this->labels($products));
        $this->assertNotEmpty($productQueries);

        $pageQueries = array_filter($productQueries, fn (string $sql): bool => str_contains($sql, 'limit 2 offset 2'));
        $pageRowQueries = array_filter($productQueries, fn (string $sql): bool => str_contains($sql, '`products`.`id` in (?, ?)'));

        $this->assertCount(1, $pageQueries);
        $this->assertCount(1, $pageRowQueries);
        $this->assertCount(count($productQueries), [...$pageQueries, ...$pageRowQueries]);
    }

    public function test_pages_concatenate_to_the_full_ordering_with_an_id_tie_break(): void
    {
        $pages = [];

        foreach ([1, 2, 3] as $page) {
            $pages = [...$pages, ...$this->labels($this->service()->getStorefrontList(
                filters: ['brand_ids' => [$this->brandId]],
                sortBy: ProductRetailService::SORT_NAME_A_TO_Z,
                dataLimit: 2,
                page: $page,
            ))];
        }

        $this->assertSame(self::NAME_ORDER, $pages);
    }

    public function test_priority_ordering_runs_in_sql_ahead_of_the_storefront_tie_break(): void
    {
        $this->applySettings([
            'feature_deal_priority' => [
                'custom_sorting_status' => 1,
                'sort_by' => 'a_to_z',
                'out_of_stock_product' => 'desc',
                'temporary_close_sorting' => 'desc',
            ],
        ]);

        $products = $this->service()->getStorefrontList(
            filters: [
                'brand_ids' => [$this->brandId],
                'offer_type' => ProductRetailService::OFFER_FEATURED_DEAL,
                'featured_deal_product_ids' => array_values($this->productIds),
            ],
            dataLimit: 50,
        );

        $this->assertSame(['apple', 'banana', 'item10', 'item2lower', 'item2upper', 'item1'], $this->labels($products));
        $this->assertSame(1, $products->getCollection()->firstWhere('id', $this->productIds['apple'])->flash_deal_status);
    }

    public function test_keyword_relevance_ranks_ahead_of_the_admin_sort_on_a_featured_list(): void
    {
        $this->applySettings([
            'featured_product_priority' => [
                'custom_sorting_status' => 1,
                'sort_by' => 'a_to_z',
            ],
        ]);

        $products = $this->service()->getStorefrontList(
            filters: [
                'brand_ids' => [$this->brandId],
                ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_FEATURED,
                ProductRetailService::FILTER_NAME => 'e',
            ],
            dataLimit: 50,
        );

        $this->assertSame(['item1', 'item10', 'item2upper', 'item2lower', 'apple'], $this->labels($products));
    }

    public function test_featured_section_without_a_keyword_keeps_the_admin_sort_first(): void
    {
        $this->applySettings([
            'featured_product_priority' => [
                'custom_sorting_status' => 1,
                'sort_by' => 'a_to_z',
            ],
        ]);

        $products = $this->service()->getPrioritySectionList(section: ProductRetailService::SECTION_FEATURED, dataLimit: 'all');

        $this->assertSame(['apple', 'item1', 'item10', 'item2upper', 'item2lower'], $this->labels($products));
    }

    public function test_rating_counts_are_one_grouped_aggregate_matching_the_listed_products(): void
    {
        $filters = ['brand_ids' => [$this->brandId]];

        app(BusinessSettingService::class)->getCachedList();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $aggregated = $this->service()->getStorefrontRatingCounts(filters: $filters);

        $queryCount = count(DB::getQueryLog());

        $this->assertSame(1, $queryCount);
        $this->assertSame(['rating_1' => 0, 'rating_2' => 1, 'rating_3' => 1, 'rating_4' => 2, 'rating_5' => 1], $aggregated);
        $this->assertSame(
            $this->service()->getRatingCounts($this->service()->getStorefrontList(filters: $filters, dataLimit: 50)),
            $aggregated,
        );
        $this->assertSame(
            ['rating_1' => 0, 'rating_2' => 0, 'rating_3' => 1, 'rating_4' => 2, 'rating_5' => 0],
            $this->service()->getStorefrontRatingCounts(filters: [...$filters, ProductRetailService::FILTER_RATING => [3, 4]]),
        );
    }

    public function test_rating_band_keeps_products_whose_average_falls_inside_the_band(): void
    {
        $products = $this->service()->getStorefrontList(
            filters: [
                'brand_ids' => [$this->brandId],
                ProductRetailService::FILTER_RATINGS => 4,
                ProductRetailService::FILTER_RATING_BAND => 4,
            ],
            sortBy: ProductRetailService::SORT_NAME_A_TO_Z,
            dataLimit: 50,
        );

        $this->assertSame(['item10', 'item2lower'], $this->labels($products));
    }

    public function test_priority_section_list_returns_a_paginator_in_the_section_order(): void
    {
        $everything = $this->service()->getPrioritySectionList(section: ProductRetailService::SECTION_FEATURED, dataLimit: 'all');
        $firstPage = $this->service()->getPrioritySectionList(section: ProductRetailService::SECTION_FEATURED, dataLimit: 2);

        $this->assertInstanceOf(LengthAwarePaginator::class, $everything);
        $this->assertSame(['item1', 'apple', 'item2upper', 'item2lower', 'item10'], $this->labels($everything));
        $this->assertSame(['item1', 'apple'], $this->labels($firstPage));
        $this->assertSame($this->section(ProductRetailService::SECTION_FEATURED), $this->labels($everything));
    }

    public function test_priority_section_list_rejects_an_unknown_section(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service()->getPrioritySectionList(section: 'unknown', dataLimit: 2);
    }
}
