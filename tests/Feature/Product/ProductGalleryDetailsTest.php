<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class ProductGalleryDetailsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_vendor_cannot_open_another_vendors_retail_product_in_the_gallery(): void
    {
        [$seller, $otherSeller] = $this->sellers();
        $foreign = $this->product(sellerId: $otherSeller->id, businessModule: BusinessModule::RETAIL);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.products.product-gallery-details', ['id' => $foreign->id]))
            ->assertNotFound();
    }

    public function test_the_retail_vendor_gallery_rejects_a_non_numeric_id(): void
    {
        [$seller] = $this->sellers();

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.products.product-gallery-details', ['id' => 'abc']))
            ->assertNotFound();
    }

    public function test_a_vendor_opens_their_own_approved_retail_product_in_the_gallery(): void
    {
        [$seller] = $this->sellers();
        $own = $this->product(sellerId: $seller->id, businessModule: BusinessModule::RETAIL);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.products.product-gallery-details', ['id' => $own->id]))
            ->assertOk();
    }

    public function test_the_retail_gallery_does_not_serve_a_wholesale_product(): void
    {
        [$seller] = $this->sellers();
        $wholesale = $this->product(sellerId: $seller->id, businessModule: BusinessModule::WHOLESALE);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.products.product-gallery-details', ['id' => $wholesale->id]))
            ->assertNotFound();

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.retail.products.product-gallery-details', ['id' => $wholesale->id]))
            ->assertNotFound();
    }

    public function test_the_wholesale_gallery_does_not_serve_a_retail_product(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        [$seller] = $this->sellers();
        $retail = $this->product(sellerId: $seller->id, businessModule: BusinessModule::RETAIL);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.wholesale.products.product-gallery-details', ['id' => $retail->id]))
            ->assertNotFound();

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.wholesale.products.product-gallery-details', ['id' => $retail->id]))
            ->assertNotFound();
    }

    public function test_the_wholesale_vendor_gallery_rejects_another_vendors_product_and_a_non_numeric_id(): void
    {
        $this->skipUnlessWholesaleAddonPublished();

        [$seller, $otherSeller] = $this->sellers();
        $foreign = $this->product(sellerId: $otherSeller->id, businessModule: BusinessModule::WHOLESALE);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.wholesale.products.product-gallery-details', ['id' => $foreign->id]))
            ->assertNotFound();

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.wholesale.products.product-gallery-details', ['id' => 'abc']))
            ->assertNotFound();
    }

    private function sellers(): array
    {
        $sellers = Seller::query()->where('status', 'approved')->orderBy('id')->limit(2)->get();

        $this->requireFixture($sellers->count() === 2 ? true : null, 'two approved sellers');

        return $sellers->all();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function product(int $sellerId, string $businessModule): Product
    {
        $suffix = uniqid();

        return Product::query()->create([
            'business_module' => $businessModule,
            'added_by' => ProductRetailService::ADDED_BY_SELLER,
            'user_id' => $sellerId,
            'shop_id' => 0,
            'name' => 'Gallery '.$suffix,
            'slug' => 'gallery-'.$suffix,
            'code' => 'GAL'.$suffix,
            'category_id' => (int) DB::table('categories')->where('position', 0)->value('id'),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => 'Gallery '.$suffix,
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
        ]);
    }
}
