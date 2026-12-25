<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;
use Modules\Wholesale\app\Models\ProductWholesale;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class OfferPageSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const MATCHING_NAME = 'Zephyrquill offer search match';

    private const OTHER_NAME = 'Quorbant offer search other';

    private const SEARCH_TERM = 'Zephyrquill';

    private array $claimedIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        config(['search.driver' => 'like']);
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
        AppCache::forgetGroup(CacheGroup::PRODUCTS, CacheGroup::SHOPS, ...CacheGroup::CATALOG_GROUPS);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_offer_page_search_filters_its_own_offer_products(): void
    {
        $matching = $this->markOffer(name: self::MATCHING_NAME, columns: ['discount_percentage' => 30, 'previous_min_price' => 500, 'previous_max_price' => 900, 'price_dropped_at' => now()->subDay()]);
        $other = $this->markOffer(name: self::OTHER_NAME, columns: ['discount_percentage' => 30, 'previous_min_price' => 500, 'previous_max_price' => 900, 'price_dropped_at' => now()->subDay()]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('wholesale.offers.index', ['name' => self::SEARCH_TERM]))
            ->assertOk();

        $this->assertSame(self::SEARCH_TERM, $response->viewData('searchKeyword'));
        $this->assertSame([$matching], $this->ids($response->viewData('discountedProducts')));
        $this->assertSame([$matching], $this->ids($response->viewData('priceDroppedProducts')->getCollection()));
        $this->assertNotContains($other, $this->ids($response->viewData('moqReducedProducts')));
        $this->assertTrue($response->viewData('discountedWholesalers')->isEmpty());
        $this->assertFalse($response->viewData('isSearchResultEmpty'));
        $this->assertStringContainsString('name='.self::SEARCH_TERM, $response->viewData('priceDroppedMoreUrl'));
    }

    public function test_the_offer_page_without_a_search_lists_every_offer_product(): void
    {
        $matching = $this->markOffer(name: self::MATCHING_NAME, columns: ['discount_percentage' => 99]);
        $other = $this->markOffer(name: self::OTHER_NAME, columns: ['discount_percentage' => 98]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('wholesale.offers.index'))
            ->assertOk();

        $this->assertNull($response->viewData('searchKeyword'));
        $this->assertContains($matching, $this->ids($response->viewData('discountedProducts')));
        $this->assertContains($other, $this->ids($response->viewData('discountedProducts')));
    }

    public function test_the_offer_page_reports_an_empty_search(): void
    {
        $response = $this->withSession(['local' => 'en'])
            ->get(route('wholesale.offers.index', ['name' => 'Nothingmatchesthisofferterm']))
            ->assertOk();

        $this->assertTrue($response->viewData('isSearchResultEmpty'));
    }

    public function test_the_price_drop_load_more_keeps_the_search(): void
    {
        $matching = $this->markOffer(name: self::MATCHING_NAME, columns: ['previous_min_price' => 500, 'previous_max_price' => 900, 'price_dropped_at' => now()->subDay()]);
        $other = $this->markOffer(name: self::OTHER_NAME, columns: ['previous_min_price' => 500, 'previous_max_price' => 900, 'price_dropped_at' => now()->subDay()]);

        $content = $this->withSession(['local' => 'en'])
            ->getJson(route('wholesale.offers.price-drop-items', ['name' => self::SEARCH_TERM, 'page' => 1]))
            ->assertOk()
            ->json('content');

        $this->assertStringContainsString(Product::query()->whereKey($matching)->value('slug'), $content);
        $this->assertStringNotContainsString(Product::query()->whereKey($other)->value('slug'), $content);
    }

    private function markOffer(string $name, array $columns): int
    {
        $product = $this->requireFixture(
            Product::query()
                ->active()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->whereHas('wholesaleDetail')
                ->whereNotIn('id', $this->claimedIds)
                ->first(),
            'an active wholesale product',
        );

        $this->claimedIds[] = (int) $product->id;

        Product::query()->whereKey($product->id)->update(['name' => $name]);
        $product->translations()->where('key', 'name')->update(['value' => $name]);

        ProductWholesale::query()->where('product_id', $product->id)->update([
            'discount_percentage' => 0,
            'previous_min_price' => null,
            'previous_max_price' => null,
            'price_dropped_at' => null,
            'previous_minimum_order_qty' => null,
            'moq_reduced_at' => null,
            ...$columns,
        ]);

        return (int) $product->id;
    }

    private function ids(Collection $products): array
    {
        return $products->map(fn ($product): int => (int) $product->id)->values()->all();
    }
}
