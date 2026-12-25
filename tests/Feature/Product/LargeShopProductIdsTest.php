<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LargeShopProductIdsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const MYSQL_PLACEHOLDER_LIMIT = 65535;

    private const CLONED_PRODUCTS = 70000;

    private const SEARCH_NEEDLE = 'Placeholderneedle';

    private int $largestBindingCount = 0;

    private Product $sourceProduct;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        RequestMemo::flush();
        AppCache::forgetAll();
        $this->rememberLanguageFiles();
        $this->bootActiveTheme();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $this->sourceProduct = $this->requireFixture(
            Product::query()
                ->where(['added_by' => 'admin', 'status' => 1, 'request_status' => 1, 'product_type' => 'physical'])
                ->whereHas('retailDetail')
                ->orderBy('id')
                ->first(),
            'active in-house physical product with retail details',
        );

        $this->cloneInHouseProducts();

        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            $this->largestBindingCount = max($this->largestBindingCount, count($bindings));
        });
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function pagesOfABigShop(): array
    {
        return [
            'shop list' => ['/vendors'],
            'storefront search' => ['/products?name='.self::SEARCH_NEEDLE],
            'digital authors API' => ['/api/v6/digital-authors'],
            'digital publishing houses API' => ['/api/v6/digital-publishing-houses'],
        ];
    }

    #[DataProvider('pagesOfABigShop')]
    public function test_a_page_of_a_shop_above_the_placeholder_limit_answers(string $uri): void
    {
        $this->get($uri)->assertOk();

        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    public static function shopScopedApisOfABigShop(): array
    {
        return [
            'shop brands' => ['/api/v6/brands?shop_slug='],
            'shop categories' => ['/api/v6/categories?shop_slug='],
            'shop digital authors' => ['/api/v6/digital-authors?slug='],
            'shop digital publishing houses' => ['/api/v6/digital-publishing-houses?slug='],
        ];
    }

    #[DataProvider('shopScopedApisOfABigShop')]
    public function test_a_shop_scoped_api_of_a_shop_above_the_placeholder_limit_answers(string $uriWithoutSlug): void
    {
        $inHouseShop = $this->requireFixture(
            Shop::query()->where('author_type', 'admin')->whereNotNull('slug')->first(),
            'in-house shop with a slug',
        );

        $this->getJson($uriWithoutSlug.$inHouseShop->slug)->assertOk();

        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    public function test_the_product_page_of_a_shop_above_the_placeholder_limit_answers(): void
    {
        $this->get('/product/'.$this->sourceProduct->slug)->assertOk();

        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    public function test_search_still_finds_the_matching_products(): void
    {
        $this->get('/products?name='.self::SEARCH_NEEDLE)
            ->assertOk()
            ->assertSee(self::SEARCH_NEEDLE);
    }

    private function cloneInHouseProducts(): void
    {
        $columns = array_values(array_diff(DB::getSchemaBuilder()->getColumnListing('products'), ['id', 'name', 'slug']));
        $columnList = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sourceColumns = implode(', ', array_map(static fn (string $column): string => 'p.`'.$column.'`', $columns));

        DB::statement('SET SESSION cte_max_recursion_depth = '.(self::CLONED_PRODUCTS + 1));
        DB::insert(
            'INSERT INTO products (`name`, `slug`, '.$columnList.')
             WITH RECURSIVE sequence (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM sequence WHERE n < ?)
             SELECT CONCAT(?, " ", sequence.n), CONCAT("placeholder-needle-", sequence.n), '.$sourceColumns.'
             FROM sequence CROSS JOIN products p WHERE p.id = ?',
            [self::CLONED_PRODUCTS, self::SEARCH_NEEDLE, $this->sourceProduct->id],
        );
    }

    private function bootActiveTheme(): void
    {
        $theme = env('WEB_THEME') ?: 'default';
        $path = base_path('resources/themes/'.$theme);

        if (! defined('VIEW_FILE_NAMES') && is_file($path.'/file_names.php')) {
            define('VIEW_FILE_NAMES', include $path.'/file_names.php');
        }

        $this->app['view']->addLocation($path);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }
}
