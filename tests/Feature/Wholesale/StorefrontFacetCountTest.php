<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Tag;
use App\Services\New\ProductCategoryFacetCountService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\BrandService;
use Modules\Wholesale\app\Services\CategoryService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\TagService;
use Tests\Feature\Vendor\ShopRanking\ShopRankingTestCase;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;

class StorefrontFacetCountTest extends ShopRankingTestCase
{
    use RequiresWholesaleAddon;

    private const SEARCH_KEYWORD = 'Rank product';

    private const BENGALI_KEYWORD = 'র‍্যাঙ্কপরীক্ষা';

    private const PAGE_SIZE = 20;

    public function test_scoped_category_and_brand_counts_equal_the_counts_over_the_scoped_product_ids(): void
    {
        $cast = $this->seedCast();
        $productService = $this->app->make(ProductWholesaleService::class);

        foreach ($this->scopes(shopId: (int) $cast['B']->id) as $label => $scope) {
            $this->assertFacetCountsOverProducts(
                productIds: $productService->getIds(filters: $scope),
                facetCounts: $productService->getScopedFacetCounts(filters: $scope),
                label: $label,
            );
        }
    }

    public function test_search_and_price_scoped_counts_equal_the_counts_over_the_listed_products(): void
    {
        config(['search.driver' => 'like']);
        $cast = $this->seedCast();
        $this->seedSearchAndPriceFixtures(cast: $cast);
        $productService = $this->app->make(ProductWholesaleService::class);

        foreach ($this->searchAndPriceScopes(shopId: (int) $cast['B']->id) as $label => [$keyword, $scope]) {
            $listedIds = $productService->getList(
                searchValue: $keyword,
                dataLimit: 'all',
                filters: [ProductWholesaleService::FILTER_ACTIVE => true, ...$scope],
            )->modelKeys();

            $this->assertNotSame([], $listedIds, $label);
            $this->assertFacetCountsOverProducts(
                productIds: $listedIds,
                facetCounts: $productService->getScopedFacetCounts(filters: $scope, searchValue: $keyword),
                label: $label,
            );
        }
    }

    public function test_scoped_counts_take_one_grouped_query_and_a_search_or_price_scope_reads_it_back_from_the_cache(): void
    {
        config(['search.driver' => 'like']);
        $cast = $this->seedCast();
        $this->seedSearchAndPriceFixtures(cast: $cast);
        $productService = $this->app->make(ProductWholesaleService::class);

        foreach ($this->searchAndPriceScopes(shopId: (int) $cast['B']->id) as $label => [$keyword, $scope]) {
            $cold = $this->capturedQueries(fn () => $productService->getScopedFacetCounts(filters: $scope, searchValue: $keyword));
            $warm = $this->capturedQueries(fn () => $productService->getScopedFacetCounts(filters: $scope, searchValue: $keyword));

            $this->assertCount(1, $this->productQueries(queries: $cold), $label);
            $this->assertSame([], $this->productQueries(queries: $warm), $label);
        }

        $clockScope = [ProductWholesaleService::FILTER_PRICE_DROPPED => true];
        $productService->getScopedFacetCounts(filters: $clockScope);

        $this->assertCount(1, $this->productQueries(queries: $this->capturedQueries(fn () => $productService->getScopedFacetCounts(filters: $clockScope))));
    }

    public function test_the_filter_tree_carries_the_counts_of_the_category_list_it_replaces(): void
    {
        $cast = $this->seedCast();
        $this->app->make(ProductCategoryFacetCountService::class)->rebuild();

        $categoryService = $this->app->make(CategoryService::class);
        $productService = $this->app->make(ProductWholesaleService::class);
        $filterTree = $categoryService->getCachedFilterTree(relations: [], productCounts: $productService->getActiveCategoryCountResolver());

        $this->assertSame($this->treeCounts(nodes: $this->countedCategoryList(countFilters: [])), $this->treeCounts(nodes: $filterTree), 'unscoped');

        foreach ($this->scopes(shopId: (int) $cast['B']->id) as $label => $scope) {
            $this->assertSame(
                $this->treeCounts(nodes: $this->countedCategoryList(countFilters: [CategoryService::COUNT_FILTER_PRODUCT_IDS => $productService->getIds(filters: $scope)])),
                $this->treeCounts(nodes: $categoryService->stampFilterTreeCounts(filterTree: $filterTree, productCounts: fn (string $column): array => $productService->getScopedFacetCounts(filters: $scope)[$column])),
                $label,
            );
        }
    }

