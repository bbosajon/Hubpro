<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\StorefrontFilterOption;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Services\New\ProductService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class AsterDigitalFilterCheckedTest extends TestCase
{
    use DatabaseTransactions;

    private const AJAX_HEADERS = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private int $authorId;

    private int $otherAuthorId;

    private int $publishingHouseId;

    private int $otherPublishingHouseId;

    /**
     * @var array<string, string>
     */
    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['digital_product' => 1, 'business_mode' => 'multi'] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }

        forgetWebConfig();
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $this->authorId = $this->insertNamedRow(table: 'authors', name: 'Checked author');
        $this->otherAuthorId = $this->insertNamedRow(table: 'authors', name: 'Unchecked author');
        $this->publishingHouseId = $this->insertNamedRow(table: 'publishing_houses', name: 'Checked house');
        $this->otherPublishingHouseId = $this->insertNamedRow(table: 'publishing_houses', name: 'Unchecked house');

        foreach ([[$this->authorId, $this->publishingHouseId], [$this->otherAuthorId, $this->otherPublishingHouseId]] as [$authorId, $publishingHouseId]) {
            $productId = $this->insertDigitalProduct();
            DB::table('digital_product_authors')->insert(['author_id' => $authorId, 'product_id' => $productId]);
            DB::table('digital_product_publishing_houses')->insert(['publishing_house_id' => $publishingHouseId, 'product_id' => $productId]);
        }
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_list_page_checks_the_selected_author_and_publishing_house(): void
    {
        $this->bootAsterTheme();

        $html = $this->withSession(['local' => 'en'])
            ->get(route('products', ['author_ids' => [$this->authorId], 'publishing_house_ids' => [$this->publishingHouseId]]))
            ->assertOk()
            ->getContent();

        $this->assertTrue($this->isCheckboxChecked(html: $html, name: 'author_ids[]', id: $this->authorId));
        $this->assertFalse($this->isCheckboxChecked(html: $html, name: 'author_ids[]', id: $this->otherAuthorId));
        $this->assertTrue($this->isCheckboxChecked(html: $html, name: 'publishing_house_ids[]', id: $this->publishingHouseId));
        $this->assertFalse($this->isCheckboxChecked(html: $html, name: 'publishing_house_ids[]', id: $this->otherPublishingHouseId));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_lazily_loaded_items_check_the_selected_author_and_publishing_house(): void
    {
        $this->bootAsterTheme();

        foreach ([
            StorefrontFilterOption::AUTHORS => ['author_ids', $this->authorId, $this->otherAuthorId],
            StorefrontFilterOption::PUBLISHING_HOUSES => ['publishing_house_ids', $this->publishingHouseId, $this->otherPublishingHouseId],
        ] as $type => [$inputName, $selectedId, $otherId]) {
            $html = (string) $this->withSession(['local' => 'en'])
                ->getJson(route('products.filter-options', ['type' => $type, $inputName => [$selectedId]]), self::AJAX_HEADERS)
                ->assertOk()
                ->json('html');

            $this->assertTrue($this->isCheckboxChecked(html: $html, name: $inputName.'[]', id: $selectedId), $type);
            $this->assertFalse($this->isCheckboxChecked(html: $html, name: $inputName.'[]', id: $otherId), $type);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_unknown_author_and_publishing_house_stay_unchecked_until_selected(): void
    {
        $this->bootAsterTheme();
        $this->insertDigitalProduct();
        $inHouseShopSlug = DB::table('shops')->where('author_type', 'admin')->value('slug');

        if ($inHouseShopSlug === null) {
            $this->markTestSkipped('Test database has no in-house shop.');
        }

        foreach ([route('products'), route('vendor-shop', ['slug' => $inHouseShopSlug])] as $url) {
            $html = $this->withSession(['local' => 'en'])->get($url)->assertOk()->getContent();

            $this->assertFalse($this->isCheckboxChecked(html: $html, name: 'author_ids[]', id: 0), $url);
            $this->assertFalse($this->isCheckboxChecked(html: $html, name: 'publishing_house_ids[]', id: 0), $url);
        }

        $shopUrl = route('vendor-shop', ['slug' => $inHouseShopSlug]);

        foreach ([['author_id' => 0], ['author_ids' => [0]]] as $query) {
            $html = $this->withSession(['local' => 'en'])->get($shopUrl.'?'.http_build_query($query))->assertOk()->getContent();

            $this->assertTrue($this->isCheckboxChecked(html: $html, name: 'author_ids[]', id: 0), http_build_query($query));
            $this->assertFalse($this->isCheckboxChecked(html: $html, name: 'publishing_house_ids[]', id: 0), http_build_query($query));
        }
    }

    private function isCheckboxChecked(string $html, string $name, int $id): bool
    {
        $pattern = '/<input type="checkbox" name="'.preg_quote($name, '/').'" value="'.$id.'"[^>]*>/';

        $this->assertMatchesRegularExpression($pattern, $html, $name.' '.$id.' is not rendered');
        preg_match($pattern, $html, $match);

        return preg_match('/\schecked\b/', $match[0]) === 1;
    }

    private function insertNamedRow(string $table, string $name): int
    {
        return (int) DB::table($table)->insertGetId(['name' => $name.' '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function insertDigitalProduct(): int
    {
        return (int) DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductService::ADDED_BY_ADMIN,
            'user_id' => 1,
            'name' => 'Aster digital filter product '.uniqid(),
            'slug' => 'aster-digital-filter-product-'.uniqid(),
            'product_type' => 'digital',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function bootAsterTheme(): void
    {
        $themePath = base_path('resources/themes/theme_aster');

        config(['app.theme' => 'theme_aster']);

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
