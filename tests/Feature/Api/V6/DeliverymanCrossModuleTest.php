<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\DeliverymanNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Services\OrderService as WholesaleOrderService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class DeliverymanCrossModuleTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const ONLINE_STATUS_URI = 'api/v6/delivery-man/online-status';

    private const NOTIFICATIONS_URI = 'api/v6/delivery-man/notifications';

    private const PROFILE_URI = 'api/v6/delivery-man/profile';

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

    public function test_profile_splits_delivery_statistics_by_business_module(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: ['order_status' => WholesaleOrderService::STATUS_DELIVERED]);
        $this->createWholesaleOrder(deliveryMan: $deliveryMan, overrides: ['order_status' => WholesaleOrderService::STATUS_DELIVERED]);
        $this->createWholesaleOrder(deliveryMan: $deliveryMan, overrides: ['order_status' => WholesaleOrderService::STATUS_OUT_FOR_DELIVERY, 'is_pause' => 1]);

        $response = $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');

        $this->assertSame(
            [
                'retail' => ['total_delivery' => 1, 'ongoing' => 0, 'to_deliver' => 0, 'completed' => 1, 'paused' => 0, 'failed' => 0, 'canceled' => 0, 'returned' => 0],
                'wholesale' => ['total_delivery' => 2, 'ongoing' => 1, 'to_deliver' => 0, 'completed' => 1, 'paused' => 1, 'failed' => 0, 'canceled' => 0, 'returned' => 0],
            ],
            $response->json('content.data.delivery_statistics'),
        );

        foreach (['total_delivery', 'ongoing', 'to_deliver', 'completed', 'paused', 'failed', 'canceled', 'returned'] as $rootKey) {
            $this->assertArrayNotHasKey($rootKey, $response->json('content.data'));
        }
    }

    public function test_profile_delivery_statistics_exclude_another_delivery_mans_orders(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createRetailOrder(deliveryMan: $this->createDeliveryMan());
        $this->createWholesaleOrder(deliveryMan: $this->createDeliveryMan());

        $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('content.data.delivery_statistics.retail.total_delivery', 0)
            ->assertJsonPath('content.data.delivery_statistics.wholesale.total_delivery', 0);
    }

    public function test_cash_on_delivery_order_becomes_paid_through_delivered_and_not_through_payment_status(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: [
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'unpaid',
            'order_status' => WholesaleOrderService::STATUS_OUT_FOR_DELIVERY,
            'edit_due_amount' => 0,
            'verification_status' => 1,
        ]);
        $orderUri = 'api/v6/delivery-man/orders/'.$order->id;

        $this->putJson($orderUri.'/payment-status', ['payment_status' => 'paid'], $this->deliveryManHeaders($deliveryMan))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'order_edit_due_not_collectable_403');
        $this->assertSame('unpaid', $order->refresh()->payment_status);

        $this->putJson($orderUri.'/status', ['status' => WholesaleOrderService::STATUS_DELIVERED], $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'order_status_updated_200');
        $this->assertSame('paid', $order->refresh()->payment_status);
    }

    public function test_offline_is_refused_while_a_wholesale_order_is_out_for_delivery(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createWholesaleOrder(deliveryMan: $deliveryMan, overrides: [
            'order_status' => WholesaleOrderService::STATUS_OUT_FOR_DELIVERY,
            'is_pause' => 0,
        ]);

        $this->putJson(self::ONLINE_STATUS_URI, ['is_online' => 0], $this->deliveryManHeaders($deliveryMan))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'delivery_in_progress_403');

        $order->forceFill(['is_pause' => 1])->save();

        $this->putJson(self::ONLINE_STATUS_URI, ['is_online' => 0], $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'online_status_off_200');
    }

    public function test_offline_is_still_refused_for_a_retail_order(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: [
            'order_status' => WholesaleOrderService::STATUS_OUT_FOR_DELIVERY,
            'is_pause' => 0,
        ]);

        $this->putJson(self::ONLINE_STATUS_URI, ['is_online' => 0], $this->deliveryManHeaders($deliveryMan))
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'delivery_in_progress_403');
    }

    public function test_notifications_carry_the_order_business_module(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $wholesaleOrder = $this->createWholesaleOrder(deliveryMan: $deliveryMan);
        $retailOrder = $this->createRetailOrder(deliveryMan: $deliveryMan);

        DeliverymanNotification::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'order_id' => $wholesaleOrder->id,
            'description' => 'Wholesale order assigned',
        ]);
        DeliverymanNotification::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'order_id' => $retailOrder->id,
            'description' => 'Retail order assigned',
        ]);

        $rows = $this->getJson(self::NOTIFICATIONS_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->json('content.data');

        $businessModuleByOrderId = collect($rows)->pluck('business_module', 'order_id');

        $this->assertSame(BusinessModule::WHOLESALE, $businessModuleByOrderId[$wholesaleOrder->id]);
        $this->assertSame(BusinessModule::RETAIL, $businessModuleByOrderId[$retailOrder->id]);
    }
}
