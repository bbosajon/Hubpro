<?php

namespace Tests\Feature\Security;

use App\Events\DigitalProductFileReleasedEvent;
use App\Http\Requests\Shared\Product\AddRequest;
use App\Http\Resources\V6\Customer\CartItemResource;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Services\New\StorageService;
use App\Utils\DigitalFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DigitalFileOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DIRECTORY = 'product/digital-product/';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        Storage::fake('digital');
        config(['filesystems.storage_default' => 'public']);
    }

    public function test_a_vendor_cannot_attach_another_vendors_uploaded_file_and_the_file_is_kept(): void
    {
        [$owner, $intruder] = $this->twoSellers();
        $fileName = $this->uploadFor(seller: $owner);

        $errors = $this->errorsFor(seller: $intruder, payload: ['existing_digital_file_ready' => $fileName, 'existing_digital_files' => ['pdf' => $fileName]]);

        $this->assertArrayHasKey('existing_digital_file_ready', $errors);
        $this->assertArrayHasKey('existing_digital_files.pdf', $errors);
        Storage::disk('digital')->assertExists(self::DIRECTORY.$fileName);
        $this->assertFalse(DB::table('products_retail')->where('digital_file_ready', $fileName)->exists());
    }

    public function test_a_v6_digital_file_ready_name_is_checked_the_same_way(): void
    {
        [$owner, $intruder] = $this->twoSellers();
        $fileName = $this->uploadFor(seller: $owner);

        $this->assertArrayHasKey('existing_digital_file_ready', $this->errorsFor(seller: $intruder, payload: ['digital_file_ready' => $fileName]));
        $this->assertArrayNotHasKey('existing_digital_file_ready', $this->errorsFor(seller: $owner, payload: ['digital_file_ready' => $fileName]));
    }

    public function test_the_owner_may_reuse_an_uploaded_file_and_a_file_already_on_their_product(): void
    {
        [$owner] = $this->twoSellers();
        $uploaded = $this->uploadFor(seller: $owner);
        $attached = 'attached-'.Str::lower(Str::random(8)).'.pdf';
        $product = $this->sellerProduct(seller: $owner);
        DB::table('products_retail')->updateOrInsert(['product_id' => $product->id], ['digital_product_type' => 'ready_product', 'digital_file_ready' => $attached]);

        $errors = $this->errorsFor(seller: $owner, payload: ['existing_digital_file_ready' => $uploaded, 'existing_digital_files' => ['pdf' => $attached]]);

        $this->assertArrayNotHasKey('existing_digital_file_ready', $errors);
        $this->assertArrayNotHasKey('existing_digital_files.pdf', $errors);
    }

    public function test_a_released_file_another_product_or_a_paid_order_still_uses_is_kept(): void
    {
        [$owner, $other] = $this->twoSellers();
        $product = $this->sellerProduct(seller: $owner);
        $otherProduct = $this->sellerProduct(seller: $other, exceptId: $product->id);
        $sharedFile = $this->storeFile();
        $orderedFile = $this->storeFile();
        $freeFile = $this->storeFile();
        DB::table('products_retail')->updateOrInsert(['product_id' => $otherProduct->id], ['digital_product_type' => 'ready_product', 'digital_file_ready' => $sharedFile]);
        $this->paidOrderLineFor(productId: $product->id, fileName: $orderedFile);

        foreach ([$sharedFile, $orderedFile, $freeFile] as $fileName) {
            event(new DigitalProductFileReleasedEvent(fileName: $fileName, productId: $product->id));
        }

        Storage::disk('digital')->assertExists(self::DIRECTORY.$sharedFile);
        Storage::disk('digital')->assertExists(self::DIRECTORY.$orderedFile);
        Storage::disk('digital')->assertMissing(self::DIRECTORY.$freeFile);
    }

    public function test_a_released_file_registered_to_another_vendor_is_kept(): void
    {
        [$owner, $other] = $this->twoSellers();
        $product = $this->sellerProduct(seller: $owner);
        $fileName = $this->uploadFor(seller: $other);

        event(new DigitalProductFileReleasedEvent(fileName: $fileName, productId: $product->id));

        Storage::disk('digital')->assertExists(self::DIRECTORY.$fileName);
    }

    public function test_the_cart_payload_carries_no_digital_file_name(): void
    {
        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $fileName = 'cart-secret-'.Str::lower(Str::random(8)).'.pdf';
        DB::table('products_retail')->updateOrInsert(['product_id' => $product->id], ['digital_product_type' => 'ready_product', 'digital_file_ready' => $fileName]);
        $cart = new Cart(['product_id' => $product->id, 'quantity' => 1]);
        $cart->setRelation('product', Product::query()->withoutGlobalScopes()->with('retailDetail')->findOrFail($product->id));

        $payload = json_encode((new CartItemResource($cart))->resolve(request()));

        $this->assertStringNotContainsString($fileName, (string) $payload);
        $this->assertStringNotContainsString('digital_file_ready_full_url', (string) $payload);
        $this->assertArrayNotHasKey('digital_file_ready_full_url', Product::query()->withoutGlobalScopes()->findOrFail($product->id)->toArray());
    }

    public function test_a_failed_private_write_fails_the_upload_instead_of_storing_a_name(): void
    {
        $failingDisk = Mockery::mock(Storage::disk('digital'))->makePartial();
        $failingDisk->shouldReceive('put')->andReturnFalse();
        Storage::set('digital', $failingDisk);

        $this->assertNull(app(ProductRetailService::class)->storeDigitalFile(file: UploadedFile::fake()->createWithContent('book.pdf', 'pdf')));
    }

    public function test_a_move_whose_copy_cannot_be_written_keeps_the_public_file_and_reports_a_failure(): void
    {
        Storage::disk('public')->put(self::DIRECTORY.'stuck.pdf', 'bytes');
        $failingDisk = Mockery::mock(Storage::disk('digital'))->makePartial();
        $failingDisk->shouldReceive('writeStream')->andReturnFalse();
        Storage::set('digital', $failingDisk);

        $this->assertSame(DigitalFileStorage::MOVE_FAILED, DigitalFileStorage::moveToPrivate(path: self::DIRECTORY.'stuck.pdf', sourceType: DigitalFileStorage::TYPE_PUBLIC));
        Storage::disk('public')->assertExists(self::DIRECTORY.'stuck.pdf');
    }

    private function twoSellers(): array
    {
        $sellers = Seller::query()->orderBy('id')->limit(2)->get();

        if ($sellers->count() < 2) {
            $this->markTestSkipped('Two sellers are needed.');
        }

        return [$sellers[0], $sellers[1]];
    }

    private function uploadFor(Seller $seller): string
    {
        $fileName = $this->storeFile();
        app(StorageService::class)->recordDigitalFileOwner(fileName: $fileName, ownerType: StorageService::OWNER_SELLER, ownerId: (int) $seller->id, storageType: DigitalFileStorage::TYPE_PRIVATE);

        return $fileName;
    }

    private function storeFile(): string
    {
        $fileName = 'owned-'.Str::lower(Str::random(10)).'.pdf';
        Storage::disk('digital')->put(self::DIRECTORY.$fileName, 'digital content');

        return $fileName;
    }

    private function sellerProduct(Seller $seller, ?int $exceptId = null): Product
    {
        $product = Product::query()->withoutGlobalScopes()->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))->orderBy('id')->firstOrFail();
        DB::table('products')->where('id', $product->id)->update(['added_by' => 'seller', 'user_id' => $seller->id]);

        return $product;
    }

    private function paidOrderLineFor(int $productId, string $fileName): void
    {
        $line = OrderDetail::query()->orderBy('id')->firstOrFail();
        OrderDetail::query()->whereKey($line->id)->update([
            'product_id' => $productId,
            'product_details' => json_encode(['digital_product_type' => 'ready_product', 'digital_file_ready' => $fileName, 'storage_path' => DigitalFileStorage::TYPE_PRIVATE]),
        ]);
        Order::query()->whereKey($line->order_id)->update(['payment_status' => 'paid']);
    }

    private function errorsFor(Seller $seller, array $payload): array
    {
        $request = AddRequest::createFrom(
            Request::create('/api/v6/seller/products', 'POST', ['product_type' => 'digital', 'digital_product_type' => 'ready_product', ...$payload]),
            new AddRequest(productService: $this->app->make(ProductRetailService::class), storageService: $this->app->make(StorageService::class)),
        );
        $request->attributes->set('seller', $seller);
        $request->setContainer($this->app)->setRedirector($this->app->make(Redirector::class));

        try {
            $request->validateResolved();
        } catch (ValidationException $exception) {
            return $exception->errors();
        } catch (HttpResponseException $exception) {
            return collect($exception->getResponse()->getData(true)['errors'] ?? [])->keyBy('error_code')->all();
        }

        return [];
    }
}
