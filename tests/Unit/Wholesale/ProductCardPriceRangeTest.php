<?php

namespace Tests\Unit\Wholesale;

use App\Models\Product;
use Illuminate\Http\Request;
use Modules\Wholesale\app\Http\Resources\V6\Customer\ProductCardResource;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductCardPriceRangeTest extends TestCase
{
    private function card(array $priceRange): array
    {
        $product = new Product(['name' => '60W USB-C to USB-C fast charging cable']);
        $product->id = 428;
        $product->setAttribute('price_range', $priceRange);

        return (new ProductCardResource($product))->resolve(Request::create('/'));
    }

    #[Test]
    public function the_card_sends_the_discounted_range_the_price_sort_uses(): void
    {
        $range = $this->card([
            'min' => 1.6,
            'max' => 1.95,
            'discounted_min' => 1.28,
            'discounted_max' => 1.56,
            'is_out_of_stock' => false,
        ])['price_range'];

        $this->assertSame(1.6, $range['min']);
        $this->assertSame(1.28, $range['discounted_min']);
        $this->assertSame(1.56, $range['discounted_max']);
    }

    #[Test]
    public function a_range_without_discounts_repeats_the_list_price(): void
    {
        $range = $this->card(['min' => 1.3, 'max' => 1.59, 'is_out_of_stock' => false])['price_range'];

        $this->assertSame(1.3, $range['discounted_min']);
        $this->assertSame(1.59, $range['discounted_max']);
    }
}
