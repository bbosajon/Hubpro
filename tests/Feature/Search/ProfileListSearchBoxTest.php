<?php

namespace Tests\Feature\Search;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class ProfileListSearchBoxTest extends TestCase
{
    use InteractsWithApiTestEnvironment;
    use PinsActiveLanguages;

    private const ARABIC_NAME = 'مصباحزمرديقديم';

    private string $suffix;

    private User $customer;

    private int $productId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
        DB::beginTransaction();

        config(['search.driver' => 'like']);
        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->activateLanguages(codes: ['ar']);

        $this->suffix = uniqid();
        $this->customer = $this->insertCustomer();
        $this->productId = $this->insertProduct();
        $this->insertListRows();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme aster' => ['theme_aster']];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('themes')]
    public function test_the_restock_page_shows_a_search_box_that_keeps_and_applies_the_keyword(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $listed = $this->getPage(route: 'user-restock-requests', query: []);
        $matched = $this->getPage(route: 'user-restock-requests', query: ['searchValue' => self::ARABIC_NAME]);
        $missed = $this->getPage(route: 'user-restock-requests', query: ['searchValue' => 'zzqnomatch']);

        $this->assertSearchBox(response: $listed, inputName: 'searchValue', value: '');
        $this->assertSearchBox(response: $matched, inputName: 'searchValue', value: self::ARABIC_NAME);
        $this->assertStringContainsString($this->productThumbnailMarker(), $matched->getContent());
        $this->assertSearchBox(response: $missed, inputName: 'searchValue', value: 'zzqnomatch');
        $missed->assertSee(translate('Clear search'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('themes')]
    public function test_the_wishlist_page_shows_a_search_box_that_keeps_and_applies_the_keyword(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $matched = $this->getPage(route: 'wishlists.index', query: ['search' => self::ARABIC_NAME]);
        $missed = $this->getPage(route: 'wishlists.index', query: ['search' => 'zzqnomatch']);

        $this->assertSearchBox(response: $matched, inputName: 'search', value: self::ARABIC_NAME);
        $this->assertStringContainsString($this->productSlug(), $matched->getContent());
        $this->assertSearchBox(response: $missed, inputName: 'search', value: 'zzqnomatch');
        $this->assertStringNotContainsString($this->productSlug(), $missed->getContent());
        $missed->assertSee(translate('Clear search'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_removing_a_wishlist_item_rerenders_the_searched_list(): void
    {
        $this->bootTheme(theme: 'theme_aster');
        $otherProductId = $this->insertProduct();
        DB::table('wishlists')->insert(['customer_id' => $this->customer->id, 'product_id' => $otherProductId, 'created_at' => now(), 'updated_at' => now()]);

        $html = $this->actingAs($this->customer, 'customer')
            ->withSession(['local' => 'en'])
            ->deleteJson(route('wishlists.destroy', ['productId' => $otherProductId]), ['search' => 'zzqnomatch'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->json('wishlist');

        $this->assertStringNotContainsString($this->productSlug(), $html);
        $this->assertStringContainsString(translate('Clear search'), $html);
    }

    private function getPage(string $route, array $query): TestResponse
    {
        return $this->actingAs($this->customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route($route, $query))
            ->assertOk();
    }

    private function assertSearchBox(TestResponse $response, string $inputName, string $value): void
    {
        $this->assertMatchesRegularExpression(
            '/<form[^>]*role="search"[^>]*>.*?name="'.$inputName.'" value="'.preg_quote(e($value), '/').'"/s',
            (string) $response->getContent(),
        );
    }

    private function productSlug(): string
    {
        return 'profile-search-product-'.$this->suffix;
    }

    private function productThumbnailMarker(): string
    {
        return 'Profile search product '.$this->suffix;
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

    private function insertCustomer(): User
    {
        $customerId = DB::table('users')->insertGetId([
            'f_name' => 'Profile',
            'l_name' => 'Searcher',
            'email' => 'profile-search-'.$this->suffix.'@example.test',
            'phone' => '019'.substr((string) hexdec(substr($this->suffix, -7)), 0, 8),
            'password' => bcrypt('secret-password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($customerId);
    }

    private function insertProduct(): int
    {
        $isFirstProduct = ! isset($this->productId);
        $slug = $isFirstProduct ? $this->productSlug() : 'profile-search-other-'.uniqid();

        $productId = (int) DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => $isFirstProduct ? $this->productThumbnailMarker() : 'Profile search other '.uniqid(),
            'slug' => $slug,
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 0,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($isFirstProduct) {
            DB::table('translations')->insert([
                'translationable_type' => Product::class,
                'translationable_id' => $productId,
                'locale' => 'ar',
                'key' => 'name',
                'value' => self::ARABIC_NAME,
            ]);
        }

        return $productId;
    }

    private function insertListRows(): void
    {
        DB::table('wishlists')->insert([
            'customer_id' => $this->customer->id,
            'product_id' => $this->productId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $restockProductId = DB::table('restock_products')->insertGetId([
            'product_id' => $this->productId,
            'business_module' => BusinessModule::RETAIL,
            'variant' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('restock_product_customers')->insert([
            'restock_product_id' => $restockProductId,
            'customer_id' => $this->customer->id,
            'variant' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
