<?php

namespace Tests\Feature\Courier;

use App\Enums\BusinessModule;
use App\Listeners\CourierShipmentStatusListener;
use App\Services\New\OrderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Tests\TestCase;

class CourierShipmentStatusListenerTest extends TestCase
{
    use DatabaseTransactions;

    private const CONSIGNMENT = 'CN-LISTENER';

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(ShipmentStatusUpdated::class) || ! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }
    }

    public function test_a_later_status_moves_the_order_forward_once_when_replayed(): void
    {
        $orderId = $this->createOrder(orderStatus: OrderService::STATUS_PROCESSING);

        $this->deliver(orderId: $orderId, status: ShipmentStatus::OutForDelivery);
        $this->deliver(orderId: $orderId, status: ShipmentStatus::OutForDelivery);

        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $this->orderStatus(orderId: $orderId));
        $this->assertSame(1, $this->courierHistoryCount(orderId: $orderId));
    }

    public function test_a_status_another_worker_applied_after_the_order_was_read_is_not_recorded_twice(): void
    {
        $orderId = $this->createOrder(orderStatus: OrderService::STATUS_PROCESSING);
        $this->moveOrderAfterItsFirstRead(orderId: $orderId, orderStatus: OrderService::STATUS_OUT_FOR_DELIVERY);

        $this->deliver(orderId: $orderId, status: ShipmentStatus::OutForDelivery);

        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $this->orderStatus(orderId: $orderId));
        $this->assertSame(0, $this->courierHistoryCount(orderId: $orderId));
    }

    public function test_an_earlier_status_arriving_late_does_not_move_the_order_backwards(): void
    {
        $orderId = $this->createOrder(orderStatus: OrderService::STATUS_OUT_FOR_DELIVERY);

        $this->deliver(orderId: $orderId, status: ShipmentStatus::InTransit);
        $this->deliver(orderId: $orderId, status: ShipmentStatus::PickedUp);

        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $this->orderStatus(orderId: $orderId));
        $this->assertSame(0, $this->courierHistoryCount(orderId: $orderId));
    }

    public function test_a_confirmed_order_still_moves_to_processing(): void
    {
        $orderId = $this->createOrder(orderStatus: OrderService::STATUS_CONFIRMED);

        $this->deliver(orderId: $orderId, status: ShipmentStatus::PickedUp);

        $this->assertSame(OrderService::STATUS_PROCESSING, $this->orderStatus(orderId: $orderId));
    }

    public function test_a_delivery_the_order_cannot_take_leaves_it_unpaid_instead_of_faking_delivered(): void
    {
        $orderId = $this->createOrder(orderStatus: OrderService::STATUS_OUT_FOR_DELIVERY, paymentStatus: OrderService::PAYMENT_STATUS_UNPAID, paymentMethod: OrderService::PAYMENT_METHOD_OFFLINE);

        $this->deliver(orderId: $orderId, status: ShipmentStatus::Delivered);

        $this->assertSame(OrderService::STATUS_OUT_FOR_DELIVERY, $this->orderStatus(orderId: $orderId));
        $this->assertSame(OrderService::PAYMENT_STATUS_UNPAID, (string) DB::table('orders')->where('id', $orderId)->value('payment_status'));
        $this->assertSame(0, $this->courierHistoryCount(orderId: $orderId));
    }

    private function deliver(int $orderId, ShipmentStatus $status): void
    {
        $this->app->make(CourierShipmentStatusListener::class)->handle(
            new ShipmentStatusUpdated(consignmentId: self::CONSIGNMENT, status: $status, hostOrderReference: (string) $orderId),
        );
    }

    private function createOrder(string $orderStatus, string $paymentStatus = OrderService::PAYMENT_STATUS_PAID, string $paymentMethod = 'digital_payment'): int
    {
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);

        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => 0, 'is_guest' => 1,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => $orderStatus,
            'payment_status' => $paymentStatus, 'payment_method' => $paymentMethod, 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        CourierShipment::query()->create([
            'owner_type' => CourierOwner::TYPE_PLATFORM, 'owner_id' => 0, 'business_module' => BusinessModule::RETAIL,
            'provider' => 'pathao', 'consignment_id' => self::CONSIGNMENT, 'host_order_reference' => (string) $orderId,
            'status' => ShipmentStatus::Pending,
        ]);

        return $orderId;
    }

    private function moveOrderAfterItsFirstRead(int $orderId, string $orderStatus): void
    {
        $hasMoved = false;

        DB::listen(function (QueryExecuted $query) use ($orderId, $orderStatus, &$hasMoved): void {
            $isUnlockedOrderRead = str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`orders`') && ! str_contains(strtolower($query->sql), 'for update');

            if ($hasMoved || ! $isUnlockedOrderRead) {
                return;
            }

            $hasMoved = true;
            DB::table('orders')->where('id', $orderId)->update(['order_status' => $orderStatus]);
        });
    }

    private function orderStatus(int $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('order_status');
    }

    private function courierHistoryCount(int $orderId): int
    {
        return DB::table('order_status_histories')->where('order_id', $orderId)->where('cause', 'courier:'.self::CONSIGNMENT)->count();
    }
}
