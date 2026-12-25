<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Web\v6\DigitalProductDownloadController;
use App\Models\DigitalProductVariation;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Traits\FileManagerTrait;
use App\Utils\DigitalFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DigitalFilePrivateStorageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DIRECTORY = 'product/digital-product/';

    private const DOWNLOAD_FILE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'css', 'js', 'pdf', 'zip', 'mp4', 'mp3', 'docx', 'txt'];

    private OrderDetail $orderDetail;

    private Product $product;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        Storage::fake('digital');
        config(['filesystems.storage_default' => 'public']);

        $this->orderDetail = $this->requireFixture(
            OrderDetail::query()->whereIn('order_id', Order::query()->where('is_guest', 0)->select('id'))->orderBy('id')->first(),
            'order line of a registered customer',
        );
        $this->product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
    }

    public function test_an_uploaded_digital_file_is_written_to_private_storage_only(): void
    {
        $uploader = new class
        {
            use FileManagerTrait;
        };

        $fileName = $uploader->fileUpload(dir: self::DIRECTORY, format: 'pdf', file: UploadedFile::fake()->createWithContent('book.pdf', 'pdf-bytes'));

        Storage::disk('digital')->assertExists(self::DIRECTORY.$fileName);
        Storage::disk('public')->assertMissing(self::DIRECTORY.$fileName);
        $this->assertSame(DigitalFileStorage::TYPE_PRIVATE, DigitalFileStorage::uploadType());
    }

    public function test_replacing_a_digital_file_removes_the_old_one_from_every_disk(): void
    {
        $uploader = new class
        {
            use FileManagerTrait;
        };
        Storage::disk('public')->put(self::DIRECTORY.'legacy.pdf', 'old');

        $fileName = $uploader->update(dir: self::DIRECTORY, oldImage: 'legacy.pdf', format: 'pdf', image: UploadedFile::fake()->createWithContent('new.pdf', 'new'), fileType: 'file');

        Storage::disk('digital')->assertExists(self::DIRECTORY.$fileName);
        Storage::disk('public')->assertMissing(self::DIRECTORY.'legacy.pdf');
    }

    public function test_no_model_exposes_a_storage_url_for_a_digital_file(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachProductFile(fileName: $fileName, storageType: DigitalFileStorage::TYPE_PRIVATE);
        $variation = $this->createVariation(fileName: $fileName);
        $this->attachAfterSellFile(fileName: $fileName);

        $urls = [
            Product::query()->withoutGlobalScopes()->with('retailDetail')->findOrFail($this->product->id)->digital_file_ready_full_url,
            DigitalProductVariation::query()->findOrFail($variation->id)->file_full_url,
            OrderDetail::query()->findOrFail($this->orderDetail->id)->digital_file_after_sell_full_url,
        ];

        foreach ($urls as $url) {
            $this->assertSame(200, $url['status']);
            $this->assertNull($url['path']);
            $this->assertSame($fileName, $url['key']);
        }
    }

    public function test_the_product_file_route_serves_only_a_signed_link(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachProductFile(fileName: $fileName, storageType: DigitalFileStorage::TYPE_PRIVATE);

        $this->get(route('digital-product-file', ['id' => $this->product->id]))->assertForbidden();

        $link = DigitalFileStorage::productFileLink(productId: $this->product->id);
        $this->get($link)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
        $this->get($link.'x')->assertForbidden();
    }

    public function test_a_variation_link_serves_its_own_file_and_refuses_a_variation_of_another_product(): void
    {
        $fileName = $this->storePrivateFile();
        $variation = $this->createVariation(fileName: $fileName);

        $this->get(DigitalFileStorage::productFileLink(productId: $this->product->id, variationId: $variation->id))->assertOk();
        $this->get(DigitalFileStorage::productFileLink(productId: $this->product->id + 1, variationId: $variation->id))->assertNotFound();
    }

    public static function downloadFileExtensions(): array
    {
        return array_combine(self::DOWNLOAD_FILE_EXTENSIONS, array_map(static fn (string $extension): array => [$extension], self::DOWNLOAD_FILE_EXTENSIONS));
    }

    #[DataProvider('downloadFileExtensions')]
    public function test_a_product_file_link_carries_no_file_name_and_downloads_under_the_original_name(string $extension): void
    {
        $this->freezeTime();
        $fileName = $this->storePrivateFile(extension: $extension);
        $this->attachProductFile(fileName: $fileName, storageType: DigitalFileStorage::TYPE_PRIVATE);

        $link = DigitalFileStorage::productFileLink(productId: $this->product->id);

        $this->assertLinkHidesTheFileName(link: $link, path: '/digital-product-file/'.$this->product->id, fileName: $fileName);
        $this->get($link)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
        $this->get($link.'x')->assertForbidden();
        $this->get(route('digital-product-file', ['id' => $this->product->id]))->assertForbidden();
        $this->get(URL::temporarySignedRoute('digital-product-file', now()->subSecond(), ['id' => $this->product->id]))->assertForbidden();
    }

    #[DataProvider('downloadFileExtensions')]
    public function test_a_variation_file_link_carries_no_file_name_and_downloads_under_the_original_name(string $extension): void
    {
        $fileName = $this->storePrivateFile(extension: $extension);
        $variation = $this->createVariation(fileName: $fileName);

        $link = DigitalFileStorage::productFileLink(productId: $this->product->id, variationId: $variation->id);

        $this->assertLinkHidesTheFileName(link: $link, path: '/digital-product-file/'.$this->product->id, fileName: $fileName);
        $this->get($link)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
    }

    #[DataProvider('downloadFileExtensions')]
    public function test_an_order_file_link_carries_no_file_name_and_downloads_under_the_original_name(string $extension): void
    {
        $this->freezeTime();
        $fileName = $this->storePrivateFile(extension: $extension);
        $this->attachAfterSellFile(fileName: $fileName);
        Order::query()->whereKey($this->orderDetail->order_id)->update(['payment_status' => 'paid']);

        $link = DigitalFileStorage::orderFileLink(orderDetailId: $this->orderDetail->id);
        $detailLink = DigitalFileStorage::orderDetailFileLink(orderDetail: OrderDetail::query()->findOrFail($this->orderDetail->id));

        $this->assertLinkHidesTheFileName(link: $link, path: '/digital-product-download-file/'.$this->orderDetail->id, fileName: $fileName);
        $this->assertSame($link, $detailLink);
        $this->get($link)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
        $this->get($link.'x')->assertForbidden();
        $this->get(route('digital-product-download-file', ['id' => $this->orderDetail->id]))->assertForbidden();
        $this->get(URL::temporarySignedRoute('digital-product-download-file', now()->subSecond(), ['id' => $this->orderDetail->id]))->assertForbidden();
    }

    public function test_a_download_link_expires_after_the_link_lifetime(): void
    {
        $this->freezeTime();
        $fileName = $this->storePrivateFile(extension: 'jpg');
        $this->attachProductFile(fileName: $fileName, storageType: DigitalFileStorage::TYPE_PRIVATE);
        $this->attachAfterSellFile(fileName: $fileName);
        Order::query()->whereKey($this->orderDetail->order_id)->update(['payment_status' => 'paid']);

        $links = [
            DigitalFileStorage::productFileLink(productId: $this->product->id),
            DigitalFileStorage::orderFileLink(orderDetailId: $this->orderDetail->id),
        ];

        foreach ($links as $link) {
            parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
            $this->assertSame(now()->addMinutes(DigitalFileStorage::LINK_LIFETIME_MINUTES)->getTimestamp(), (int) $query['expires']);
        }

        $this->travel(DigitalFileStorage::LINK_LIFETIME_MINUTES)->minutes();
        $this->travel(1)->seconds();

        foreach ($links as $link) {
            $this->get($link)->assertForbidden();
        }
    }

    public function test_a_panel_preview_link_opens_an_unpaid_orders_file_while_a_customer_link_does_not(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachAfterSellFile(fileName: $fileName);
        Order::query()->whereKey($this->orderDetail->order_id)->update(['payment_status' => 'unpaid']);

        $this->get(DigitalFileStorage::orderFileLink(orderDetailId: $this->orderDetail->id))->assertForbidden();
        $this->get(DigitalFileStorage::orderFileLink(orderDetailId: $this->orderDetail->id, isPreview: true))->assertOk();
        $this->get(URL::temporarySignedRoute('digital-product-download-file', now()->addMinutes(5), ['id' => $this->orderDetail->id]).'&preview=1')->assertForbidden();
    }

    public function test_a_row_still_labelled_public_downloads_its_file_after_the_file_moved(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachAfterSellFile(fileName: $fileName, storageType: DigitalFileStorage::TYPE_PUBLIC);
        Order::query()->whereKey($this->orderDetail->order_id)->update(['payment_status' => 'paid']);

        $this->get(DigitalFileStorage::orderFileLink(orderDetailId: $this->orderDetail->id))->assertOk();
    }

    public function test_the_move_command_moves_public_files_and_rows_to_private_storage_once(): void
    {
        $productFile = $this->storePublicFile();
        $afterSellFile = $this->storePublicFile();
        $variationFile = $this->storePublicFile();
        $this->attachProductFile(fileName: $productFile, storageType: DigitalFileStorage::TYPE_PUBLIC);
        $variation = $this->createVariation(fileName: $variationFile, storageType: DigitalFileStorage::TYPE_PUBLIC);
        $this->attachAfterSellFile(fileName: $afterSellFile, storageType: DigitalFileStorage::TYPE_PUBLIC);
        $snapshotLine = $this->createReadySnapshotLine(fileName: $productFile);

        $this->artisan('digital-files:move-to-private', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists(self::DIRECTORY.$productFile);

        $this->artisan('digital-files:move-to-private')->assertSuccessful();
        $this->artisan('digital-files:move-to-private')->assertSuccessful();

        foreach ([$productFile, $afterSellFile, $variationFile] as $fileName) {
            Storage::disk('public')->assertMissing(self::DIRECTORY.$fileName);
            Storage::disk('digital')->assertExists(self::DIRECTORY.$fileName);
        }

        $this->assertSame(DigitalFileStorage::TYPE_PRIVATE, DB::table('products_retail')->where('product_id', $this->product->id)->value('digital_file_ready_storage_type'));
        $this->assertSame(DigitalFileStorage::TYPE_PRIVATE, $this->storageValue(dataType: DigitalProductVariation::class, dataId: $variation->id, key: 'file'));
        $this->assertSame(DigitalFileStorage::TYPE_PRIVATE, $this->storageValue(dataType: OrderDetail::class, dataId: $this->orderDetail->id, key: 'digital_file_after_sell'));
        $this->assertSame(DigitalFileStorage::TYPE_PRIVATE, json_decode((string) DB::table('order_details')->where('id', $snapshotLine)->value('product_details'), true)['storage_path']);
    }

    public function test_the_customer_api_download_streams_the_private_file(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachAfterSellFile(fileName: $fileName);
        $order = Order::query()->findOrFail($this->orderDetail->order_id);
        $order->forceFill(['payment_status' => 'paid', 'is_guest' => 0])->save();
        $customer = $this->requireFixture($order->customer, 'order customer');

        $this->get('api/v6/customer/order-items/'.$this->orderDetail->id.'/download', $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename='.$fileName);
    }

    public function test_the_pos_download_page_hands_out_no_signed_link_and_uses_the_otp_flow(): void
    {
        $fileName = $this->storePrivateFile();
        $this->attachAfterSellFile(fileName: $fileName);
        $order = Order::query()->findOrFail($this->orderDetail->order_id);
        $order->forceFill(['payment_status' => 'paid', 'is_guest' => 0])->save();
        $customer = $this->requireFixture($order->customer, 'order customer');
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $view = app(DigitalProductDownloadController::class)->index(request: Request::create('/', 'GET', ['order_id' => $order->id, 'email' => $customer->email]));
        $viewData = json_encode($view->getData()['downloadableLines'] ?? null);

        $this->assertStringNotContainsString('signature=', (string) $viewData);
        $this->assertTrue($view->getData()['downloadableLines'][$this->orderDetail->id] ?? false);

        foreach ([
            'resources/themes/default/web-views/order/digital-product-download.blade.php' => 'action-digital-product-download-track-order',
            'resources/themes/theme_aster/theme-views/order/digital-product-download.blade.php' => 'digital-product-download-with-otp',
        ] as $template => $otpTrigger) {
            $source = (string) file_get_contents(base_path($template));

            $this->assertStringContainsString($otpTrigger, $source);
            $this->assertStringContainsString("route('digital-product-download', \$orderDetail->id)", $source);
            $this->assertStringNotContainsString('getDownloadFileUsingFileUrl', $source);
        }
    }

    private function assertLinkHidesTheFileName(string $link, string $path, string $fileName): void
    {
        $this->assertStringEndsWith($path, (string) parse_url($link, PHP_URL_PATH));
        $this->assertStringNotContainsString($fileName, $link);
        $this->assertStringContainsString('expires=', $link);
        $this->assertStringContainsString('signature=', $link);
    }

    private function storePrivateFile(string $extension = 'pdf'): string
    {
        $fileName = 'private-'.Str::lower(Str::random(10)).'.'.$extension;
        Storage::disk('digital')->put(self::DIRECTORY.$fileName, 'digital content');

        return $fileName;
    }

    private function storePublicFile(): string
    {
        $fileName = 'public-'.Str::lower(Str::random(10)).'.pdf';
        Storage::disk('public')->put(self::DIRECTORY.$fileName, 'digital content');

        return $fileName;
    }

    private function attachProductFile(string $fileName, string $storageType): void
    {
        DB::table('products_retail')->updateOrInsert(
            ['product_id' => $this->product->id],
            ['digital_product_type' => 'ready_product', 'digital_file_ready' => $fileName, 'digital_file_ready_storage_type' => $storageType],
        );
    }

    private function createVariation(string $fileName, string $storageType = DigitalFileStorage::TYPE_PRIVATE): DigitalProductVariation
    {
        $variation = DigitalProductVariation::query()->create(['product_id' => $this->product->id, 'variant_key' => 'pdf-'.Str::random(4), 'price' => 10, 'file' => $fileName]);
        DB::table('storages')->where(['data_type' => DigitalProductVariation::class, 'data_id' => $variation->id, 'key' => 'file'])->update(['value' => $storageType]);

        return $variation;
    }

    private function attachAfterSellFile(string $fileName, string $storageType = DigitalFileStorage::TYPE_PRIVATE): void
    {
        OrderDetail::query()->whereKey($this->orderDetail->id)->update([
            'digital_file_after_sell' => $fileName,
            'product_details' => json_encode(['digital_product_type' => 'ready_after_sell']),
        ]);
        DB::table('storages')->updateOrInsert(
            ['data_type' => OrderDetail::class, 'data_id' => $this->orderDetail->id, 'key' => 'digital_file_after_sell'],
            ['value' => $storageType, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function createReadySnapshotLine(string $fileName): int
    {
        $line = OrderDetail::query()->whereKeyNot($this->orderDetail->id)->orderBy('id')->firstOrFail();
        OrderDetail::query()->whereKey($line->id)->update([
            'product_details' => json_encode(['digital_product_type' => 'ready_product', 'digital_file_ready' => $fileName, 'storage_path' => DigitalFileStorage::TYPE_PUBLIC]),
        ]);

        return $line->id;
    }

    private function storageValue(string $dataType, int $dataId, string $key): ?string
    {
        return DB::table('storages')->where(['data_type' => $dataType, 'data_id' => $dataId, 'key' => $key])->value('value');
    }
}
