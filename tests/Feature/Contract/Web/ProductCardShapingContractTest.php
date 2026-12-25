<?php

namespace Tests\Feature\Contract\Web;

use App\Http\Resources\V6\Customer\ProductResource;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Modules\AI\app\Http\Resources\ShoppingAssistant\ProductCardResource;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

class ProductCardShapingContractTest extends ContractTestCase
{
    #[Test]
    public function card_accessors_equal_the_helper_calls(): void
    {
        $customerId = DB::table('users')->insertGetId([
            'name' => 'c', 'f_name' => 'c', 'l_name' => 'c', 'email' => 'card@e.test',
            'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Card Product', 'slug' => 'card-product', 'added_by' => 'admin', 'user_id' => 1,
            'product_type' => 'physical', 'brand_id' => null, 'unit_price' => 100,
            'current_stock' => 10, 'discount' => 10, 'discount_type' => 'percent',
            'tax' => 0, 'tax_type' => 'percent', 'tax_model' => 'exclude', 'status' => 1, 'request_status' => 1,
            'thumbnail' => 'd.png', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products_retail')->insert([
            'product_id' => $productId, 'purchase_price' => 90,
            'variation' => json_encode([]), 'color_image' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([5, 4, 3] as $r) {
            DB::table('reviews')->insert([
                'product_id' => $productId, 'customer_id' => $customerId, 'rating' => $r,
                'comment' => 'c', 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $product = Product::with('reviews')->find($productId);

        $this->assertSame(getOverallRating($product->reviews), $product->overall_rating);
        $this->assertSame($product->reviews->count(), $product->total_reviews);
        $this->assertSame(getProductPriceByType(product: $product, type: 'discount', result: 'value'), $product->discount_value);
        $this->assertSame(getProductPriceByType(product: $product, type: 'discount', result: 'string'), $product->discount_label);
        $this->assertSame(getProductPriceByType(product: $product, type: 'discounted_unit_price', result: 'string'), $product->discounted_unit_price_label);

        $this->assertGreaterThan(0, $product->discount_value);
        $this->assertSame(3, $product->total_reviews);
        $this->assertSame(100.0, $product->display_unit_price);
    }

    #[Test]
    public function a_product_with_variations_shows_its_first_variation_price_on_cards_and_details(): void
    {
        $product = $this->seedProduct(slug: 'variation-card-product', unitPrice: 1099, variations: [
            ['type' => 'Purple', 'price' => 1149, 'sku' => 'v-Purple', 'qty' => 8],
            ['type' => 'Black', 'price' => 1199, 'sku' => 'v-Black', 'qty' => 0],
        ]);

        $this->assertSame(1149.0, $product->display_unit_price);
        $this->assertSame(1149.0, getProductDisplayUnitPrice(product: $product->toArray()));
        $this->assertSame(webCurrencyConverter(amount: 1149 - 114.9), $product->discounted_unit_price_label);
        $this->assertStringContainsString('>'.webCurrencyConverter(amount: 1149 - 114.9).'<', getPriceRangeWithDiscount(product: $product));
        $this->assertStringContainsString('>'.webCurrencyConverter(amount: 1149).'<', getPriceRangeWithDiscount(product: $product));
    }

    #[Test]
    public function a_digital_product_card_shows_its_first_digital_variation_price(): void
    {
        $product = $this->seedProduct(slug: 'digital-card-product', unitPrice: 50, productType: 'digital');
        DB::table('digital_product_variations')->insert([
            'product_id' => $product->id, 'variant_key' => 'pdf', 'sku' => 'd-pdf', 'price' => 65,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $cards = Product::query()->whereIn('id', [$product->id])->get();

        $this->assertSame(65.0, $cards->first()->display_unit_price);
        $this->assertSame(webCurrencyConverter(amount: 65 - 6.5), $cards->first()->discounted_unit_price_label);
        $this->assertSame(65.0, Product::with('digitalVariation')->find($product->id)->display_unit_price);
        $this->assertSame(65.0, (new ProductResource(Product::query()->find($product->id)))->toArray(request())['display_unit_price']);
    }

    #[Test]
    public function a_digital_product_without_variations_keeps_its_unit_price(): void
    {
        $product = $this->seedProduct(slug: 'digital-plain-card-product', unitPrice: 50, productType: 'digital');

        $this->assertSame(50.0, Product::query()->find($product->id)->display_unit_price);
    }

    #[Test]
    public function the_v6_product_card_sends_the_display_price(): void
    {
        $product = $this->seedProduct(slug: 'api-variation-card-product', unitPrice: 1099, variations: [
            ['type' => 'Purple', 'price' => 1149, 'sku' => 'a-Purple', 'qty' => 8],
        ]);

        $card = (new ProductResource($product))->toArray(request());

        $this->assertSame(1149.0, $card['display_unit_price']);
        $this->assertEquals(1099, $card['unit_price']);
    }

    #[Test]
    public function the_shopping_assistant_card_shows_the_first_variation_price(): void
    {
        $product = $this->seedProduct(slug: 'ai-variation-card-product', unitPrice: 1099, variations: [
            ['type' => 'Purple', 'price' => 1149, 'sku' => 'ai-Purple', 'qty' => 8],
        ]);

        $card = (new ProductCardResource($product->load('rating')))->resolve();

        $this->assertEquals(1149, $card['unit_price']);
        $this->assertEquals(1034.1, $card['discounted_price']);
        $this->assertSame(webCurrencyConverter(amount: 1149), $card['unit_price_formatted']);
        $this->assertSame(webCurrencyConverter(amount: 1034.1), $card['discounted_price_formatted']);
    }

    #[Test]
    public function the_shopping_assistant_card_shows_the_first_digital_variation_price(): void
    {
        $product = $this->seedProduct(slug: 'ai-digital-card-product', unitPrice: 50, productType: 'digital');
        DB::table('digital_product_variations')->insert([
            'product_id' => $product->id, 'variant_key' => 'pdf', 'sku' => 'ai-pdf', 'price' => 65,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $product->load('rating');
        ProductCardResource::loadDigitalVariations([$product]);

        $card = (new ProductCardResource($product))->resolve();

        $this->assertEquals(65, $card['unit_price']);
        $this->assertEquals(58.5, $card['discounted_price']);
    }

    private function seedProduct(string $slug, float $unitPrice, array $variations = [], string $productType = 'physical'): Product
    {
        $productId = DB::table('products')->insertGetId([
            'name' => 'Card Product', 'slug' => $slug, 'added_by' => 'admin', 'user_id' => 1,
            'product_type' => $productType, 'brand_id' => null, 'unit_price' => $unitPrice,
            'current_stock' => 10, 'discount' => 10, 'discount_type' => 'percent',
            'tax' => 0, 'tax_type' => 'percent', 'tax_model' => 'exclude', 'status' => 1, 'request_status' => 1,
            'thumbnail' => 'd.png', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products_retail')->insert([
            'product_id' => $productId, 'purchase_price' => 90,
            'variation' => json_encode($variations), 'color_image' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Product::with('retailDetail')->find($productId);
    }
}