    public function test_cached_storefront_lists_serve_the_uncached_page_without_recounting(): void
    {
        $this->seedCast();
        $productService = $this->app->make(ProductWholesaleService::class);

        foreach ($this->storefrontLists() as $label => [$filters, $sortBy]) {
            $listFilters = [ProductWholesaleService::FILTER_ACTIVE => true, ...$filters];
            $uncached = $productService->getList(dataLimit: self::PAGE_SIZE, page: 1, withCount: ['wishList'], filters: $listFilters, sortBy: $sortBy);

            foreach (['cold', 'warm'] as $pass) {
                $queries = $this->capturedQueries(function () use (&$cached, $productService, $listFilters, $sortBy): void {
                    $cached = $productService->getList(dataLimit: self::PAGE_SIZE, page: 1, filters: $listFilters, sortBy: $sortBy);
                });

                $this->assertSame($uncached->getCollection()->modelKeys(), $cached->getCollection()->modelKeys(), "{$label} {$pass}");
                $this->assertSame($uncached->total(), $cached->total(), "{$label} {$pass}");

                if ($pass === 'warm') {
                    $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'count(*) as aggregate')), $label);
                }
            }
        }
    }

    public function test_wholesale_tags_are_the_tags_of_active_wholesale_products_without_a_per_tag_exists(): void
    {
        $expected = Tag::query()
            ->whereHas('items', fn (Builder $products) => $products->businessModule(BusinessModule::WHOLESALE)->active())
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $queries = $this->capturedQueries(function () use (&$tags): void {
            $tags = $this->app->make(TagService::class)->getList(dataLimit: 'all', sortBy: TagService::SORT_POPULAR);
        });

        $this->assertSame($expected, $tags->pluck('id')->sort()->values()->all());
        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'exists (select')));
    }

    public function test_the_brand_filter_list_carries_the_scoped_brand_counts(): void
    {
        $cast = $this->seedCast();
        $productService = $this->app->make(ProductWholesaleService::class);
        $brandService = $this->app->make(BrandService::class);

        foreach ($this->scopes(shopId: (int) $cast['B']->id) as $label => $scope) {
            $counts = $productService->getScopedFacetCounts(filters: $scope)[ProductWholesaleService::FACET_BRAND_COLUMN];
            $expected = $brandService->getList(
                dataLimit: 'all',
                withCount: [BrandService::COUNT_RELATION_PRODUCTS],
                filters: ['status' => 1],
                sortBy: BrandService::SORT_PRIORITY,
                productCountFilters: [BrandService::COUNT_FILTER_PRODUCT_IDS => $productService->getIds(filters: $scope)],
            )->map(fn (Model $brand): array => [(int) $brand->id, (int) $brand->brand_products_count])->all();

            $this->assertSame(
                $expected,
                $brandService->getCachedFilterList(scope: $scope, relations: [], productCounts: fn (): array => $counts)
                    ->map(fn ($brand): array => [(int) $brand->id, (int) $brand->brand_products_count])
                    ->all(),
                $label,
            );
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function scopes(int $shopId): array
    {
        return [
            'featured' => [ProductWholesaleService::FILTER_FEATURED => 1],
            'discounted' => [ProductWholesaleService::FILTER_DISCOUNTED => true],
            'in demand' => [ProductWholesaleService::FILTER_IN_DEMAND => true],
            'price dropped' => [ProductWholesaleService::FILTER_PRICE_DROPPED => true],
            'one shop' => ['shop_id' => $shopId],
        ];
    }

    /** @return array<string, array{0: ?string, 1: array<string, mixed>}> */
    private function searchAndPriceScopes(int $shopId): array
    {
        return [
            'english keyword' => [self::SEARCH_KEYWORD, []],
            'bengali keyword' => [self::BENGALI_KEYWORD, []],
            'price range' => [null, [ProductWholesaleService::FILTER_MIN_PRICE => 5.0, ProductWholesaleService::FILTER_MAX_PRICE => 12.0]],
            'keyword and price' => [self::SEARCH_KEYWORD, [ProductWholesaleService::FILTER_MAX_PRICE => 8.0]],
            'keyword and shop' => [self::SEARCH_KEYWORD, ['shop_id' => $shopId]],
        ];
    }

    /** @param  array<string, Model>  $cast */
    private function seedSearchAndPriceFixtures(array $cast): void
    {
        $products = Product::query()
            ->withoutGlobalScopes()
            ->where('business_module', BusinessModule::WHOLESALE)
            ->whereIn('shop_id', array_map(fn (Model $shop): int => (int) $shop->id, $cast))
            ->orderBy('id')
            ->get();

        foreach ($products->values() as $index => $product) {
            DB::table('products')->where('id', $product->id)->update([
                'discounted_unit_price' => 4 + $index * 2,
                'sub_category_id' => $index % 2 === 0 ? 9101 : 9102,
                'brand_id' => $index % 3 === 0 ? null : 9201 + $index % 2,
            ]);
        }

        DB::table('translations')->insert([
            'translationable_type' => Product::class,
            'translationable_id' => $products->first()->id,
            'locale' => 'bn',
            'key' => 'name',
            'value' => self::BENGALI_KEYWORD.' পণ্য',
        ]);
    }

    /** @param  array<int, int>  $productIds */
    private function assertFacetCountsOverProducts(array $productIds, array $facetCounts, string $label): void
    {
        $this->assertSame(ProductWholesaleService::FACET_COUNT_COLUMNS, array_keys($facetCounts), $label);

        foreach (ProductWholesaleService::FACET_COUNT_COLUMNS as $column) {
            $this->assertSame(
                $this->countActive(productIds: $productIds, column: $column, constraint: fn (Builder $query) => $query->whereNotNull($column)),
                $this->sorted($facetCounts[$column]),
                "{$label} {$column}",
            );
        }
    }

    /** @return array<int, string> */
    private function productQueries(array $queries): array
    {
        return array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from `products`')));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?string}> */
    private function storefrontLists(): array
    {
        return [
            'featured' => [[ProductWholesaleService::FILTER_FEATURED => 1], null],
            'most demanded' => [[ProductWholesaleService::FILTER_IN_DEMAND => true], ProductWholesaleService::SORT_MOST_DEMANDED],
            'discounted' => [[ProductWholesaleService::FILTER_DISCOUNTED => true], ProductWholesaleService::SORT_DISCOUNT_DESC],
            'top rated' => [[], ProductWholesaleService::SORT_TOP_RATED],
            'every product' => [[], null],
        ];
    }

    /** @return array<int, int> */
    private function countActive(array $productIds, string $column, Closure $constraint): array
    {
        return $this->sorted(Product::query()
            ->withoutGlobalScopes()
            ->active()
            ->whereIn('id', $productIds === [] ? [0] : $productIds)
            ->tap($constraint)
            ->groupBy($column)
            ->selectRaw("{$column} AS facet_id, COUNT(*) AS product_count")
            ->toBase()
            ->pluck('product_count', 'facet_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all());
    }

    /** @return array<int, int> */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }

    private function countedCategoryList(array $countFilters): Collection
    {
        return $this->app->make(CategoryService::class)->getList(
            dataLimit: 'all',
            sortBy: CategoryService::SORT_LIST_PRIORITY,
            position: CategoryService::POSITION_CATEGORY,
            withProductCounts: true,
            productCountFilters: $countFilters,
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function treeCounts(iterable $nodes, int $level = 0): array
    {
        $attribute = ['product_count', 'sub_category_product_count', 'sub_sub_category_product_count'][$level] ?? null;
        $rows = [];

        foreach ($nodes as $node) {
            $rows[] = [
                'id' => (int) $node->id,
                'count' => $attribute === null ? null : (int) ($node->{$attribute} ?? 0),
                'children' => $attribute === null ? [] : $this->treeCounts(nodes: $node->childes ?? [], level: $level + 1),
            ];
        }

        return $rows;
    }

    /** @return array<int, string> */
    private function capturedQueries(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
    }
}
