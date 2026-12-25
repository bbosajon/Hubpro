<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Category;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Http\Controllers\Web\Products\ProductController;
use Modules\Wholesale\app\Services\CategoryService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class HomeCategorySectionsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const SECTIONS_PER_PAGE = 1;

    private const PAGE_GROUP_MARKER = 'data-home-category-sections-page="';

    private const SKELETON_MARKER = 'data-home-category-skeleton';

    private const FIXTURE_CATEGORY_COUNT = 3;

    private const FIXTURE_PHONE = '10000000419';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->pinBusinessSettings(settings: ['wholesale_feature_status' => 1, 'business_mode' => 'multi']);
        $this->createHomeCategoryFixtures();
        AppCache::forgetAll();
        RequestMemo::flush();
        config(['storefront.home_category_sections_per_page' => self::SECTIONS_PER_PAGE]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return [
            'default' => [self::DEFAULT_THEME],
            'theme aster' => [self::ASTER_THEME],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_home_renders_the_first_page_and_the_endpoint_returns_every_other_section_once_in_order(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $expectedUrls = $this->requireSectionUrls(minimum: self::SECTIONS_PER_PAGE + 1);

        $home = $this->get(route('wholesale.products.index'))->assertOk();
        $data = $this->viewData(response: $home);

        $this->assertSame(array_slice($expectedUrls, 0, self::SECTIONS_PER_PAGE), array_column($data['homeCategorySections'], 'view_all_url'));
        $this->assertSame(2, $data['homeCategorySectionsNextPage']);
        $this->assertSame($this->getExpectedRemainingPages(sectionCount: count($expectedUrls)), $data['homeCategorySectionsRemainingPages']);
        $this->assertStringContainsString('data-home-category-sections-url="'.route('wholesale.products.category-sections').'"', $home->getContent());
        $this->assertSame(count($expectedUrls) - self::SECTIONS_PER_PAGE, substr_count($home->getContent(), self::SKELETON_MARKER));

        $renderedUrls = array_column($data['homeCategorySections'], 'view_all_url');
        $page = 2;

        while ($page !== null) {
            $response = $this->getJson(route('wholesale.products.category-sections', ['page' => $page]))->assertOk();
            $html = (string) $response->json('html');
            $pageUrls = $this->getRenderedSectionUrls(html: $html, expectedUrls: $expectedUrls);

            $this->assertNotSame([], $pageUrls, 'Page '.$page.' rendered no section.');
            $this->assertStringNotContainsString(self::SKELETON_MARKER, $html);
            $this->assertStringContainsString('wholesale-category-section', $html);

            $renderedUrls = [...$renderedUrls, ...$pageUrls];
            $page = $response->json('next_page');
        }

        $this->assertSame($expectedUrls, $renderedUrls);
    }

    #[RunInSeparateProcess]
    public function test_home_reserves_nothing_when_every_section_fits_on_the_first_page(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);
        $expectedUrls = $this->requireSectionUrls(minimum: 1);
        config(['storefront.home_category_sections_per_page' => count($expectedUrls)]);

        $home = $this->get(route('wholesale.products.index'))->assertOk();
        $data = $this->viewData(response: $home);

        $this->assertSame($expectedUrls, array_column($data['homeCategorySections'], 'view_all_url'));
        $this->assertNull($data['homeCategorySectionsNextPage']);
        $this->assertSame([], $data['homeCategorySectionsRemainingPages']);
        $this->assertStringNotContainsString('data-home-category-sections-url', $home->getContent());
        $this->assertStringNotContainsString(self::PAGE_GROUP_MARKER, $home->getContent());
    }

    #[RunInSeparateProcess]
    public function test_a_page_past_the_last_section_returns_no_html_and_no_next_page(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);
        $expectedUrls = $this->requireSectionUrls(minimum: 1);

        foreach ([count($expectedUrls) + 1, 10000] as $page) {
            $this->getJson(route('wholesale.products.category-sections', ['page' => $page]))
                ->assertOk()
                ->assertExactJson(['html' => '', 'next_page' => null]);
        }
    }

    public static function invalidPages(): array
    {
        return [
            'zero' => [['page' => 0], 'The selected page is not valid'],
            'text' => [['page' => 'abc'], 'The selected page is not valid'],
            'first page' => [['page' => 1], 'The selected page is not valid'],
            'above the limit' => [['page' => 10001], 'The selected page is not valid'],
            'missing' => [[], 'Please select a page'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('invalidPages')]
    public function test_an_invalid_page_is_rejected(array $query, string $message): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $this->getJson(route('wholesale.products.category-sections', $query))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.error_code', 'page')
            ->assertJsonPath('errors.0.message', translate($message));
    }

    private function createHomeCategoryFixtures(): void
    {
        $user = User::create([
            'name' => 'Wholesale Home Sections Seller',
            'email' => 'wholesale-home-sections@example.test',
            'phone' => self::FIXTURE_PHONE,
            'password' => bcrypt('password'),
            'user_type' => 'seller',
        ]);
        $seller = Seller::create([
            'id' => $user->id,
            'email' => 'wholesale-home-sections@example.test',
            'f_name' => 'Wholesale',
            'l_name' => 'Sections',
            'phone' => self::FIXTURE_PHONE,
            'password' => bcrypt('password'),
            'status' => 'approved',
        ]);
        Shop::create([
            'seller_id' => $seller->id,
            'name' => 'Wholesale Home Sections Shop',
            'address' => 'Wholesale Home Sections Address',
            'contact' => self::FIXTURE_PHONE,
            'banner' => 'banner.png',
            'image' => 'shop.png',
        ]);

        for ($index = 1; $index <= self::FIXTURE_CATEGORY_COUNT; $index++) {
            $category = Category::create([
                'name' => 'Wholesale Home Section '.$index,
                'slug' => 'wholesale-home-section-'.$index.'-'.uniqid(),
                'parent_id' => 0,
                'position' => CategoryService::POSITION_CATEGORY,
                'home_status' => 1,
                'status' => 1,
                'business_module' => BusinessModule::WHOLESALE,
            ]);
            $this->createWholesaleProduct(name: 'Wholesale Home Section Product '.$index, sellerId: $seller->id, categoryId: $category->id);
        }
    }

    private function createWholesaleProduct(string $name, int $sellerId, int $categoryId): void
    {
        $product = Product::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $sellerId,
            'category_id' => $categoryId,
            'category_ids' => json_encode([['id' => (string) $categoryId, 'position' => 1]]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'current_stock' => 500,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
            'business_module' => BusinessModule::WHOLESALE,
            'product_type' => 'physical',
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
        ]);

        $product->wholesaleDetail()->create([
            'variation_based_price' => false,
            'quantity_based_price' => true,
            'variation_type' => null,
            'price_setup' => [
                'rows' => [[
                    'variation_value' => null,
                    'unit_price' => null,
                    'discount' => null,
                    'tiers' => [['min_qty' => '1', 'max_qty' => '', 'unit_price' => 100, 'discount' => 0]],
                ]],
            ],
        ]);
    }

    /** @return array<int, string> */
    private function requireSectionUrls(int $minimum): array
    {
        $homeCategories = $this->app->make(CategoryService::class)->getCachedHomeList()
            ->where('position', CategoryService::POSITION_CATEGORY)
            ->values();
        $productsByCategory = $this->app->make(ProductWholesaleService::class)->getCachedActiveListGroupedByCategory(
            categoryIds: $homeCategories->pluck('id')->all(),
            limitPerCategory: ProductController::HOME_CATEGORY_PRODUCT_LIMIT,
        );
        $urls = $homeCategories
            ->filter(fn (Model $category): bool => $productsByCategory->has($category->id))
            ->map(fn (Model $category): string => route('wholesale.products.category-products', ['slug' => $category->slug]))
            ->values()
            ->all();

        AppCache::forgetAll();
        RequestMemo::flush();

        if (count($urls) < $minimum) {
            $this->markTestSkipped('The test database has fewer than '.$minimum.' wholesale home categories with active products.');
        }

        return $urls;
    }

    /** @return array<int, string> */
    private function getRenderedSectionUrls(string $html, array $expectedUrls): array
    {
        $positions = [];

        foreach ($expectedUrls as $url) {
            $position = strpos($html, 'href="'.e($url).'"');

            if ($position !== false) {
                $positions[$url] = $position;
            }
        }

        asort($positions);

        return array_keys($positions);
    }

    /** @return array<int, int> */
    private function getExpectedRemainingPages(int $sectionCount): array
    {
        $pages = [];

        for ($page = 2; ($page - 1) * self::SECTIONS_PER_PAGE < $sectionCount; $page++) {
            $pages[$page] = min(self::SECTIONS_PER_PAGE, $sectionCount - ($page - 1) * self::SECTIONS_PER_PAGE);
        }

        return $pages;
    }

    /** @return array<string, mixed> */
    private function viewData(TestResponse $response): array
    {
        return $response->original->getData();
    }

    private function bootTheme(string $theme): void
    {
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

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
}
