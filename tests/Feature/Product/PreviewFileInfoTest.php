<?php

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Models\ProductRetail;
use App\Services\New\ProductRetailService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PreviewFileInfoTest extends TestCase
{
    #[Test]
    public function stored_size_and_mime_type_are_used_without_any_request(): void
    {
        Http::fake();
        $product = $this->productWithPreview(['preview_file' => 'clip.mp4', 'preview_file_size' => 2048, 'preview_file_mime_type' => 'video/mp4']);

        $info = app(ProductRetailService::class)->getPreviewFileInfo(product: $product);

        $this->assertSame('video/mp4', $info['mime_type']);
        $this->assertSame('video', $info['mime_category']);
        $this->assertSame(2048, $info['size']);
        $this->assertSame('mp4', $info['extension']);
        Http::assertNothingSent();
    }

    #[Test]
    public function missing_stored_values_fall_back_to_the_disk_without_any_request(): void
    {
        Http::fake();
        Storage::fake('public');
        Storage::disk('public')->put('product/preview/sample.pdf', '%PDF-1.4 sample');
        $product = $this->productWithPreview(['preview_file' => 'sample.pdf', 'preview_file_storage_type' => 'public']);

        $info = app(ProductRetailService::class)->getPreviewFileInfo(product: $product);

        $this->assertSame('application/pdf', $info['mime_type']);
        $this->assertSame(strlen('%PDF-1.4 sample'), $info['size']);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_product_without_a_preview_file_yields_empty_info(): void
    {
        Http::fake();

        $info = app(ProductRetailService::class)->getPreviewFileInfo(product: $this->productWithPreview([]));

        $this->assertSame('', $info['mime_type']);
        $this->assertSame(0, $info['size']);
        Http::assertNothingSent();
    }

    private function productWithPreview(array $attributes): Product
    {
        $product = new Product;
        $product->setRelation('retailDetail', new ProductRetail($attributes));

        return $product;
    }
}
