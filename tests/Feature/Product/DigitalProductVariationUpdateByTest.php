<?php

namespace Tests\Feature\Product;

use App\Models\DigitalProductVariation;
use App\Services\New\DigitalProductVariationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DigitalProductVariationUpdateByTest extends TestCase
{
    use DatabaseTransactions;

    public function test_update_by_clears_the_variation_file_and_keeps_other_columns(): void
    {
        $variation = DigitalProductVariation::query()->create([
            'product_id' => 999999,
            'variant_key' => 'pdf-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 25,
            'file' => 'stored-file.pdf',
        ]);

        $updated = app(DigitalProductVariationService::class)->updateBy(
            params: ['id' => $variation->id],
            data: ['file' => null, 'product_id' => 1],
        );

        $this->assertNotNull($updated);
        $this->assertNull($updated->file);
        $this->assertSame(999999, $updated->product_id);
        $this->assertSame($variation->sku, $updated->sku);
    }

    public function test_update_by_returns_null_when_no_variation_matches(): void
    {
        $this->assertNull(app(DigitalProductVariationService::class)->updateBy(params: ['id' => 0], data: ['file' => null]));
    }
}
