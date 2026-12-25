<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Author;
use App\Models\Product;
use App\Models\PublishingHouse;
use App\Services\Cache\AppCache;
use App\Services\New\AuthorService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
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

class LargeDigitalCatalogueIdsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const MYSQL_PLACEHOLDER_LIMIT = 65535;

    private const CLONED_PRODUCTS = 70000;

    private const CLONE_SLUG_PREFIX = 'attached-digital-clone-';

    private int $largestBindingCount = 0;

    private Product $sourceProduct;

    private Author $author;

    private PublishingHouse $publishingHouse;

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
                ->where(['added_by' => 'admin', 'status' => 1, 'request_status' => 1])
                ->whereHas('retailDetail')
                ->orderBy('id')
                ->first(),
            'active in-house product with retail details',
        );

        $this->sourceProduct->forceFill(['product_type' => 'digital'])->save();

        $this->author = Author::query()->create(['name' => 'Placeholder limit author']);
        $this->publishingHouse = PublishingHouse::query()->create(['name' => 'Placeholder limit house']);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function pagesFilteringByAttachedDigitalProducts(): array
    {
        return [
            'digital authors API' => ['GET', '/api/v6/digital-authors', []],
            'digital publishing houses API' => ['GET', '/api/v6/digital-publishing-houses', []],
            'products without an author' => ['GET', '/products?author_id=0', []],
            'products without a publishing house' => ['GET', '/products?publishing_house_id=0', []],
            'products of the author or without one' => ['GET', '/products?author_ids[]=0&author_ids[]={author}', []],
            'products of the house or without one' => ['GET', '/products?publishing_house_ids[]=0&publishing_house_ids[]={house}', []],
            'filter API by author and house' => ['POST', '/api/v6/products/filter', ['product_authors' => [0, '{author}'], 'publishing_houses' => [0, '{house}']]],
        ];
    }

    #[DataProvider('pagesFilteringByAttachedDigitalProducts')]
    public function test_a_page_filtering_by_more_attached_products_than_the_placeholder_limit_answers(string $method, string $uri, array $payload): void
    {
        $this->cloneAndAttachDigitalProducts();

        $replacements = ['{author}' => (string) $this->author->id, '{house}' => (string) $this->publishingHouse->id];
        $uri = strtr($uri, $replacements);
        $payload = array_map(fn (array $ids): array => array_map(fn (int|string $id): int => (int) strtr((string) $id, $replacements), $ids), $payload);

        $response = $method === 'POST' ? $this->postJson($uri, $payload) : $this->get($uri);

        $response->assertOk();
        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    public function test_the_unknown_rows_count_the_same_unattached_products_after_attaching_many(): void
    {
        $unknownAuthorsBefore = $this->unknownRowCount('/api/v6/digital-authors');
        $unknownHousesBefore = $this->unknownRowCount('/api/v6/digital-publishing-houses');

        $this->cloneAndAttachDigitalProducts();
        AppCache::forgetAll();
        RequestMemo::flush();

        $authors = collect($this->getJson('/api/v6/digital-authors')->assertOk()->json('content.data'));
        $houses = collect($this->getJson('/api/v6/digital-publishing-houses')->assertOk()->json('content.data'));

        $this->assertSame($unknownAuthorsBefore, $this->unknownCountIn($authors));
        $this->assertSame($unknownHousesBefore, $this->unknownCountIn($houses));
        $this->assertSame(self::CLONED_PRODUCTS, $this->productCountOf($authors, $this->author->id));
        $this->assertSame(self::CLONED_PRODUCTS, $this->productCountOf($houses, $this->publishingHouse->id));
        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    public function test_the_attached_product_id_query_selects_the_same_ids_as_the_list(): void
    {
        $this->attachProducts(productIds: [$this->sourceProduct->id]);

        foreach ([app(AuthorService::class), app(PublishingHouseService::class)] as $service) {
            $ownerIds = [$service instanceof AuthorService ? $this->author->id : $this->publishingHouse->id];

            $this->assertEqualsCanonicalizing(
                $service->getAttachedProductIds(),
                $service->getAttachedProductIdQuery()->pluck('product_id')->map(intval(...))->unique()->values()->all(),
            );
            $this->assertSame([$this->sourceProduct->id], $service->getAttachedProductIdQuery(ownerIds: $ownerIds)->pluck('product_id')->map(intval(...))->all());
        }
    }

    public function test_storefront_filters_return_the_same_products_from_an_id_list_or_a_subquery(): void
    {
        $this->attachProducts(productIds: [$this->sourceProduct->id]);

        $authorService = app(AuthorService::class);
        $publishingHouseService = app(PublishingHouseService::class);
        $productService = app(ProductRetailService::class);

        $filterSets = [
            'without author' => [ProductRetailService::FILTER_AUTHOR_ID => 0],
            'author or none' => [ProductRetailService::FILTER_AUTHOR_IDS => [0, $this->author->id]],
            'author only' => [ProductRetailService::FILTER_AUTHOR_IDS => [$this->author->id]],
            'without house' => [ProductRetailService::FILTER_PUBLISHING_HOUSE_ID => 0],
            'house or none' => [ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS => [0, $this->publishingHouse->id]],
            'house only' => [ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS => [$this->publishingHouse->id]],
        ];

        foreach ($filterSets as $name => $filters) {
            $authorOwnerIds = array_values(array_filter((array) ($filters[ProductRetailService::FILTER_AUTHOR_IDS] ?? [])));
            $houseOwnerIds = array_values(array_filter((array) ($filters[ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS] ?? [])));

            $listFilters = $filters + [
                ProductRetailService::FILTER_ATTACHED_AUTHOR_PRODUCT_IDS => $authorService->getAttachedProductIds(),
                ProductRetailService::FILTER_SELECTED_AUTHOR_PRODUCT_IDS => $authorService->getAttachedProductIds(ownerIds: $authorOwnerIds),
                ProductRetailService::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIds(),
                ProductRetailService::FILTER_SELECTED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIds(ownerIds: $houseOwnerIds),
            ];
            $queryFilters = $filters + [
                ProductRetailService::FILTER_ATTACHED_AUTHOR_PRODUCT_IDS => $authorService->getAttachedProductIdQuery(),
                ProductRetailService::FILTER_SELECTED_AUTHOR_PRODUCT_IDS => $authorService->getAttachedProductIdQuery(ownerIds: $authorOwnerIds),
                ProductRetailService::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIdQuery(),
                ProductRetailService::FILTER_SELECTED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIdQuery(ownerIds: $houseOwnerIds),
            ];

            $fromList = $productService->getStorefrontList(filters: $listFilters, dataLimit: 1000);
            $fromQuery = $productService->getStorefrontList(filters: $queryFilters, dataLimit: 1000);

            $this->assertSame($fromList->total(), $fromQuery->total(), $name);
            $this->assertSame(collect($fromList->items())->pluck('id')->all(), collect($fromQuery->items())->pluck('id')->all(), $name);

            if (str_ends_with($name, 'only')) {
                $this->assertSame([$this->sourceProduct->id], collect($fromQuery->items())->pluck('id')->all(), $name);
            }

            if (str_starts_with($name, 'without')) {
                $this->assertNotContains($this->sourceProduct->id, collect($fromQuery->items())->pluck('id')->all(), $name);
            }
        }
    }

    public function test_the_shop_products_unknown_publisher_returns_digital_products_without_a_publishing_house(): void
    {
        $this->attachProducts(productIds: [$this->sourceProduct->id]);
        $unattachedProduct = $this->sourceProduct->replicate();
        $unattachedProduct->forceFill(['slug' => 'unattached-digital-'.uniqid(), 'code' => 'UD'.random_int(100000, 999999)])->save();

        $publishingHouseService = app(PublishingHouseService::class);
        $shopProductIds = fn (array $publishingHouseIds): array => collect(app(ProductRetailService::class)->getSectionList(
            section: ProductRetailService::SECTION_SHOP,
            filters: [
                ProductRetailService::FILTER_ADDED_BY => ProductRetailService::ADDED_BY_ADMIN,
                ProductRetailService::FILTER_PUBLISHING_HOUSE_IDS => $publishingHouseIds,
                ProductRetailService::FILTER_SELECTED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIdQuery(ownerIds: $publishingHouseIds),
                ProductRetailService::FILTER_ATTACHED_PUBLISHER_PRODUCT_IDS => $publishingHouseService->getAttachedProductIdQuery(),
            ],
            dataLimit: 1000,
        )->items())->pluck('id')->map(intval(...))->all();

        $unknownIds = $shopProductIds([0]);
        $houseOrUnknownIds = $shopProductIds([0, $this->publishingHouse->id]);

        $this->assertContains($unattachedProduct->id, $unknownIds);
        $this->assertNotContains($this->sourceProduct->id, $unknownIds);
        $this->assertContains($unattachedProduct->id, $houseOrUnknownIds);
        $this->assertContains($this->sourceProduct->id, $houseOrUnknownIds);
    }

    private function unknownRowCount(string $uri): int
    {
        AppCache::forgetAll();
        RequestMemo::flush();

        return $this->unknownCountIn(collect($this->getJson($uri)->assertOk()->json('content.data')));
    }

    private function unknownCountIn(mixed $rows): int
    {
        return $this->productCountOf($rows, AuthorService::UNKNOWN_ID);
    }

    private function productCountOf(mixed $rows, int $id): int
    {
        $row = $rows->firstWhere('id', $id);

        return (int) ($row['digital_product_author_count'] ?? $row['publishing_house_products_count'] ?? 0);
    }

    private function cloneAndAttachDigitalProducts(): void
    {
        $columns = array_values(array_diff(DB::getSchemaBuilder()->getColumnListing('products'), ['id', 'name', 'slug']));
        $columnList = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sourceColumns = implode(', ', array_map(static fn (string $column): string => 'p.`'.$column.'`', $columns));

        DB::statement('SET SESSION cte_max_recursion_depth = '.(self::CLONED_PRODUCTS + 1));
        DB::insert(
            'INSERT INTO products (`name`, `slug`, '.$columnList.')
             WITH RECURSIVE sequence (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM sequence WHERE n < ?)
             SELECT CONCAT("Attached digital clone ", sequence.n), CONCAT(?, sequence.n), '.$sourceColumns.'
             FROM sequence CROSS JOIN products p WHERE p.id = ?',
            [self::CLONED_PRODUCTS, self::CLONE_SLUG_PREFIX, $this->sourceProduct->id],
        );

        foreach (['digital_product_authors' => ['author_id', $this->author->id], 'digital_product_publishing_houses' => ['publishing_house_id', $this->publishingHouse->id]] as $table => [$ownerColumn, $ownerId]) {
            DB::insert(
                'INSERT INTO '.$table.' (`'.$ownerColumn.'`, `product_id`, `created_at`, `updated_at`)
                 SELECT ?, id, NOW(), NOW() FROM products WHERE slug LIKE ?',
                [$ownerId, self::CLONE_SLUG_PREFIX.'%'],
            );
        }

        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            $this->largestBindingCount = max($this->largestBindingCount, count($bindings));
        });
    }

    private function attachProducts(array $productIds): void
    {
        foreach ($productIds as $productId) {
            DB::table('digital_product_authors')->insert(['author_id' => $this->author->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('digital_product_publishing_houses')->insert(['publishing_house_id' => $this->publishingHouse->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
        }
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
