<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\New\OrderEditHistoryService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\OrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class DeliveryManEditDueCollectedItemsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const EDIT_DUE_AMOUNT = 30;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public static function businessModules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL, 'api/v6/delivery-man/orders/'],
        ];
    }

    #[DataProvider('businessModules')]
    public function test_items_show_the_edit_due_paid_after_the_delivery_man_collects_it(string $businessModule, string $baseUri): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createDeliverymanOrder(deliveryMan: $deliveryMan, businessModule: $businessModule, overrides: [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'edit_due_amount' => self::EDIT_DUE_AMOUNT,
            'edited_status' => 1,
        ]);
        $this->createUnpaidCashOnDeliveryEditDue(order: $order);

        $this->assertSame(
            OrderEditHistoryService::DUE_PAYMENT_STATUS_UNPAID,
            $this->getJson($baseUri.$order->id.'/items', $this->deliveryManHeaders($deliveryMan))->assertOk()->json('content.data.0.latest_edit_history.order_due_payment_status'),
        );

        $this->putJson($baseUri.$order->id.'/payment-status', ['payment_status' => OrderService::PAYMENT_STATUS_PAID], $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'order_payment_status_updated_200');

        $line = $this->getJson($baseUri.$order->id.'/items', $this->deliveryManHeaders($deliveryMan))->assertOk()->json('content.data.0');
        $this->assertSame(OrderEditHistoryService::DUE_PAYMENT_STATUS_PAID, $line['latest_edit_history']['order_due_payment_status']);
        $this->assertSame(OrderEditHistoryService::DUE_PAYMENT_NOTE_PAID_BY_DELIVERY_MAN, $line['latest_edit_history']['order_due_payment_note']);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $line['order']['payment_status']);
        $this->assertEqualsWithDelta(0, (float) $line['order']['edit_due_amount'], 0.001);
    }

    private function createUnpaidCashOnDeliveryEditDue(Order $order): void
    {
        DB::table('order_edit_histories')->insert([
            'u_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'edit_by' => 'admin',
            'order_amount' => 100 + self::EDIT_DUE_AMOUNT,
            'order_due_amount' => self::EDIT_DUE_AMOUNT,
            'order_due_payment_status' => OrderEditHistoryService::DUE_PAYMENT_STATUS_UNPAID,
            'order_due_payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
