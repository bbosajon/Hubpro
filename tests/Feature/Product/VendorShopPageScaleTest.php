<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\AuthorService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class VendorShopPageScaleTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const FACET_QUERY_MARKERS = [
        'select distinct `category_ids` from `products`',
        'select distinct `brand_id` from `products`',
        '`digital_product_authors`',
        '`digital_product_publishing_houses`',
        'COUNT(*) AS rating_count',
    ];

    private const FEATURED_RAIL_LIMIT = 12;

    private const FEATURED_PRIORITY_SORT = 'featured_product_priority';

    private const CSRF_TOKEN_PATTERNS = [
        '/name="_token" value="[^"]*"/',
        '/content="[A-Za-z0-9]{40}"/',
        '/data-csrf-token="[^"]*"/',
        '/(password|confirm_password)-\d+/',
    ];

    /**
     * @var array<string, string>
     */
    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_in_house_shop_page_never_binds_the_shop_product_id_list(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $inHouseShop = $this->inHouseShop();
        $inHouseProductIds = $this->activeProductIds(addedBy: ProductRetailService::ADDED_BY_ADMIN);

        $queries = $this->queriesWithBindings(fn () => $this->get(route('vendor-shop', ['slug' => $inHouseShop->slug]))->assertOk());

        foreach ($queries as $query) {
            $boundIds = array_intersect($inHouseProductIds, array_map(intval(...), array_filter($query['bindings'], is_numeric(...))));

            $this->assertLessThan(count($inHouseProductIds), count($boundIds), 'The shop page bound every in-house product id: '.Str::limit($query['query'], 200));
        }
    }

    public function test_in_house_shop_without_active_products_lists_no_author_or_publisher(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $inHouseShop = $this->emptyInHouseShopBesideAnAttachedVendorProduct();

        $response = $this->get(route('vendor-shop', ['slug' => $inHouseShop->slug]))->assertOk();

        $this->assertSame([], $this->rankedRows($response->viewData('digitalProductAuthors'), 'digital_product_author_count'));
        $this->assertSame([], $this->rankedRows($response->viewData('shopPublishingHouses'), 'publishing_house_products_count'));
    }

    public function test_the_digital_catalogue_api_of_an_in_house_shop_without_active_products_lists_no_author_or_publisher(): void
    {
        $inHouseShop = $this->emptyInHouseShopBesideAnAttachedVendorProduct();

        foreach (['/api/v6/digital-authors?slug=', '/api/v6/digital-publishing-houses?slug='] as $uri) {
            $this->getJson($uri.$inHouseShop->slug)->assertOk()->assertJsonPath('content.data', []);
        }
    }

    public function test_warm_shop_page_is_identical_to_the_cold_page_and_runs_no_facet_query(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $url = route('vendor-shop', ['slug' => $this->vendorShopWithProducts()->slug]);

        $cold = $this->get($url)->assertOk();
        $warmQueries = [];
        $warm = null;
        $warmQueries = $this->queries(function () use ($url, &$warm): void {
            $warm = $this->get($url)->assertOk();
        });

        $this->assertSame($this->withoutTokens($cold), $this->withoutTokens($warm));
        $this->assertSame([], array_values(array_filter(
            $warmQueries,
            static fn (string $sql): bool => Str::contains($sql, self::FACET_QUERY_MARKERS),
        )));
    }

    public function test_shop_page_facets_match_the_live_lists(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $shop = $this->vendorShopWithProducts();
        $sellerId = (int) $shop->seller_id;

        $response = $this->get(route('vendor-shop', ['slug' => $shop->slug]))->assertOk();
        $productIds = $this->activeProductIds(addedBy: ProductRetailService::ADDED_BY_SELLER, sellerId: $sellerId);
        $liveFeaturedIds = app(ProductRetailService::class)->getList(
            dataLimit: self::FEATURED_RAIL_LIMIT,
            page: 1,
            withCount: ['orderDetails', 'reviews', 'wishList'],
            filters: [
                ProductRetailService::FILTER_ACTIVE => true,
                'featured' => 1,
                'added_by_user' => ProductRetailService::ADDED_BY_SELLER,
                'seller_id' => $sellerId,
            ],
            sortBy: self::FEATURED_PRIORITY_SORT,
        )->getCollection()->pluck('id')->map(intval(...))->all();

        $this->assertSame($liveFeaturedIds, $response->viewData('featuredProductsList')->pluck('id')->map(intval(...))->all());
        $this->assertSame(
            $this->rankedRows(app(AuthorService::class)->getListRankedByProducts(
                unattachedProductCount: $this->unattachedDigitalCount(sellerId: $sellerId, attachedProductIds: app(AuthorService::class)->getAttachedProductIds()),
                productIds: $productIds,
                sellerId: $sellerId,
            ), 'digital_product_author_count'),
            $this->rankedRows($response->viewData('digitalProductAuthors'), 'digital_product_author_count'),
        );
        $this->assertSame(
            $this->rankedRows(app(PublishingHouseService::class)->getListRankedByProducts(
                unattachedProductCount: $this->unattachedDigitalCount(sellerId: $sellerId, attachedProductIds: app(PublishingHouseService::class)->getAttachedProductIds()),
                productIds: $productIds,
                sellerId: $sellerId,
            ), 'publishing_house_products_count'),
            $this->rankedRows($response->viewData('shopPublishingHouses'), 'publishing_house_products_count'),
        );
    }

    public function test_shop_page_facets_rebuild_on_the_first_read_after_a_product_write(): void
    {
        $shop = $this->vendorShopWithProducts();
        $product = Product::query()->active()->where('added_by', ProductRetailService::ADDED_BY_SELLER)->where('user_id', $shop->seller_id)->orderBy('id')->firstOrFail();
        $builds = 0;
        $facets = function () use (&$builds): array {
            $builds++;

            return ['build' => $builds];
        };
        $shopService = app(ShopService::class);

        $shopService->getCachedShopPageFacets(shop: $shop, clearanceOnly: false, facets: $facets);
        $shopService->getCachedShopPageFacets(shop: $shop, clearanceOnly: false, facets: $facets);
        $this->assertSame(1, $builds);

        $product->update(['minimum_order_qty' => (int) $product->minimum_order_qty + 1]);

        $this->assertSame(['build' => 2], $shopService->getCachedShopPageFacets(shop: $shop, clearanceOnly: false, facets: $facets));
    }

    public function test_cached_verification_metrics_match_the_live_figures_and_rebuild_after_a_review_write(): void
    {
        $review = Review::query()
            ->where('status', 1)
            ->whereHas('product', fn ($product) => $product->where('added_by', ProductRetailService::ADDED_BY_SELLER))
            ->orderBy('id')
            ->first();

        if ($review === null) {
            $this->markTestSkipped('Test database has no active review of a vendor product.');
        }

        $vendorId = (int) $review->product->user_id;
        $vendorService = app(VendorService::class);

        $this->assertSame($vendorService->getVerificationMetrics(id: $vendorId), $vendorService->getCachedVerificationMetrics(id: $vendorId));

        $review->update(['status' => 0]);

        $this->assertSame($vendorService->getVerificationMetrics(id: $vendorId), $vendorService->getCachedVerificationMetrics(id: $vendorId));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_theme_aster_renders_the_shop_page_and_skips_the_unused_directory_filters(): void
    {
        $this->bootTheme(self::ASTER_THEME);
        $shop = $this->vendorShopWithProducts();

        $this->get(route('vendor-shop', ['slug' => $shop->slug]))->assertOk();
        $this->get(route('vendor-shop', ['slug' => $this->inHouseShop()->slug]))->assertOk();

        $directory = $this->get(route('vendors'))->assertOk();

        $this->assertCount(0, $directory->viewData('categories'));
        $this->assertCount(0, $directory->viewData('activeBrands'));
    }

    private function vendorShopWithProducts(): Shop
    {
        $sellerId = Product::query()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->whereIn('user_id', Seller::query()->where('status', VendorService::STATUS_APPROVED)->select('id'))
            ->groupBy('user_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('user_id');
        $shop = $sellerId === null ? null : Shop::query()->where('seller_id', $sellerId)->whereNotNull('slug')->first();

        if ($shop === null) {
            $this->markTestSkipped('Test database has no approved vendor shop with active retail products.');
        }

        return $shop;
    }

    private function emptyInHouseShopBesideAnAttachedVendorProduct(): Shop
    {
        $this->pinBusinessSetting(type: 'digital_product', value: 1);
        $inHouseShop = Shop::query()->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->whereNotNull('slug')->first();

        if ($inHouseShop === null) {
            $this->markTestSkipped('Test database has no in-house shop.');
        }

        $vendorProductIds = Product::query()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->where('user_id', $this->vendorShopWithProducts()->seller_id)
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();
        Product::query()->whereIn('id', $vendorProductIds)->update(['product_type' => ProductRetailService::PRODUCT_TYPE_DIGITAL]);
        Product::query()->where('added_by', ProductRetailService::ADDED_BY_ADMIN)->update(['status' => 0]);
        $authorId = DB::table('authors')->insertGetId(['name' => 'Vendor only author '.uniqid()]);
        $publishingHouseId = DB::table('publishing_houses')->insertGetId(['name' => 'Vendor only publisher '.uniqid()]);
        DB::table('digital_product_authors')->insert(['author_id' => $authorId, 'product_id' => $vendorProductIds[0]]);
        DB::table('digital_product_publishing_houses')->insert(['publishing_house_id' => $publishingHouseId, 'product_id' => $vendorProductIds[0]]);
        AppCache::forgetAll();
        RequestMemo::flush();

        return $inHouseShop;
    }

    private function inHouseShop(): Shop
    {
        $shop = Shop::query()->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->whereNotNull('slug')->first();

        if ($shop === null || count($this->activeProductIds(addedBy: ProductRetailService::ADDED_BY_ADMIN)) < 2) {
            $this->markTestSkipped('Test database has no in-house shop with active retail products.');
        }

        return $shop;
    }

    /** @return array<int, int> */
    private function activeProductIds(string $addedBy, ?int $sellerId = null): array
    {
        return Product::query()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->where('added_by', $addedBy)
            ->when($sellerId !== null, fn ($query) => $query->where('user_id', $sellerId))
            ->pluck('id')
            ->map(intval(...))
            ->all();
    }

    private function unattachedDigitalCount(int $sellerId, array $attachedProductIds): int
    {
        return Product::query()
            ->active()
            ->businessModule(BusinessModule::RETAIL)
            ->where('product_type', ProductRetailService::PRODUCT_TYPE_DIGITAL)
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->where('user_id', $sellerId)
            ->whereNotIn('id', $attachedProductIds)
            ->count();
    }

    /** @return array<int, array{int, string, int}> */
    private function rankedRows(iterable $rows, string $countKey): array
    {
        $ranked = [];

        foreach ($rows as $row) {
            $ranked[] = [(int) $row['id'], (string) $row['name'], (int) $row[$countKey]];
        }

        return $ranked;
    }

    private function withoutTokens(TestResponse $response): string
    {
        return (string) preg_replace(self::CSRF_TOKEN_PATTERNS, 'TOKEN', (string) $response->getContent());
    }

    /** @return array<int, string> */
    private function queries(Closure $callback): array
    {
        return array_map(static fn (array $query): string => $query['query'], $this->queriesWithBindings($callback));
    }

    /** @return array<int, array{query: string, bindings: array<int, mixed>}> */
    private function queriesWithBindings(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return $queries;
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{new-messages,messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
