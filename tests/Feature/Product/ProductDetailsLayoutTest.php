<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ProductDetailsLayoutTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DENIED_NOTE = 'It is a long established fact that a reader will be distracted by the readable content of a page whe';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_product_details_keep_every_general_information_value_beside_its_label_and_show_the_whole_denied_note(): void
    {
        $product = $this->deniedVendorProduct();
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'a master admin');

        $content = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.products.view', ['addedBy' => 'vendor', 'id' => $product->id]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<div class="flex-nowrap">\s*<span class="key">Category<\/span>\s*<span>:<\/span>\s*<span class="value text-break">/', $content);
        $this->assertDoesNotMatchRegularExpression('/<div>\s*<span class="key[^"]*">/', $this->generalInformationBlock(content: $content));
        $this->assertMatchesRegularExpression('/<div class="[^"]*max-w-500 [^"]*text-break">\s*<span[^>]*>\s*<span class="text-danger"> Denied Note:<\/span>\s*'.preg_quote(self::DENIED_NOTE, '/').'/', $content);
    }

    #[Test]
    public function the_vendor_product_details_keep_every_general_information_value_beside_its_label(): void
    {
        $product = $this->deniedVendorProduct();
        $seller = $this->requireFixture(Seller::query()->find($product->user_id), 'the product owner');

        $content = $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.retail.products.view', ['id' => $product->id]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<div class="flex-nowrap">\s*<span class="key text-nowrap fs-12">Category<\/span>\s*<span>:<\/span>\s*<span class="value text-break fs-12 text-dark">/', $content);
        $this->assertDoesNotMatchRegularExpression('/<div>\s*<span\s+class="key[^"]*">/', $this->generalInformationBlock(content: $content));
    }

    private function deniedVendorProduct(): Product
    {
        $product = $this->requireFixture(
            Product::query()
                ->businessModule(BusinessModule::RETAIL)
                ->where('added_by', ProductService::ADDED_BY_SELLER)
                ->whereHas('category')
                ->whereIn('user_id', Seller::query()->where('status', 'approved')->select('id'))
                ->orderBy('id')
                ->first(),
            'a retail vendor product with a category',
        );

        $product->update(['request_status' => ProductService::REQUEST_STATUS_DENIED, 'status' => 0, 'denied_note' => self::DENIED_NOTE]);

        return $product->refresh();
    }

    private function generalInformationBlock(string $content): string
    {
        $start = strpos($content, 'General Information');
        $end = strpos($content, 'Price Information', (int) $start);

        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($content, $start, $end - $start);
    }
}
