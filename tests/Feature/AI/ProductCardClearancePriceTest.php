<?php

namespace Tests\Feature\AI;

use App\Models\Product;
use App\Services\New\ColorService;
use App\Services\New\ProductRetailService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\AI\app\Traits\ProductCardBuilderTrait;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductCardClearancePriceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PRODUCT_DISCOUNT_PERCENT = 20;

    private const CLEARANCE_PERCENT = 15;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function an_assistant_product_card_shows_the_running_clearance_price_the_cart_charges(): void
    {
        $product = $this->productOnClearance(clearanceEndsAt: Carbon::now()->addDays(5));

        $card = $this->cardFor(product: $product);
        $charged = Product::query()->with(ProductRetailService::activeClearanceSaleRelation())->findOrFail($product->id);

        $this->assertEqualsWithDelta(
            webCurrencyConverterOnlyDigit(getProductPriceByType(product: $charged, type: 'discounted_unit_price', result: 'value')),
            $card['discounted_price'],
            0.01,
        );
        $this->assertEquals(self::CLEARANCE_PERCENT, $card['discount']);
        $this->assertSame('percent', $card['discount_type']);
    }

    #[Test]
    public function an_assistant_product_card_ignores_an_ended_clearance_sale(): void
    {
        $product = $this->productOnClearance(clearanceEndsAt: Carbon::now()->subDays(2));

        $card = $this->cardFor(product: $product);

        $this->assertEquals(self::PRODUCT_DISCOUNT_PERCENT, $card['discount']);
        $this->assertEqualsWithDelta(webCurrencyConverterOnlyDigit($product->unit_price * (100 - self::PRODUCT_DISCOUNT_PERCENT) / 100), $card['discounted_price'], 0.01);
    }

    private function cardFor(Product $product): array
    {
        $builder = new class(app(ProductRetailService::class), app(ColorService::class))
        {
            use ProductCardBuilderTrait;

            public function __construct(private readonly ProductRetailService $productService, private readonly ColorService $colorService) {}

            public function cards(array $products): array
            {
                return $this->buildCards($products);
            }
        };

        return $builder->cards([Product::query()->findOrFail($product->id)])[0];
    }

    private function productOnClearance(Carbon $clearanceEndsAt): Product
    {
        $product = $this->requireFixture(
            Product::query()->where('status', 1)->where('product_type', 'physical')->where('unit_price', '>', 100)->orderBy('id')->first(),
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

        return $product->refresh();
    }
}
