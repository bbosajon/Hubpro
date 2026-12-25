<?php

namespace Tests\Feature\Wholesale;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Requests\Customer\Wishlist\ListRequest;
use App\Models\User;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Modules\Wholesale\app\Http\Controllers\Web\WishlistController;
use Modules\Wholesale\app\View\Composers\Web\HeaderComposer;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class BrandVisibilitySettingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
        $this->pinBusinessSetting(type: 'wholesale_feature_status', value: 1);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_wholesale_brand_page_redirects_when_wholesale_brands_are_hidden_and_retail_brands_are_shown(): void
    {
        $this->pinBrandSettings(isWholesaleShown: false, isRetailShown: true);

        $this->withSession(['local' => 'en'])
            ->get(route('wholesale.products.brands'))
            ->assertRedirect(route('wholesale.products.index'));
    }

    public function test_the_wholesale_brand_page_opens_when_wholesale_brands_are_shown_and_retail_brands_are_hidden(): void
    {
        $this->pinBrandSettings(isWholesaleShown: true, isRetailShown: false);

        $this->withSession(['local' => 'en'])
            ->get(route('wholesale.products.brands'))
            ->assertOk();
    }

    public function test_the_wholesale_header_lists_no_brands_when_wholesale_brands_are_hidden(): void
    {
        $this->pinBrandSettings(isWholesaleShown: false, isRetailShown: true);

        $header = $this->buildHeader();

        $this->assertFalse($header['hasHeaderWholesaleBrands']);
        $this->assertCount(0, $header['headerWholesaleBrands']);
    }

    public function test_the_wholesale_wishlist_follows_the_wholesale_brand_setting(): void
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->first();

        if ($customer === null) {
            $this->markTestSkipped('No active customer in the test database.');
        }

        $this->pinBrandSettings(isWholesaleShown: false, isRetailShown: true);

        $this->actingAs($customer, 'customer');

        $view = $this->app->make(WishlistController::class)->index(ListRequest::create('/', 'GET'));

        $this->assertFalse($view->getData()['brand_setting']);
    }

    private function pinBrandSettings(bool $isWholesaleShown, bool $isRetailShown): void
    {
        $this->pinBusinessSettings(settings: [
            'wholesale_show_brand' => $isWholesaleShown ? 1 : 0,
            'product_brand' => $isRetailShown ? 1 : 0,
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function buildHeader(): array
    {
        $this->app->forgetInstance(HeaderComposer::class);
        $composer = $this->app->make(HeaderComposer::class);

        return (new ReflectionMethod($composer, 'build'))->invoke($composer);
    }
}
