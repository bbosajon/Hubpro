<?php

namespace Tests\Feature\LoadTest;

use App\Http\Controllers\Web\v6\HomeController;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\New\Analytics\OrderStatusHistoryAnalyticsService;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\CustomerService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Fluent;
use ReflectionMethod;
use Tests\TestCase;

class LargeTableQueryShapeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_customer_name_search_is_an_id_subquery_and_a_blank_one_matches_nobody(): void
    {
        $service = app(CustomerService::class);

        $this->assertInstanceOf(Builder::class, $service->getIdQueryMatchingAnyNameWord(searchValue: 'ann lee'));
        $this->assertSame(0, $service->getIdQueryMatchingAnyNameWord(searchValue: '')->count());
        $this->assertSame(0, $service->getIdQueryMatchingAnyNameWord(searchValue: '   ')->count());
    }

    public function test_the_delivered_order_ids_of_the_delivery_report_are_a_subquery(): void
    {
        $query = app(OrderStatusHistoryAnalyticsService::class)->getFirstReachedStatusBetweenQuery(
            status: 'delivered',
            from: now()->subMonth(),
            to: now(),
        );

        $this->assertStringContainsString('select `order_id`, MIN(created_at) AS first_reached_at from `order_status_histories`', $query->toSql());
    }

    public function test_in_house_products_are_counted_and_rated_through_a_subquery(): void
    {
        $service = app(ProductRetailService::class);

        $this->assertSame(
            $service->getInHouseIdQuery()->count(),
            $service->count(filters: ['added_by' => ProductRetailService::ADDED_BY_ADMIN]),
        );
    }

    public function test_reviews_filter_by_product_with_an_in_subquery_instead_of_exists(): void
    {
        $query = new ReflectionMethod(ReviewService::class, 'query');
        $sql = $query->invoke(app(ReviewService::class))->toSql();

        $this->assertStringContainsString('not in (select `id` from `products`', $sql);
        $this->assertStringNotContainsString('exists', $sql);
    }

    public function test_the_where_has_in_macro_matches_where_has_and_compiles_to_an_in_subquery(): void
    {
        $constraint = fn (Builder $order) => $order->where('is_guest', 0);

        $viaIn = OrderDetail::query()->whereHasIn('order', $constraint);
        $viaExists = OrderDetail::query()->whereHas('order', $constraint);

        $this->assertStringContainsString('`order_details`.`order_id` in (select `orders`.`id` from `orders`', $viaIn->toSql());
        $this->assertSame($viaExists->count(), $viaIn->count());
    }

    public function test_the_deal_scopes_filter_products_with_an_in_subquery(): void
    {
        $this->assertStringContainsString('`products`.`id` in (select `product_id` from `flash_deal_products`', Product::query()->flashDeal(1)->toSql());
        $this->assertStringContainsString('`products`.`id` in (select `product_id` from `flash_deal_products`', Product::query()->featuredDeal(1)->toSql());
    }

    public function test_storefront_facets_and_menus_are_cached_as_lean_rows_with_every_field_the_themes_read(): void
    {
        $brand = app(BrandService::class)->getCachedFacetList()->first();
        $category = app(CategoryService::class)->getCachedFacetTree()->first();
        $menuRoot = app(CategoryService::class)->getCachedMenuRoots()->first();

        if ($brand !== null) {
            $this->assertInstanceOf(Fluent::class, $brand);
            $this->assertSame(['id', 'name', 'slug', 'brand_products_count'], array_keys($brand->toArray()));
        }

        foreach (array_filter([$category, $menuRoot]) as $node) {
            $this->assertInstanceOf(Fluent::class, $node);
            $this->assertSame(
                ['id', 'name', 'slug', 'icon_full_url', 'product_count', 'sub_category_product_count', 'sub_sub_category_product_count', 'childes'],
                array_slice(array_keys($node->toArray()), 0, 8),
            );
            $this->assertSame($node['id'], $node->id);
        }

        if ($menuRoot !== null) {
            $this->assertSame(CategoryService::CHILD_COUNT_ATTRIBUTE, array_keys($menuRoot->toArray())[8]);
            $this->assertTrue($menuRoot['childes']->isEmpty());
        }
    }

    public function test_the_home_brand_slider_loads_only_the_brands_it_shows(): void
    {
        $brands = app(BrandService::class)->getCachedActiveList(limit: HomeController::BRAND_LIMIT);

        $this->assertLessThanOrEqual(HomeController::BRAND_LIMIT, $brands->count());
    }
}
