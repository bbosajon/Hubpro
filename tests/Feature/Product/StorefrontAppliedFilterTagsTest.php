<?php

namespace Tests\Feature\Product;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StorefrontAppliedFilterTagsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ASTER_THEME = 'theme_aster';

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
    public function test_a_price_range_adds_a_removable_applied_filter_chip_on_aster(): void
    {
        $this->bootAsterTheme();

        $response = $this->withSession(['local' => 'en'])
            ->getJson(route('products', ['min_price' => 10, 'max_price' => 100]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();

        $tags = (string) $response->json('html_tags');

        $this->assertStringContainsString('remove_tags_price', $tags);
        $this->assertStringContainsString(translate('Price').': '.setCurrencySymbol(amount: 10, type: 'web').' - '.setCurrencySymbol(amount: 100, type: 'web'), $tags);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_full_default_price_range_adds_no_chip_on_aster(): void
    {
        $this->bootAsterTheme();

        $response = $this->getJson(
            route('products', ['min_price' => 0, 'max_price' => getProductMaxUnitPriceRange(type: 'web')]),
            ['X-Requested-With' => 'XMLHttpRequest'],
        )->assertOk();

        $this->assertStringNotContainsString('remove_tags_price', (string) $response->json('html_tags'));
    }

    public function test_the_aster_list_script_removes_the_price_chip_by_resetting_the_range(): void
    {
        $script = file_get_contents(resource_path('themes/theme_aster/public/assets/js/product-view.js'));

        $this->assertStringContainsString('.remove_tags_price', $script);
    }

    private function bootAsterTheme(): void
    {
        $themePath = base_path('resources/themes/'.self::ASTER_THEME);

        config(['app.theme' => self::ASTER_THEME]);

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
