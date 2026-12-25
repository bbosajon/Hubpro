<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Shop;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Deal\FlashDealService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class StorefrontListFragmentCacheHeaderTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const AJAX_HEADERS = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_default_theme_product_list_fragment_is_never_stored_while_its_page_is(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $this->assertFragmentIsNotStored(response: $this->ajax(url: route('products', ['sort_by' => 'latest', 'page' => 1])));
        $this->assertPageIsStorable(response: $this->withSession(['local' => 'en'])->get(route('products', ['sort_by' => 'latest', 'page' => 1])));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_product_list_fragment_is_never_stored_while_its_page_is(): void
    {
        $this->bootTheme(theme: self::ASTER_THEME);

        $this->assertFragmentIsNotStored(response: $this->ajax(url: route('products', ['sort_by' => 'latest', 'page' => 1])));
        $this->assertPageIsStorable(response: $this->withSession(['local' => 'en'])->get(route('products', ['sort_by' => 'latest', 'page' => 1])));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_named_list_pages_send_unstored_fragments(): void
    {
        $this->bootTheme(theme: self::ASTER_THEME);

        foreach (['latest-products', 'featured-products', 'best-selling-products', 'top-rated-products', 'discounted-products'] as $routeName) {
            $this->assertFragmentIsNotStored(response: $this->ajax(url: route($routeName, ['page' => 1])));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_rejected_price_range_answer_is_never_stored(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $response = $this->ajax(url: route('products', ['min_price' => 100, 'max_price' => 10]));

        $this->assertSame(0, $response->json('success'));
        $this->assertFragmentIsNotStored(response: $response);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_vendor_shop_product_fragment_is_never_stored_while_its_page_is(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $shop = $this->requireFixture(
            Shop::query()->where('author_type', 'admin')->whereNotNull('slug')->first()
                ?? Shop::query()->whereNotNull('slug')->orderBy('id')->first(),
            'a shop with a slug',
        );

        $this->assertFragmentIsNotStored(response: $this->ajax(url: route('vendor-shop', ['slug' => $shop->slug, 'page' => 1])));
        $this->assertPageIsStorable(response: $this->withSession(['local' => 'en'])->get(route('vendor-shop', ['slug' => $shop->slug])));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_flash_deal_product_fragment_is_never_stored(): void
    {
        $this->bootTheme(theme: self::ASTER_THEME);

        $deal = $this->requireFixture(
            app(FlashDealService::class)->getCachedRunningDeals(relations: ['seo'], withCount: ['products'], locale: getDefaultLanguage())->first(),
            'a running flash deal',
        );

        $this->assertFragmentIsNotStored(response: $this->ajax(url: route('flash-deals', ['id' => $deal->id, 'page' => 1])));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_customer_inbox_thread_fragment_is_never_stored(): void
    {
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $customer = $this->requireFixture(User::query()->where('is_active', 1)->where('id', '>', 0)->orderBy('id')->first(), 'an active customer');

        $response = $this->actingAs($customer, 'customer')->ajax(url: route('chat', ['type' => 'vendor', 'page' => 2]));

        $this->assertFragmentIsNotStored(response: $response);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_wholesale_product_list_fragment_is_never_stored_while_its_page_is(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $this->bootTheme(theme: self::DEFAULT_THEME);

        $this->assertFragmentIsNotStored(response: $this->ajax(url: route('wholesale.products.list', ['page' => 1])));
        $this->assertPageIsStorable(response: $this->withSession(['local' => 'en'])->get(route('wholesale.products.list', ['page' => 1])));
    }

    private function ajax(string $url): TestResponse
    {
        return $this->withSession(['local' => 'en'])->get($url, self::AJAX_HEADERS)->assertOk();
    }

    private function assertFragmentIsNotStored(TestResponse $response): void
    {
        $response->assertOk();

        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    private function assertPageIsStorable(TestResponse $response): void
    {
        $response->assertOk();

        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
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
}
