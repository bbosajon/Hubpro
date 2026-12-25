<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleProductCardStockFlagTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private string $nameToken;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withHeader('lang', 'en');
        config(['search.driver' => 'like']);
        $this->nameToken = 'Stockflagfixture'.random_int(100000, 999999);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_catalogue_cards_flag_a_product_whose_stock_is_below_its_minimum_order_quantity(): void
    {
        $outOfStock = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 1]);
        $inStock = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 500]);

        $response = $this->getJson('api/v6/wholesale/products?limit=10&offset=1&name='.$this->nameToken)
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonStructure(['content' => ['data' => ['*' => ['id', 'current_stock', 'minimum_order_qty', 'is_out_of_stock']]]]);

        $cards = $response->json('content.data');

        $this->assertTrue($this->findCard(cards: $cards, productId: $outOfStock->id)['is_out_of_stock']);
        $this->assertFalse($this->findCard(cards: $cards, productId: $inStock->id)['is_out_of_stock']);
    }

    public function test_catalogue_cards_compare_stock_with_a_first_price_tier_above_the_minimum_order_quantity(): void
    {
        $tiers = [
            'quantity_based_price' => 1,
            'tier_min_qty' => [50, 100],
            'tier_max_qty' => ['99', ''],
            'tier_unit_price' => [40, 30],
        ];
        $belowFirstTier = $this->createProduct(['minimum_order_qty' => 10, 'current_stock' => 40, ...$tiers]);
        $atFirstTier = $this->createProduct(['minimum_order_qty' => 10, 'current_stock' => 50, ...$tiers]);

        $cards = $this->getJson('api/v6/wholesale/products?limit=10&offset=1&name='.$this->nameToken)
            ->assertOk()
            ->json('content.data');

        $this->assertTrue($this->findCard(cards: $cards, productId: $belowFirstTier->id)['is_out_of_stock']);
        $this->assertFalse($this->findCard(cards: $cards, productId: $atFirstTier->id)['is_out_of_stock']);
    }

    public function test_seller_and_similar_product_cards_carry_the_same_flag(): void
    {
        $anchor = $this->createProduct(['minimum_order_qty' => 1, 'current_stock' => 100]);
        $outOfStock = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 1]);
        $inStock = $this->createProduct(['minimum_order_qty' => 100, 'current_stock' => 500]);

        foreach (['seller-products', 'similar'] as $list) {
            $cards = $this->getJson('api/v6/wholesale/products/'.$anchor->slug.'/'.$list.'?limit=10&offset=1')
                ->assertOk()
                ->assertJsonPath('identical_code', 'data_fetched_200')
                ->json('content.data');

            $this->assertTrue($this->findCard(cards: $cards, productId: $outOfStock->id)['is_out_of_stock'], $list);
            $this->assertFalse($this->findCard(cards: $cards, productId: $inStock->id)['is_out_of_stock'], $list);
        }
    }

    private function findCard(array $cards, int $productId): array
    {
        foreach ($cards as $card) {
            if ((int) $card['id'] === $productId) {
                return $card;
            }
        }

        $this->fail('Product '.$productId.' was not returned.');
    }

    private function createProduct(array $overrides): Model
    {
        $product = $this->service()->create(data: [...$this->basePayload(), ...$overrides]);

        $product->forceFill(['status' => 1, 'request_status' => 1])->save();

        return $this->service()->findUnscoped($product->id, ['wholesaleDetail']);
    }

    private function basePayload(): array
    {
        return [
            'lang' => ['en'],
            'name' => [$this->nameToken.' card'],
            'description' => ['Wholesale card stock flag fixture'],
            'code' => 'WSCSF'.random_int(10000, 99999),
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

    private function service(): ProductWholesaleService
    {
        return app(ProductWholesaleService::class);
    }
}
