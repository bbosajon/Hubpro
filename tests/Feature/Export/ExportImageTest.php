<?php

namespace Tests\Feature\Export;

use App\Exports\ProductListExport;
use App\Utils\RequestMemo;
use GdImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ExportImageTest extends TestCase
{
    private function pngBytes(int $width = 4, int $height = 4): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_image_is_read_from_the_storage_disk_without_an_http_request(): void
    {
        Storage::fake('public');
        Http::fake();
        Storage::disk('public')->put('brand/logo.png', $this->pngBytes());

        $image = getImageForExport(directory: 'brand', key: 'logo.png');

        $this->assertInstanceOf(GdImage::class, $image);
        Http::assertNothingSent();
    }

    public function test_a_large_image_is_scaled_down_to_the_export_thumbnail_size(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('product/thumbnail/large.png', $this->pngBytes(width: 2000, height: 1000));

        $image = getImageForExport(directory: 'product/thumbnail', key: 'large.png');

        $this->assertSame(150, imagesx($image));
        $this->assertSame(75, imagesy($image));
    }

    public function test_a_small_image_keeps_its_size(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('brand/small.png', $this->pngBytes(width: 40, height: 20));

        $image = getImageForExport(directory: 'brand', key: 'small.png');

        $this->assertSame(40, imagesx($image));
        $this->assertSame(20, imagesy($image));
    }

    public function test_missing_key_or_file_gives_no_image(): void
    {
        Storage::fake('public');
        Http::fake();

        $this->assertNull(getImageForExport(directory: 'brand', key: null));
        $this->assertNull(getImageForExport(directory: 'brand', key: 'absent.png'));
        Http::assertNothingSent();
    }

    public function test_missing_image_falls_back_to_the_placeholder_file(): void
    {
        Storage::fake('public');

        $this->assertInstanceOf(GdImage::class, getImageForExport(directory: 'brand', key: null, fallbackPublicPath: 'assets/back-end/img/brand.png'));
        $this->assertInstanceOf(GdImage::class, getImageForExport(directory: 'brand', key: 'absent.png', fallbackPublicPath: 'assets/back-end/img/brand.png'));
        $this->assertNull(getImageForExport(directory: 'brand', key: 'absent.png', fallbackPublicPath: 'assets/back-end/img/missing.png'));
    }

    public function test_unreadable_bytes_give_no_image(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('brand/broken.png', 'not an image');

        $this->assertNull(getImageForExport(directory: 'brand', key: 'broken.png'));
    }

    public function test_s3_row_keeps_its_image_after_storage_is_switched_to_local(): void
    {
        config([
            'filesystems.storage_default' => 'public',
            'filesystems.disks.s3' => ['driver' => 's3', 'key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket'],
        ]);
        Storage::fake('public');
        Storage::fake('s3');
        Storage::disk('s3')->put('brand/cloud.png', $this->pngBytes());

        $this->assertInstanceOf(GdImage::class, getImageForExport(directory: 'brand', key: 'cloud.png', storageType: 's3'));
    }

    public function test_s3_row_without_credentials_falls_back_to_the_public_disk(): void
    {
        config(['filesystems.storage_default' => 'public', 'filesystems.disks.s3' => ['driver' => 's3', 'key' => '', 'secret' => '', 'bucket' => '']]);
        RequestMemo::forget(key: 'web-config:value:storage_connection_s3_credential');
        RequestMemo::remember(key: 'web-config:value:storage_connection_s3_credential', resolver: fn () => null);
        Storage::fake('public');
        Storage::disk('public')->put('brand/local.png', $this->pngBytes());

        $this->assertInstanceOf(GdImage::class, getImageForExport(directory: 'brand', key: 'local.png', storageType: 's3'));
        $this->assertNull(getS3DiskForExport());
    }

    public function test_product_export_embeds_images_only_for_rows_that_have_them(): void
    {
        Storage::fake('public');
        Http::fake();
        Storage::disk('public')->put('product/thumbnail/with.png', $this->pngBytes());

        $products = collect([
            (object) ['name' => 'With image', 'thumbnail_storage_type' => 'public', 'thumbnail_full_url' => ['key' => 'with.png', 'path' => 'http://localhost/with.png']],
            (object) ['name' => 'Without image', 'thumbnail_storage_type' => 'public', 'thumbnail_full_url' => ['key' => null, 'path' => null]],
        ]);

        $sheet = (new Spreadsheet)->getActiveSheet();
        (new ProductListExport(['products' => $products]))->setImage($sheet);

        $this->assertCount(1, $sheet->getDrawingCollection());
        Http::assertNothingSent();
    }
}
