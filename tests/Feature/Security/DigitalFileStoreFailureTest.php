<?php

namespace Tests\Feature\Security;

use App\Exceptions\DigitalFileNotStoredException;
use App\Http\Controllers\Admin\Product\ProductController as AdminProductController;
use App\Http\Controllers\Vendor\Product\ProductController as VendorProductController;
use App\Http\Requests\Shared\Product\AddRequest;
use App\Http\Requests\Shared\Product\UpdateRequest;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Services\New\StorageService;
use App\Utils\DigitalFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DigitalFileStoreFailureTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FORM_INPUT = ['name' => ['en' => 'Kept product name'], 'product_type' => 'digital', 'digital_product_type' => 'ready_product'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        Storage::fake('digital');
    }

    public function test_a_failed_private_write_on_the_admin_add_and_update_keeps_the_form_and_shows_a_toast(): void
    {
        $this->actingAs($this->requireFixture(Admin::query()->find(1), 'admin'), 'admin');
        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $this->failingProductService(product: $product);
        $controller = $this->app->make(AdminProductController::class);

        $this->assertKeptForm(response: $controller->add(request: $this->formRequest(AddRequest::class)));
        $this->assertKeptForm(response: $controller->update(request: $this->formRequest(UpdateRequest::class), id: $product->id));
    }

    public function test_a_failed_private_write_on_the_vendor_add_and_update_keeps_the_form_and_shows_a_toast(): void
    {
        $this->actingAs($this->requireFixture(Seller::query()->orderBy('id')->first(), 'seller'), 'seller');
        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $this->failingProductService(product: $product);
        $controller = $this->app->make(VendorProductController::class);

        $this->assertKeptForm(response: $controller->add(request: $this->formRequest(AddRequest::class)));
        $this->assertKeptForm(response: $controller->update(request: $this->formRequest(UpdateRequest::class), id: $product->id));
    }

    private function failingProductService(Product $product): void
    {
        $service = Mockery::mock(ProductRetailService::class)->makePartial();
        $service->shouldReceive('create')->andThrow(new DigitalFileNotStoredException(DigitalFileStorage::REASON_NOT_STORED));
        $service->shouldReceive('update')->andThrow(new DigitalFileNotStoredException(DigitalFileStorage::REASON_NOT_STORED));
        $service->shouldReceive('findUnscoped')->andReturn($product);
        $service->shouldReceive('findBy')->andReturn($product);
        $this->app->instance(ProductRetailService::class, $service);
    }

    private function formRequest(string $requestClass): Request
    {
        $request = $requestClass::createFrom(
            Request::create('/products', 'POST', self::FORM_INPUT),
            new $requestClass(productService: $this->app->make(ProductRetailService::class), storageService: $this->app->make(StorageService::class)),
        );
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        return $request;
    }

    private function assertKeptForm(mixed $response): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('Kept product name', session()->getOldInput('name.en'));
        $this->assertStringContainsString(
            translate('The file could not be saved. Please try again.'),
            (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE),
        );
    }
}
