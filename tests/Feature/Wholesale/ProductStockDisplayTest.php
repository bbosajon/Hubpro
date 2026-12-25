<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Category;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class ProductStockDisplayTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const COLOR_NAMES = ['#FF0000' => 'Red', '#000080' => 'Navy'];

    private const CARD_PARTIALS = [
        'theme_aster.products.partials.most-demanded-card',
        'theme_aster.products.partials.recommended-card',
        'theme_aster.products.partials.best-wholesale-prices-card',
        'theme_aster.manufacturers.partials.most-demand-card',
        'theme_aster.manufacturers.partials.most-demanded-horizontal-card',
        'theme_aster.manufacturers.partials.top-wholesale-small-card-two',
        'default.products.partials._list-product-card',
        'default.products.partials.most-demanded-card',
        'default.products.partials.recommended-card',
        'default.products.partials.top-wholesale-small-card',
        'default.manufacturers.partials.most-demand-card',
        'default.manufacturers.partials.top-wholesale-small-card-two',
    ];

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/wholesale-stock-display-views';

    private array $stubbedViewPaths = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withSession(['local' => 'en']);
    }

    protected function tearDown(): void
    {
        foreach ($this->stubbedViewPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_card_is_out_of_stock_when_stock_is_below_the_minimum_order_quantity(): void
    {
        $cases = [[100, 1, true], [100, 0, true], [100, 99, true], [100, 100, false], [1, 0, true], [1, 1, false]];

        foreach ($cases as [$minimumOrderQuantity, $stock, $isOutOfStock]) {
            $product = $this->createProduct(['minimum_order_qty' => $minimumOrderQuantity, 'current_stock' => $stock]);

            $this->assertSame(
                $isOutOfStock,
                $this->cardData(product: $product)['is_out_of_stock'],
                'MOQ '.$minimumOrderQuantity.', stock '.$stock,
            );
        }
    }

    public function test_a_card_compares_stock_with_the_first_quantity_tier_when_it_is_higher_than_the_moq(): void
    {
        $tiers = [
            'quantity_based_price' => 1,
            'tier_min_qty' => [50, 100],
            'tier_max_qty' => ['99', ''],
            'tier_unit_price' => [40, 30],
        ];

        $belowFirstTier = $this->createProduct(['minimum_order_qty' => 10, 'current_stock' => 40, ...$tiers]);
        $atFirstTier = $this->createProduct(['minimum_order_qty' => 10, 'current_stock' => 50, ...$tiers]);

        $this->assertTrue($this->cardData(product: $belowFirstTier)['is_out_of_stock']);
        $this->assertFalse($this->cardData(product: $atFirstTier)['is_out_of_stock']);
    }

    public function test_campaign_card_data_carries_the_same_stock_flag(): void
    {
        $product = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 1]);

        $ranges = $this->service()->getCampaignPriceRanges(products: [$product], minDiscount: 0.0, maxDiscount: 100.0);

        $this->assertTrue($ranges[$product->id]['is_out_of_stock']);
    }

    public function test_every_wholesale_card_shows_the_out_of_stock_label_only_when_flagged(): void
    {
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);

        $unavailable = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 1]);
        $available = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 500]);
        $priceRanges = $this->service()->getPriceRanges(products: [$unavailable, $available]);

        foreach (self::CARD_PARTIALS as $partial) {
            $unavailableHtml = view('wholesale::themes.'.$partial, ['product' => $unavailable, 'wholesalePriceRanges' => $priceRanges])->render();
            $availableHtml = view('wholesale::themes.'.$partial, ['product' => $available, 'wholesalePriceRanges' => $priceRanges])->render();

            $this->assertStringContainsString('wholesale-stock-out-badge', $unavailableHtml, $partial);
            $this->assertStringContainsString(translate('Out of stock'), $unavailableHtml, $partial);
            $this->assertStringNotContainsString('wholesale-stock-out-badge', $availableHtml, $partial);
        }
    }

    public function test_details_summary_shows_total_stock_until_a_variation_is_chosen(): void
    {
        $product = $this->createVariationProduct(stockByColor: ['Red' => 30, 'Navy' => 70]);
        $this->stubThemeView(view: 'products.product-details', contents: '{{ $product->id }}');

        $response = $this->get(route('wholesale.products.details', ['slug' => $product->slug]))->assertOk();

        $initialQuote = $response->viewData('initialQuote');
        $stockSummary = $response->viewData('stockSummary');

        $this->assertSame(30, $initialQuote['available_stock']);
        $this->assertFalse($initialQuote['in_cart']);
        $this->assertSame(100, (int) $product->current_stock);
        $this->assertSame(formatCompactNumber(100), $stockSummary['available_stock_label']);
        $this->assertSame(translate('Available stock'), $stockSummary['stock_status_label']);
        $this->assertTrue($stockSummary['is_visible']);
    }

    public function test_summary_stock_switches_to_the_quoted_variation_once_one_is_chosen(): void
    {
        $product = $this->createVariationProduct(stockByColor: ['Red' => 30, 'Navy' => 70]);

        $this->assertSame(100, $this->service()->getSummaryStock(product: $product, quotedStock: 30, isVariationChosen: false));
        $this->assertSame(30, $this->service()->getSummaryStock(product: $product, quotedStock: 30, isVariationChosen: true));
    }

    public function test_summary_stock_of_a_product_without_variations_is_its_quoted_stock(): void
    {
        $product = $this->createProduct(['minimum_order_qty' => 1, 'current_stock' => 80]);

        $this->assertSame(80, $this->service()->getSummaryStock(product: $product, quotedStock: 80, isVariationChosen: false));
    }

    public function test_details_summary_of_a_sold_out_product_reads_out_of_stock(): void
    {
        $product = $this->createVariationProduct(stockByColor: ['Red' => 0, 'Navy' => 0]);
        $this->stubThemeView(view: 'products.product-details', contents: '{{ $product->id }}');

        $stockSummary = $this->get(route('wholesale.products.details', ['slug' => $product->slug]))
            ->assertOk()
            ->viewData('stockSummary');

        $this->assertSame('', $stockSummary['available_stock_label']);
        $this->assertSame(translate('Out of stock'), $stockSummary['stock_status_label']);
    }

    private function cardData(Model $product): array
    {
        return $this->service()->getPriceRanges(products: [$product])[$product->id];
    }

    private function service(): ProductWholesaleService
    {
        return app(ProductWholesaleService::class);
    }

    private function createProduct(array $overrides): Model
    {
        $product = $this->service()->create(
            data: [...$this->basePayload(), ...$overrides],
            colorNames: self::COLOR_NAMES,
        );

        $this->service()->updateStatus($product->id, true);

        return $this->reload($product);
    }

    private function createVariationProduct(array $stockByColor): Model
    {
        $fields = ['colors_active' => 'on', 'colors' => array_keys(self::COLOR_NAMES), 'minimum_order_qty' => 1];

        foreach ($stockByColor as $name => $quantity) {
            $fields['qty_'.$name] = $quantity;
        }

        return $this->createProduct([
            ...$fields,
            'variation_based_price' => 1,
            'variation_type' => ProductWholesaleService::AXIS_COLOR,
            'variation_price' => ['Red' => 120, 'Navy' => 140],
        ]);
    }

    private function reload(Model $product): Model
    {
        return $this->service()->findUnscoped($product->id, ['wholesaleDetail', 'stocks', 'taxVats.tax', 'category.taxVats.tax']);
    }

    private function basePayload(): array
    {
        return [
            'lang' => ['en'],
            'name' => ['Wholesale stock display fixture'],
            'description' => ['Wholesale stock display fixture'],
            'code' => 'WSSTK'.random_int(10000, 99999),
            'category_id' => $this->categoryId(),
            'unit' => 'pc',
            'shipping_cost' => 0,
            'minimum_order_qty' => 1,
            'current_stock' => 100,
            'unit_price' => 50,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
        ];
    }

    private function categoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }

    private function stubThemeView(string $view, string $contents): void
    {
        $path = self::STUB_VIEW_ROOT.'/themes/'.theme_root_path().'/'.str_replace('.', '/', $view).'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $contents);
        $this->stubbedViewPaths[] = $path;

        View::prependNamespace('wholesale', self::STUB_VIEW_ROOT);
    }
}
