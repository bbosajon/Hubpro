<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorProductOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OWNER_SELLER = 'seller';

    private const OWNER_ADMIN = 'admin';

    private const DIGITAL_FILE = 'ownership-check.zip';

    private const APPROVED = 'approved';

    private const STARTING_STOCK = 10;

    private Seller $owner;

    private Seller $attacker;

    private Product $product;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $approvedSellerIds = Seller::query()->where('status', self::APPROVED)->pluck('id');

        $this->product = $this->requireFixture(
            Product::query()->where('added_by', self::OWNER_SELLER)->whereIn('user_id', $approvedSellerIds)->orderBy('id')->first(),
            'product owned by an approved vendor',
        );
        $this->owner = Seller::query()->findOrFail($this->product->user_id);
        $this->attacker = $this->requireFixture(
            Seller::query()->where('status', self::APPROVED)->whereKeyNot($this->owner->id)->orderBy('id')->first(),
            'second approved vendor',
        );

        Product::query()->whereKey($this->product->id)->update(['status' => 1, 'request_status' => 1, 'current_stock' => self::STARTING_STOCK]);
    }

    public function test_a_vendor_cannot_switch_off_another_vendors_product(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->postJson(route('vendor.retail.products.status-update'), ['id' => $this->product->id, 'status' => 0])
            ->assertNotFound();

        $this->assertSame(1, $this->productColumn('status'));
    }

    public function test_a_vendor_cannot_change_another_vendors_stock(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->post(route('vendor.retail.products.update-quantity'), ['product_id' => $this->product->id, 'current_stock' => 0])
            ->assertNotFound();

        $this->assertSame(self::STARTING_STOCK, $this->productColumn('current_stock'));
    }

    public function test_a_vendor_cannot_delete_another_vendors_preview_file(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->postJson(route('vendor.retail.products.delete-preview-file'), ['product_id' => $this->product->id])
            ->assertNotFound();
    }

    public function test_a_vendor_cannot_read_another_vendors_variations(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->getJson(route('vendor.retail.products.get-variations', ['id' => $this->product->id]))
            ->assertNotFound();
    }

    public function test_a_vendor_cannot_print_another_vendors_barcode(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->get(route('vendor.retail.products.barcode', ['id' => $this->product->id]))
            ->assertNotFound();
    }

    public function test_a_vendor_cannot_delete_another_vendors_product(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->delete(route('vendor.retail.products.delete', ['id' => $this->product->id]));

        $this->assertTrue(Product::query()->whereKey($this->product->id)->exists());
    }

    public function test_a_vendor_cannot_delete_another_vendors_digital_variation_file(): void
    {
        $variationId = DB::table('digital_product_variations')->insertGetId([
            'product_id' => $this->product->id,
            'variant_key' => 'ownership-check',
            'file' => self::DIGITAL_FILE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->attacker, 'seller')
            ->postJson(route('vendor.retail.products.digital-variation-file-delete'), ['product_id' => $this->product->id, 'variant_key' => 'ownership-check'])
            ->assertNotFound();

        $this->assertSame(self::DIGITAL_FILE, DB::table('digital_product_variations')->where('id', $variationId)->value('file'));
    }

    public function test_a_vendor_cannot_reach_an_admin_product_sharing_their_id(): void
    {
        $adminProduct = $this->requireFixture(
            Product::query()->where('added_by', self::OWNER_ADMIN)->orderBy('id')->first(),
            'admin-added product',
        );
        Product::query()->whereKey($adminProduct->id)->update(['user_id' => $this->owner->id]);

        $vendor = $this->actingAs($this->owner, 'seller');

        $vendor->getJson(route('vendor.retail.products.get-variations', ['id' => $adminProduct->id]))->assertNotFound();
        $vendor->get(route('vendor.retail.products.barcode', ['id' => $adminProduct->id]))->assertNotFound();
        $vendor->delete(route('vendor.retail.products.delete', ['id' => $adminProduct->id]));

        $this->assertTrue(Product::query()->whereKey($adminProduct->id)->exists());
    }

    public function test_a_vendor_cannot_view_another_vendors_product(): void
    {
        $this->actingAs($this->attacker, 'seller')
            ->get(route('vendor.retail.products.view', ['id' => $this->product->id]))
            ->assertNotFound();
    }

    public function test_a_vendor_cannot_view_an_admin_product_sharing_their_id(): void
    {
        $adminProduct = $this->requireFixture(
            Product::query()->where('added_by', self::OWNER_ADMIN)->orderBy('id')->first(),
            'admin-added product',
        );
        Product::query()->whereKey($adminProduct->id)->update(['user_id' => $this->owner->id]);

        $this->actingAs($this->owner, 'seller')
            ->get(route('vendor.retail.products.view', ['id' => $adminProduct->id]))
            ->assertNotFound();
    }

    public function test_a_vendor_can_still_view_their_own_product(): void
    {
        $this->actingAs($this->owner, 'seller')
            ->get(route('vendor.retail.products.view', ['id' => $this->product->id]))
            ->assertOk();
    }

    public function test_a_vendor_can_still_read_their_own_variations(): void
    {
        $this->actingAs($this->owner, 'seller')
            ->getJson(route('vendor.retail.products.get-variations', ['id' => $this->product->id]))
            ->assertOk()
            ->assertJsonStructure(['view']);
    }

    public function test_a_vendor_can_still_switch_off_their_own_product(): void
    {
        $this->actingAs($this->owner, 'seller')
            ->postJson(route('vendor.retail.products.status-update'), ['id' => $this->product->id, 'status' => 0])
            ->assertOk()
            ->assertJson(['success' => 1]);

        $this->assertSame(0, $this->productColumn('status'));
    }

    private function productColumn(string $column): int
    {
        return (int) Product::query()->whereKey($this->product->id)->value($column);
    }
}
