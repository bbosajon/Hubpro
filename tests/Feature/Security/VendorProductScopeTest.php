<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorProductScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const APPROVED = 'approved';

    private const OWNER_SELLER = 'seller';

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
    }

    public function test_a_vendor_cannot_delete_another_vendors_restock_request(): void
    {
        $restockId = $this->createRestock();

        $this->actingAs($this->attacker, 'seller')
            ->delete(route('vendor.retail.products.restock-delete', ['id' => $restockId]))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ToastMagic::SESSION_KEY);

        $this->assertTrue(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    public function test_a_vendor_can_delete_their_own_restock_request(): void
    {
        $restockId = $this->createRestock();

        $this->actingAs($this->owner, 'seller')
            ->delete(route('vendor.retail.products.restock-delete', ['id' => $restockId]));

        $this->assertFalse(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    public function test_a_vendor_cannot_open_a_notification_meant_for_customers(): void
    {
        $notificationId = $this->createNotification(sentTo: 'customer');

        $this->actingAs($this->owner, 'seller')
            ->postJson(route('vendor.retail.notification.index'), ['id' => $notificationId])
            ->assertNotFound();
    }

    public function test_a_vendor_can_open_a_notification_meant_for_vendors(): void
    {
        $notificationId = $this->createNotification(sentTo: 'seller');

        $this->actingAs($this->owner, 'seller')
            ->postJson(route('vendor.retail.notification.index'), ['id' => $notificationId])
            ->assertOk()
            ->assertJsonStructure(['notification_count', 'view']);
    }

    public function test_a_vendor_cannot_read_another_vendors_order_status_history(): void
    {
        $order = $this->createOrderHistory();

        $this->actingAs($this->attacker, 'seller')
            ->get(route('vendor.delivery-man.wallet.order-status-history', ['order' => $order->id]))
            ->assertNotFound();
    }

    public function test_a_vendor_can_read_their_own_order_status_history(): void
    {
        $order = $this->createOrderHistory();

        $this->actingAs($this->owner, 'seller')
            ->get(route('vendor.delivery-man.wallet.order-status-history', ['order' => $order->id]))
            ->assertOk();
    }

    private function createRestock(): int
    {
        return DB::table('restock_products')->insertGetId([
            'product_id' => $this->product->id,
            'variant' => 'scope-check',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createNotification(string $sentTo): int
    {
        return DB::table('notifications')->insertGetId([
            'sent_by' => 'admin',
            'sent_to' => $sentTo,
            'business_module' => 'retail',
            'title' => 'Scope check',
            'description' => 'Scope check',
            'notification_count' => 1,
            'status' => 1,
            'created_at' => now()->addMinute(),
            'updated_at' => now()->addMinute(),
        ]);
    }

    private function createOrderHistory(): Order
    {
        $order = $this->requireFixture(
            Order::query()->where('seller_is', self::OWNER_SELLER)->where('seller_id', $this->owner->id)->orderBy('id')->first(),
            'order of the product owner',
        );

        DB::table('order_status_histories')->insert([
            'order_id' => $order->id,
            'user_id' => $this->owner->id,
            'user_type' => self::OWNER_SELLER,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }
}
