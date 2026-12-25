<?php

namespace Tests\Feature\Pos\Support;

use Illuminate\Support\Facades\DB;

trait PosFixtureTrait
{
    protected const POS_LOCALE = 'en';

    protected const POS_VARIATION_COLORS = ['White' => '#FFFFFF', 'Red' => '#FF0000', 'Navy' => '#000080'];

    protected const POS_VARIATION_SIZES = ['S', 'M', 'L'];

    protected function useEnglishPosSession(): void
    {
        $this->withSession(['local' => self::POS_LOCALE]);
    }

    protected function pinSimpleProduct(int $productId, float $unitPrice): void
    {
        DB::table('products')->where('id', $productId)->update([
            ...$this->inHouseRetailColumns(unitPrice: $unitPrice),
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
        ]);
        DB::table('products_retail')->where('product_id', $productId)->update(['variation' => json_encode([]), 'color_image' => json_encode([])]);
        DB::table('stock_clearance_products')->where('product_id', $productId)->delete();
    }

    protected function pinVariationProduct(int $productId, float $unitPrice, int $quantityPerVariation): void
    {
        $variations = [];
        foreach (self::POS_VARIATION_COLORS as $colorName => $colorCode) {
            foreach (self::POS_VARIATION_SIZES as $size) {
                $variations[] = ['type' => $colorName.'-'.$size, 'price' => $unitPrice, 'sku' => 'POS-'.$colorName.'-'.$size, 'qty' => $quantityPerVariation];
            }
        }

        DB::table('products')->where('id', $productId)->update([
            ...$this->inHouseRetailColumns(unitPrice: $unitPrice),
            'colors' => json_encode(array_values(self::POS_VARIATION_COLORS)),
            'choice_options' => json_encode([['name' => 'choice_1', 'title' => 'size', 'options' => self::POS_VARIATION_SIZES]]),
            'attributes' => json_encode(['1']),
            'current_stock' => $quantityPerVariation * count($variations),
        ]);
        DB::table('products_retail')->where('product_id', $productId)->update(['variation' => json_encode($variations), 'color_image' => json_encode([])]);
        DB::table('stock_clearance_products')->where('product_id', $productId)->delete();
    }

    private function inHouseRetailColumns(float $unitPrice): array
    {
        return [
            'business_module' => 'retail',
            'added_by' => 'admin',
            'user_id' => 1,
            'product_type' => 'physical',
            'status' => 1,
            'request_status' => 1,
            'unit_price' => $unitPrice,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax_model' => 'exclude',
        ];
    }
}
