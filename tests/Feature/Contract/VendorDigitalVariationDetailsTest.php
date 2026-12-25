<?php

namespace Tests\Feature\Contract;

use App\Utils\DigitalFileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;

class VendorDigitalVariationDetailsTest extends ContractTestCase
{
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const STORED_FILE = 'qa-variation-audio-a.pdf';

    private const MISSING_FILE = 'qa-variation-audio-b.pdf';

    public function test_the_vendor_details_list_each_digital_variation_with_its_own_download_link(): void
    {
        Storage::fake('digital');
        Storage::fake('public');
        $seller = $this->seedApiSeller(['auth_token' => 'qadigitalvariation'.str_pad((string) random_int(1, 999999), 20, '0', STR_PAD_LEFT)]);
        $productId = $this->seedDigitalProduct(sellerId: $seller['id']);
        $storedId = $this->seedVariation(productId: $productId, key: 'audio-a', file: self::STORED_FILE);
        $missingId = $this->seedVariation(productId: $productId, key: 'audio-b', file: self::MISSING_FILE);
        DigitalFileStorage::store(fileName: self::STORED_FILE, contents: '%PDF-1.4 test');

        $response = $this->apiGet("seller/products/{$productId}", $this->bearer($seller['token']));

        $response->assertOk();
        $variations = collect($response->json('content.data.digital_variation'))->keyBy('id');
        $this->assertCount(2, $variations);

        $stored = $variations[$storedId];
        $this->assertSame('audio-a', $stored['variant_key']);
        $this->assertSame(self::STORED_FILE, $stored['file_full_url']['key']);
        $this->assertSame(200, $stored['file_full_url']['status']);
        $this->assertStringContainsString("digital-product-file/{$productId}?", (string) $stored['file_full_url']['path']);
        $this->assertStringContainsString("variation={$storedId}", (string) $stored['file_full_url']['path']);
        $this->assertStringContainsString('signature=', (string) $stored['file_full_url']['path']);

        $missing = $variations[$missingId];
        $this->assertSame(404, $missing['file_full_url']['status']);
        $this->assertNull($missing['file_full_url']['path']);
    }

    private function seedDigitalProduct(int $sellerId): int
    {
        $productId = DB::table('products')->insertGetId([
            'name' => 'QA Digital Variation Product',
            'slug' => 'qa-digital-variation-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $sellerId,
            'product_type' => 'digital',
            'category_ids' => json_encode([['id' => '1', 'position' => 1]]),
            'unit_price' => 80,
            'current_stock' => 0,
            'choice_options' => json_encode([]),
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'tax_type' => 'percent',
            'tax_model' => 'exclude',
            'status' => 1,
            'request_status' => 1,
            'thumbnail' => 'def.png',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert([
            'product_id' => $productId,
            'purchase_price' => 0,
            'variation' => json_encode([]),
            'color_image' => json_encode([]),
            'digital_product_type' => 'ready_product',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $productId;
    }

    private function seedVariation(int $productId, string $key, string $file): int
    {
        return DB::table('digital_product_variations')->insertGetId([
            'product_id' => $productId,
            'variant_key' => $key,
            'sku' => 'QA-'.strtoupper($key).'-'.uniqid(),
            'price' => 80,
            'file' => $file,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
