<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\DealType;
use App\Http\Controllers\Web\v6\HomeController;
use App\Models\FlashDeal;
use App\Models\FlashDealProduct;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

#[Group('serial')]
class HomeFlashDealProductsTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const THEME = 'default';

    private const FLASH_DEAL_LIMIT = 10;

    private const ATTACHED_PRODUCTS = 11;

    private const SORT_SETTINGS = [
        ['custom_sorting_status' => 0],
        ['custom_sorting_status' => 1, 'sort_by' => 'first_created'],
        ['custom_sorting_status' => 1, 'sort_by' => 'latest_created'],
        ['custom_sorting_status' => 1, 'sort_by' => 'a_to_z'],
        ['custom_sorting_status' => 1, 'sort_by' => 'z_to_a'],
    ];

    private ProductRetailService $productService;

    private FlashDeal $deal;

    private array $attachedProductIds = [];

    private int $unattachedProductId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootDefaultTheme();

        DB::table('flash_deals')->where('deal_type', DealType::FLASH)->update(['status' => 0]);
        $this->pinBusinessSetting(type: FlashDealService::PRIORITY_TYPE, value: self::SORT_SETTINGS[0]);

        $this->deal = FlashDeal::query()->create([
            'title' => 'Home flash deal '.uniqid(),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'status' => 1,
            'featured' => 0,
            'deal_type' => DealType::FLASH,
            'slug' => 'home-flash-deal-'.uniqid(),
        ]);

        foreach (range(1, self::ATTACHED_PRODUCTS) as $position) {
            $productId = $this->insertProduct(label: chr(ord('a') + $position));
            $this->attachedProductIds[] = $productId;
            $this->attachProduct(productId: $productId);
        }

        $this->unattachedProductId = $this->insertProduct(label: 'z-unattached');

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->productService = app(ProductRetailService::class);
    }

    public function test_the_cached_flash_deal_page_holds_the_same_products_in_the_same_order_as_the_uncached_list(): void
    {
        foreach (self::SORT_SETTINGS as $sortSetting) {
            $this->pinBusinessSetting(type: FlashDealService::PRIORITY_TYPE, value: $sortSetting);

            $expected = $this->getUncachedPageIds();
            $cached = $this->productService->hydrateProducts(
                ids: $this->productService->getCachedFlashDealPageIds(dealId: (int) $this->deal->id, limit: self::FLASH_DEAL_LIMIT, sortBy: FlashDealService::PRIORITY_TYPE),
                relations: ['seller.shop', ...ProductRetailService::activeClearanceSaleRelation()],
                withReviewRows: false,
            );

            $this->assertCount(self::FLASH_DEAL_LIMIT, $expected);
            $this->assertSame($expected, $cached->pluck('id')->map(intval(...))->all(), json_encode($sortSetting));
            $this->assertSame($expected, $this->getHomeFlashDealIds(), 'home page with '.json_encode($sortSetting));
        }
    }

    public function test_a_flash_deal_membership_change_shows_on_the_next_home_read(): void
    {
        $newestAttachedIds = array_slice(array_reverse($this->attachedProductIds), 0, self::FLASH_DEAL_LIMIT);
        $secondOldestAttachedId = $this->attachedProductIds[1];

        $this->assertSame($newestAttachedIds, $this->getHomeFlashDealIds());

        $this->attachProduct(productId: $this->unattachedProductId);

        $homeIds = $this->getHomeFlashDealIds();
        $this->assertSame($this->getUncachedPageIds(), $homeIds);
        $this->assertSame($this->unattachedProductId, $homeIds[0]);
        $this->assertNotContains($secondOldestAttachedId, $homeIds);

        $removedId = $newestAttachedIds[0];
        FlashDealProduct::query()->where('flash_deal_id', $this->deal->id)->where('product_id', $removedId)->first()->delete();

        $homeIds = $this->getHomeFlashDealIds();
        $this->assertNotContains($removedId, $homeIds);
        $this->assertContains($secondOldestAttachedId, $homeIds);
        $this->assertSame($this->getUncachedPageIds(), $homeIds);
    }

    public function test_a_deactivated_product_and_an_ended_deal_leave_the_home_flash_deal(): void
    {
        $deactivatedId = end($this->attachedProductIds);

        $this->assertContains($deactivatedId, $this->getHomeFlashDealIds());

        Product::query()->whereKey($deactivatedId)->first()->update(['status' => 0]);

        $this->assertNotContains($deactivatedId, $this->getHomeFlashDealIds());

        $this->deal->update(['end_date' => now()->subDay()->toDateString()]);

        $flashDeal = $this->readHomeFlashDeal();

        $this->assertNull($flashDeal['flashDeal']);
        $this->assertNull($flashDeal['flashDealProducts']);
    }

    private function getUncachedPageIds(): array
    {
        return $this->productService->getList(
            dataLimit: self::FLASH_DEAL_LIMIT,
            relations: ['compareList', 'seller.shop', 'rating', 'reviews', ...ProductRetailService::activeClearanceSaleRelation()],
            withCount: ['orderDetails', 'reviews'],
            filters: [ProductRetailService::FILTER_ACTIVE => true, ProductRetailService::FILTER_FLASH_DEAL => $this->deal->id],
            sortBy: FlashDealService::PRIORITY_TYPE,
        )->getCollection()->pluck('id')->map(intval(...))->all();
    }

    private function getHomeFlashDealIds(): array
    {
        $flashDeal = $this->readHomeFlashDeal();

        $this->assertSame((int) $this->deal->id, (int) $flashDeal['flashDeal']->id);

        return $flashDeal['flashDealProducts']->pluck('id')->map(intval(...))->all();
    }

    private function bootDefaultTheme(): void
    {
        $themePath = base_path('resources/themes/'.self::THEME);

        config(['app.theme' => self::THEME]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
    }

    private function readHomeFlashDeal(): array
    {
        RequestMemo::flush();
        AppCache::keepCatalogCopiesAcrossWrites(isKept: true);

        try {
            $flashDeal = app(HomeController::class)->index()->getData()['flashDeal'];
        } finally {
            AppCache::keepCatalogCopiesAcrossWrites(isKept: false);
        }

        app(DeferredCallbackCollection::class)->invoke();

        return $flashDeal;
    }

    private function attachProduct(int $productId): void
    {
        FlashDealProduct::query()->create([
            'flash_deal_id' => $this->deal->id,
            'product_id' => $productId,
            'discount' => 0,
            'discount_type' => 'flat',
        ]);
    }

    private function insertProduct(string $label): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Home flash deal product '.$label,
            'slug' => 'home-flash-deal-product-'.$label.'-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'unit' => 'pc',
            'images' => json_encode([]),
            'thumbnail' => 'def.png',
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
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
