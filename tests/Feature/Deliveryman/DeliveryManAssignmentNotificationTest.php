<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Events\OrderStatusEvent;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Wholesale\app\Enums\OrderActor;
use Modules\Wholesale\app\Services\OrderService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class DeliveryManAssignmentNotificationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ASSIGNED_AT = '2026-01-02 03:04:05';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        Event::fake([OrderStatusEvent::class]);
    }

    public function test_assigning_the_same_retail_delivery_man_twice_from_the_admin_panel_notifies_once(): void
    {
        $rider = $this->createDeliveryMan();
        $otherRider = $this->createDeliveryMan();
        $order = $this->unassignedOrder(businessModule: BusinessModule::RETAIL, rider: $rider);
        $assign = fn (DeliveryMan $deliveryMan) => $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.orders.add-delivery-man', ['order_id' => $order->id, 'd_man_id' => $deliveryMan->id]))
            ->assertOk()
            ->assertJsonPath('status', true);

        $assign($rider);
        $this->stampAssignedAt(order: $order);
        $assign($rider);

        $this->assertSame(1, $this->assignNotificationCount(orderId: $order->id));
        $this->assertSame(self::ASSIGNED_AT, (string) DB::table('orders')->where('id', $order->id)->value('deliveryman_assigned_at'));

        $assign($otherRider);

        $this->assertSame(2, $this->assignNotificationCount(orderId: $order->id));
        $this->assertSame($otherRider->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
        $this->assertNotSame(self::ASSIGNED_AT, (string) DB::table('orders')->where('id', $order->id)->value('deliveryman_assigned_at'));
    }

    public function test_assigning_the_same_retail_delivery_man_twice_from_the_vendor_panel_notifies_once(): void
    {
        $seller = $this->approvedSeller();
        $rider = $this->createDeliveryMan(overrides: ['seller_id' => $seller->id]);
        $order = $this->unassignedOrder(businessModule: BusinessModule::RETAIL, rider: $rider, overrides: [
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'shipping_responsibility' => 'sellerwise_shipping',
        ]);

        foreach ([1, 2] as $attempt) {
            $this->actingAs($seller, 'seller')
                ->postJson(route('vendor.retail.orders.add-delivery-man', ['order_id' => $order->id, 'd_man_id' => $rider->id]))
                ->assertOk()
                ->assertJsonPath('status', true);
        }

        $this->assertSame(1, $this->assignNotificationCount(orderId: $order->id));
    }

    public function test_assigning_the_same_wholesale_delivery_man_twice_from_the_admin_panel_notifies_once(): void
    {
        $rider = $this->createDeliveryMan();
        $otherRider = $this->createDeliveryMan();
        $order = $this->unassignedOrder(businessModule: BusinessModule::WHOLESALE, rider: $rider);
        $assign = fn (DeliveryMan $deliveryMan) => $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.wholesale.orders.delivery-man'), ['id' => $order->id, 'delivery_man_id' => $deliveryMan->id])
            ->assertOk()
            ->assertJsonPath('status', 1);

        $assign($rider);
        $this->stampAssignedAt(order: $order);
        $assign($rider);

        $this->assertSame(1, $this->assignNotificationCount(orderId: $order->id));
        $this->assertSame(self::ASSIGNED_AT, (string) DB::table('orders')->where('id', $order->id)->value('deliveryman_assigned_at'));

        $assign($otherRider);

        $this->assertSame(2, $this->assignNotificationCount(orderId: $order->id));
    }

    public function test_the_wholesale_service_offers_no_assign_notification_when_the_delivery_man_is_unchanged(): void
    {
        $rider = $this->createDeliveryMan();
        $order = $this->unassignedOrder(businessModule: BusinessModule::WHOLESALE, rider: $rider);
        $orderService = app(OrderService::class);

        $firstAssignment = $orderService->assignDeliveryMan(orderId: $order->id, sellerId: null, deliveryManId: $rider->id);
        $repeatedAssignment = $orderService->assignDeliveryMan(orderId: $order->id, sellerId: null, deliveryManId: $rider->id);

        $this->assertTrue($orderService->isDeliveryManChanged(order: $firstAssignment));
        $this->assertSame($rider->id, (int) $firstAssignment->deliveryMan?->id);
        $this->assertFalse($orderService->isDeliveryManChanged(order: $repeatedAssignment));
        $this->assertSame([], $orderService->getDeliveryManAssignNotifications(order: $repeatedAssignment, actorType: OrderActor::ADMIN));
        $this->assertSame([], $orderService->getDeliveryManAssignNotifications(order: $repeatedAssignment, actorType: OrderActor::VENDOR));
    }

    private function unassignedOrder(string $businessModule, DeliveryMan $rider, array $overrides = []): Order
    {
        return $this->createDeliverymanOrder(deliveryMan: $rider, businessModule: $businessModule, overrides: [
            'delivery_man_id' => null,
            'deliveryman_assigned_at' => null,
            'order_status' => OrderService::STATUS_CONFIRMED,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'seller_is' => 'admin',
            'shipping_responsibility' => 'inhouse_shipping',
            ...$overrides,
        ]);
    }

    private function stampAssignedAt(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update(['deliveryman_assigned_at' => self::ASSIGNED_AT]);
    }

    private function assignNotificationCount(int $orderId): int
    {
        return Event::dispatched(OrderStatusEvent::class, fn (OrderStatusEvent $event): bool => $event->key === OrderService::NOTIFICATION_NEW_ORDER_ASSIGNED
            && $event->type === OrderService::NOTIFICATION_TYPE_DELIVERY_MAN
            && (int) $event->order['id'] === $orderId)->count();
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
