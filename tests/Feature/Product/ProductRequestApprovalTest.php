<?php

namespace Tests\Feature\Product;

use App\Events\ProductRequestStatusUpdateEvent;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ProductRequestApprovalTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_approving_a_denied_vendor_product_approves_it_in_one_step(): void
    {
        $product = $this->sellerProduct(requestStatus: ProductRetailService::REQUEST_STATUS_DENIED);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/products/approve-status', ['id' => $product->id])
            ->assertOk()
            ->assertJsonMissingPath('error');

        $this->assertSame(ProductRetailService::REQUEST_STATUS_APPROVED, (int) $product->refresh()->request_status);
    }

    public function test_the_product_view_offers_approve_for_a_denied_vendor_product(): void
    {
        $this->applyHttpViewSettings();
        $product = $this->sellerProduct(requestStatus: ProductRetailService::REQUEST_STATUS_DENIED);

        $this->actingAs($this->admin(), 'admin')
            ->get('admin/retail/products/view/seller/'.$product->id)
            ->assertOk()
            ->assertSee('update-status" data-id="'.$product->id.'"', false);

        DB::table('products')->where('id', $product->id)->update(['request_status' => ProductRetailService::REQUEST_STATUS_APPROVED]);

        $this->actingAs($this->admin(), 'admin')
            ->get('admin/retail/products/view/seller/'.$product->id)
            ->assertOk()
            ->assertDontSee('update-status" data-id="'.$product->id.'"', false);
    }

    public function test_the_wholesale_product_view_offers_approve_for_a_denied_vendor_product(): void
    {
        $this->applyHttpViewSettings();
        $product = Product::query()->withoutGlobalScopes()
            ->where('business_module', 'wholesale')
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no wholesale seller product.');
        }

        DB::table('products')->where('id', $product->id)->update(['request_status' => ProductRetailService::REQUEST_STATUS_DENIED]);

        $this->actingAs($this->admin(), 'admin')
            ->get('admin/wholesale/products/view/overview/'.$product->id)
            ->assertOk()
            ->assertSee('wholesale-product-approve', false);
    }

    public function test_approving_an_approved_vendor_product_keeps_it_approved(): void
    {
        $product = $this->sellerProduct(requestStatus: ProductRetailService::REQUEST_STATUS_APPROVED);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/products/approve-status', ['id' => $product->id])
            ->assertOk();

        $this->assertSame(ProductRetailService::REQUEST_STATUS_APPROVED, (int) $product->refresh()->request_status);
    }

    public function test_approve_and_deny_push_carries_the_product_id(): void
    {
        Event::fake([ProductRequestStatusUpdateEvent::class]);

        $product = $this->sellerProduct(requestStatus: ProductRetailService::REQUEST_STATUS_PENDING);
        DB::table('sellers')->where('id', $product->user_id)->update(['cm_firebase_token' => 'test-token']);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/products/approve-status', ['id' => $product->id])
            ->assertOk();

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/products/deny?id='.$product->id, ['denied_note' => 'Blurry images'])
            ->assertOk();

        Event::assertDispatched(
            ProductRequestStatusUpdateEvent::class,
            fn (ProductRequestStatusUpdateEvent $event): bool => $event->key === 'product_request_approved_message' && $event->productId === (int) $product->id,
        );
        Event::assertDispatched(
            ProductRequestStatusUpdateEvent::class,
            fn (ProductRequestStatusUpdateEvent $event): bool => $event->key === 'product_request_rejected_message' && $event->productId === (int) $product->id,
        );
    }

    public function test_approve_deny_and_delete_answer_not_found_for_an_unknown_product(): void
    {
        $unknownId = (int) Product::query()->withoutGlobalScopes()->max('id') + 1000;
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->postJson('admin/retail/products/approve-status', ['id' => $unknownId])
            ->assertOk()
            ->assertJsonPath('error', translate('Product not found'));

        $this->actingAs($admin, 'admin')
            ->postJson('admin/retail/products/deny?id='.$unknownId, ['denied_note' => 'Missing'])
            ->assertOk()
            ->assertJsonPath('error', translate('Product not found'));

        $this->actingAs($admin, 'admin')
            ->from('admin/retail/products/list/in-house')
            ->delete('admin/retail/products/delete/'.$unknownId)
            ->assertRedirect('admin/retail/products/list/in-house');
    }

    private function sellerProduct(int $requestStatus): Product
    {
        $seller = Seller::query()->where('status', 'approved')->first();

        if ($seller === null) {
            $this->markTestSkipped('Test database has no approved seller.');
        }

        $product = Product::query()->withoutGlobalScopes()
            ->where('business_module', 'retail')
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->where('user_id', $seller->id)
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no retail seller product.');
        }

        DB::table('products')->where('id', $product->id)->update(['request_status' => $requestStatus]);

        return $product->refresh();
    }

    private function admin(): Admin
    {
        return Admin::query()->orderBy('id')->firstOrFail();
    }
}
