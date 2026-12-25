<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class ProductDetailSidebarTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function an_in_house_product_detail_highlights_the_catalog_product_list(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN);

        foreach (['admin.wholesale.products.view.overview', 'admin.wholesale.products.view.faq-review'] as $routeName) {
            $response = $this->getAsAdmin(url: route($routeName, $product->id))
                ->assertViewHas('wholesaleSidebarActiveUrl', route('admin.wholesale.products.list'));

            $this->assertSame(['wholesale-product-list'], $this->getActiveItems(response: $response, prefix: 'wholesale-'));
        }
    }

    #[Test]
    public function a_vendor_product_detail_highlights_the_vendor_list_of_its_request_status(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        $expectedStatuses = [
            ProductWholesaleService::REQUEST_STATUS_PENDING => ProductWholesaleService::REQUEST_STATE_NEW,
            ProductWholesaleService::REQUEST_STATUS_APPROVED => ProductWholesaleService::REQUEST_STATE_APPROVED,
            ProductWholesaleService::REQUEST_STATUS_DENIED => ProductWholesaleService::REQUEST_STATE_DENIED,
        ];

        foreach ($expectedStatuses as $requestStatus => $listStatus) {
            Product::query()->whereKey($product->id)->update(['request_status' => $requestStatus]);

            $response = $this->getAsAdmin(url: route('admin.wholesale.products.view.overview', $product->id))
                ->assertViewHas('wholesaleSidebarActiveUrl', route('admin.wholesale.products.vendor-list', [$listStatus]));

            $this->assertSame(['wholesale-vendor-'.$listStatus], $this->getActiveItems(response: $response, prefix: 'wholesale-'));
        }
    }

    #[Test]
    public function the_product_edit_page_highlights_the_list_the_product_belongs_to(): void
    {
        $inHouseProduct = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN);
        $vendorProduct = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        Product::query()->whereKey($vendorProduct->id)->update(['request_status' => ProductWholesaleService::REQUEST_STATUS_APPROVED]);

        $inHouseResponse = $this->getEditWizardAsAdmin(productId: $inHouseProduct->id);
        $vendorResponse = $this->getEditWizardAsAdmin(productId: $vendorProduct->id);

        $this->assertSame(['wholesale-product-list'], $this->getActiveItems(response: $inHouseResponse, prefix: 'wholesale-'));
        $this->assertSame(['wholesale-vendor-'.ProductWholesaleService::REQUEST_STATE_APPROVED], $this->getActiveItems(response: $vendorResponse, prefix: 'wholesale-'));
    }

    #[Test]
    public function a_vendor_panel_product_detail_highlights_the_product_list(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'product vendor');

        $this->applyHttpViewSettings();

        foreach (['vendor.wholesale.products.view.overview', 'vendor.wholesale.products.view.faq-review'] as $routeName) {
            $response = $this->actingAs($seller, 'seller')
                ->withSession(['local' => 'en'])
                ->get(route($routeName, $product->id))
                ->assertOk();

            $this->assertSame(['v-wholesale-products-all'], $this->getActiveItems(response: $response, prefix: 'v-wholesale-'));
        }
    }

    private function getAsAdmin(string $url): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get($url)
            ->assertOk();
    }

    private function getEditWizardAsAdmin(int $productId): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        $this->applyHttpViewSettings();

        $wizardUrl = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.wholesale.products.edit', $productId))
            ->assertRedirect()
            ->headers->get('Location');

        return $this->getAsAdmin(url: $wizardUrl);
    }

    private function getActiveItems(TestResponse $response, string $prefix): array
    {
        preg_match_all('/class="v2-nav-item v2-is-active"\s+data-item="('.preg_quote($prefix, '/').'[^"]+)"/', $response->getContent(), $matches);

        return $matches[1];
    }

    private function wholesaleProduct(string $addedBy): Product
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('added_by', $addedBy)
                ->whereHas('wholesaleDetail')
                ->orderBy('id')
                ->first(),
            'wholesale product added by '.$addedBy,
        );
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
