<?php

namespace Tests\Feature\Product;

use App\Http\Controllers\Web\v6\HomeController;
use App\Http\Controllers\Web\v6\ProductDetailsController;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\Review;
use App\Services\Cache\AppCache;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use App\Services\New\ShopService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

class StorefrontCatalogueScaleTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use ResolvesShopFigures;

    private const THEME_VIEWS = [
        'home' => ['web-views.home', 'theme-views.home'],
        'products_details' => ['web-views.products.details', 'theme-views.product.details'],
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        AppCache::forgetAll();
        $this->rememberLanguageFiles();
        $this->bootActiveTheme();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_home_page_never_loads_every_in_house_product_id_or_sorts_the_catalogue_randomly(): void
    {
        $this->requireActiveInHouseProduct();

        $queries = $this->queries(fn () => $this->get(route('home'))->assertOk());

        $this->assertSame([], $this->unboundedProductIdQueries($queries));
        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => Str::startsWith($sql, 'select `products`.*') && Str::contains(strtolower($sql), 'order by rand()'))));
    }

    public function test_home_view_data_renders_in_both_themes(): void
    {
        $this->requireActiveInHouseProduct();

        $data = app(HomeController::class)->index()->getData();

        foreach (self::THEME_VIEWS['home'] as $view) {
            $this->assertNotSame('', view($view, $data)->render(), $view.' rendered nothing.');
        }

        $inHouseShop = $data['topVendorsList']->first();

        $this->assertSame((int) getInHouseShopConfig(key: 'id'), (int) $inHouseShop->id);
        $this->assertLessThanOrEqual(3, count($inHouseShop->products));
        $this->assertLessThanOrEqual(8, count($data['justForYouProducts']));
    }

    public function test_in_house_shop_figures_match_the_live_counts_and_are_served_warm_without_queries(): void
    {
        $this->requireActiveInHouseProduct();
        $shopService = app(ShopService::class);
        $productService = app(ProductRetailService::class);
        $inHouseFilters = ['added_by_user' => ProductRetailService::ADDED_BY_ADMIN];

        $figures = $shopService->getCachedShopFigures(shop: getInHouseShopConfig(), ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount());
        $rating = app(ReviewService::class)->getRatingBreakdownForProducts(productIds: $productService->getActiveIdQuery(filters: $inHouseFilters));

        $this->assertSame($productService->countActive(filters: $inHouseFilters), $figures['products_count']);
        $this->assertSame($rating['rating_count'], $figures['rating_count']);
        $this->assertSame($rating['total_rating'], $figures['total_rating']);
        $this->assertEqualsWithDelta((float) $rating['average_rating'], (float) $figures['average_rating'], 0.000001);
        $this->assertEqualsWithDelta((float) $rating['positive_percentage'], (float) $figures['positive_percentage'], 0.000001);
        $this->assertSame(app(OrderService::class)->count(filters: ['seller_is' => ProductRetailService::ADDED_BY_ADMIN]), $figures['orders_count']);

        $warmQueries = $this->queries(fn () => $shopService->getCachedShopFigures(shop: getInHouseShopConfig(), ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount()));

        $this->assertSame([], $warmQueries);
    }

    public function test_in_house_shop_figures_rebuild_after_a_review_changes(): void
    {
        $review = $this->requireFixture(
            Review::query()
                ->where('status', 1)
                ->whereHas('product', fn ($product) => $product->active()->where('added_by', ProductRetailService::ADDED_BY_ADMIN))
                ->first(),
            'active review of an active in-house product',
        );
        $shopService = app(ShopService::class);
        $before = $shopService->getCachedShopFigures(shop: getInHouseShopConfig(), ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount());

        $review->update(['status' => 0]);

        $servedRightAfterWrite = $shopService->getCachedShopFigures(shop: getInHouseShopConfig(), ownerProductFigures: $this->ownerProductFigures(), orderCount: $this->orderCount());

        $this->assertSame($before['rating_count'] - 1, $servedRightAfterWrite['rating_count'], 'The first read after a review change must show it.');
    }

    public function test_header_discounted_count_is_cached_and_exact_on_the_first_read_after_a_write(): void
    {
        $service = app(ProductRetailService::class);
        $discounted = $this->requireFixture(
            Product::query()->active()->where('discount', '>', 0)->first(),
            'active discounted product',
        );
        $clearanceProductIds = app(StockClearanceProductService::class)->getProductIds(running: true);
        $uncachedCount = fn (): int => $service->count([
            ProductRetailService::FILTER_ACTIVE => true,
            ProductRetailService::FILTER_DISCOUNTED_OR_IDS => $clearanceProductIds,
        ]);

        $before = $service->getCachedDiscountedCount(clearanceProductIds: $clearanceProductIds);

        $this->assertSame($uncachedCount(), $before);
        $this->assertSame([], $this->queries(fn () => $service->getCachedDiscountedCount(clearanceProductIds: $clearanceProductIds)));

        $discounted->update(['discount' => 0]);
        $expectedAfterWrite = $uncachedCount();

        $this->assertSame($expectedAfterWrite, $service->getCachedDiscountedCount(clearanceProductIds: $clearanceProductIds), 'The first read after a write must show the new count.');
    }

    public function test_random_active_ids_are_distinct_active_and_bounded(): void
    {
        $productService = app(ProductRetailService::class);
        $inHouseFilters = ['added_by_user' => ProductRetailService::ADDED_BY_ADMIN];
        $activeCount = $productService->countActive(filters: $inHouseFilters);

        $ids = [];
        $queries = $this->queries(function () use ($productService, $inHouseFilters, &$ids): void {
            $ids = $productService->getRandomActiveIds(limit: 5, filters: $inHouseFilters);
        });

        $this->assertCount(min(5, $activeCount), $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame([], array_values(array_diff($ids, $productService->getActiveIds(filters: [...$inHouseFilters, 'id' => $ids]))));
        $this->assertLessThanOrEqual(5, count($queries));
        $this->assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => Str::contains(strtolower($sql), 'rand()'))));
        $this->assertSame([], $productService->getRandomActiveIds(limit: 0));
    }

    public function test_product_page_counts_the_seller_catalogue_once_and_renders_in_both_themes(): void
    {
        $product = $this->requireActiveInHouseProduct();
        $productService = app(ProductRetailService::class);

        $data = app(ProductDetailsController::class)->show($product->slug)->getData();

        $this->assertSame(
            $productService->countActive(filters: ['added_by' => ProductRetailService::ADDED_BY_IN_HOUSE, 'seller_id' => $product->user_id]),
            $data['sellerProductCount'],
        );
        $this->assertLessThanOrEqual(5, $data['moreProductFromSeller']->count());
        $this->assertNotContains($product->id, $data['moreProductFromSeller']->pluck('id')->all());
        $this->assertNotContains($product->id, $data['relatedProducts']->pluck('id')->all());

        foreach (self::THEME_VIEWS['products_details'] as $view) {
            $this->assertNotSame('', view($view, $data)->render(), $view.' rendered nothing.');
        }

        $warmQueries = $this->queries(fn () => $this->get(route('product', $product->slug))->assertOk());

        $this->assertSame([], array_values(array_filter(
            $warmQueries,
            static fn (string $sql): bool => Str::startsWith($sql, 'select count(*) as aggregate from `products`'),
        )));
    }

    public function test_warm_shop_list_runs_no_in_house_order_or_product_count(): void
    {
        $this->requireActiveInHouseProduct();

        $this->get(route('vendors'))->assertOk();
        $warmQueries = $this->queries(fn () => $this->get(route('vendors'))->assertOk());

        $this->assertSame([], array_values(array_filter(
            $warmQueries,
            static fn (string $sql): bool => Str::startsWith($sql, ['select count(*) as aggregate from `orders`', 'select count(*) as aggregate from `products`']),
        )));
    }

    private function requireActiveInHouseProduct(): Product
    {
        return $this->requireFixture(
            Product::query()
                ->active()
                ->where('added_by', ProductRetailService::ADDED_BY_ADMIN)
                ->where('business_module', 'retail')
                ->whereNotNull('slug')
                ->orderBy('id')
                ->first(),
            'active in-house retail product',
        );
    }

    /** @return array<int, string> */
    private function unboundedProductIdQueries(array $queries): array
    {
        return array_values(array_filter($queries, static function (string $sql): bool {
            $selectsOnlyIds = Str::startsWith($sql, ['select `id` from `products`', 'select `products`.`id` from `products`']);

            return $selectsOnlyIds && ! Str::contains($sql, [' limit ', '`products`.`id` in (', '`id` in (']);
        }));
    }

    /** @return array<int, string> */
    private function queries(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $queries = array_map(static fn (array $query): string => $query['query'], DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }

    private function bootActiveTheme(): void
    {
        $theme = env('WEB_THEME') ?: 'default';
        $path = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES') && is_file($path.'/file_names.php')) {
            define('VIEW_FILE_NAMES', include $path.'/file_names.php');
        }

        $this->app['view']->addLocation($path);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::share('errors', new ViewErrorBag);
        View::composer('*', WebConfigComposer::class);
    }
}
