<?php

namespace Tests\Feature\Deal;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\Deal\DealOfTheDayService;
use App\Services\New\ProductRetailService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Carbon\Carbon;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WebDealOfTheDayPriceTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PRODUCT_DISCOUNT_PERCENT = 20;

    private const CLEARANCE_PERCENT = 15;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
        DB::beginTransaction();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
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
    #[DataProvider('themes')]
    public function test_the_deal_card_ignores_an_ended_clearance_sale_like_the_product_page_and_cart(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $product = $this->dealProduct(clearanceEndsAt: Carbon::now()->subDays(2));

        $response = $this->get(route('home'))->assertOk();

        $response->assertSee($this->chargedPrice(product: $product), false);
        $response->assertDontSee(webCurrencyConverter(amount: $product->unit_price * (100 - self::CLEARANCE_PERCENT) / 100), false);
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_the_deal_card_shows_a_running_clearance_price_like_the_product_page_and_cart(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $product = $this->dealProduct(clearanceEndsAt: Carbon::now()->addDays(5));

        $this->get(route('home'))->assertOk()->assertSee($this->chargedPrice(product: $product), false);
    }

    private function chargedPrice(Product $product): string
    {
        $charged = Product::query()->with(ProductRetailService::activeClearanceSaleRelation())->findOrFail($product->id);

        return getProductPriceByType(product: $charged, type: 'discounted_unit_price', result: 'string');
    }

    private function dealProduct(Carbon $clearanceEndsAt): Product
    {
        $product = $this->requireFixture(
            Product::query()->where('status', 1)->where('request_status', 1)->where('product_type', 'physical')->where('unit_price', '>', 100)->orderBy('id')->first(),
            'active physical product',
        );
        $product->forceFill(['discount' => self::PRODUCT_DISCOUNT_PERCENT, 'discount_type' => 'percent'])->save();

        DB::table('stock_clearance_products')->where('product_id', $product->id)->delete();
        $isInHouse = $product->added_by === 'admin';
        $setupId = DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => $isInHouse ? 'admin' : 'vendor', 'user_id' => $isInHouse ? null : $product->user_id, 'is_active' => 1,
            'discount_type' => 'product_wise', 'discount_amount' => 0, 'offer_active_time' => 'always', 'show_in_homepage' => 0, 'show_in_shop' => 1,
            'duration_start_date' => Carbon::now()->subDays(10), 'duration_end_date' => $clearanceEndsAt,
        ]);
        DB::table('stock_clearance_products')->insert([
            'added_by' => $isInHouse ? 'admin' : 'vendor', 'product_id' => $product->id, 'setup_id' => $setupId,
            'user_id' => $isInHouse ? null : $product->user_id, 'is_active' => 1, 'discount_type' => 'percentage', 'discount_amount' => self::CLEARANCE_PERCENT,
        ]);

        DB::table('deal_of_the_days')->update(['status' => 0]);
        $service = app(DealOfTheDayService::class);
        $deal = $service->create(data: ['title' => ['Price deal'], 'lang' => ['en']], product: $product);
        $service->updateStatus(id: $deal->id, status: true);
        AppCache::forgetAll();

        return $product->refresh();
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
