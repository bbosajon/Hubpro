<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Services\OrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleDeliverymanEarningTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const WHOLESALE_URI = 'api/v6/wholesale/delivery-man/earnings';

    private const RETAIL_URI = 'api/v6/delivery-man/earnings';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withHeader('lang', 'en');
    }

    public function test_lists_delivered_wholesale_orders_newest_first_and_excludes_others(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $otherDeliveryMan = $this->createDeliveryMan();

        $older = $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'created_at' => now()->subDay(),
        ]);
        $newer = $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'created_at' => now(),
        ]);

        $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);
        $this->createWholesaleOrder($deliveryMan, [
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);
        $this->createRetailOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);
        $this->createWholesaleOrder($otherDeliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        $response = $this->getJson(self::WHOLESALE_URI, $this->deliveryManHeaders($deliveryMan));

        $response->assertOk();
        $this->assertSame([$newer->id, $older->id], array_column($response->json('content.data'), 'id'));
    }

    public function test_an_in_house_order_carries_no_vendor_shop(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createWholesaleOrder($deliveryMan, [
            'seller_is' => 'admin',
            'seller_id' => 1,
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        $this->getJson(self::WHOLESALE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('content.data.0.seller_is', 'admin')
            ->assertJsonPath('content.data.0.shop', null);
    }

    public function test_date_range_narrows_the_list(): void
    {
        $deliveryMan = $this->createDeliveryMan();

        $inRange = $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'created_at' => now()->subDays(2),
        ]);
        $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'created_at' => now()->subDays(10),
        ]);

        $response = $this->getJson(self::WHOLESALE_URI.'?'.http_build_query([
            'start_date' => now()->subDays(3)->toDateString(),
            'end_date' => now()->toDateString(),
        ]), $this->deliveryManHeaders($deliveryMan));

        $response->assertOk();
        $this->assertSame([$inRange->id], array_column($response->json('content.data'), 'id'));
    }

    public function test_retail_earnings_list_only_delivered_retail_orders(): void
    {
        $deliveryMan = $this->createDeliveryMan();

        $wholesaleOrder = $this->createWholesaleOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);
        $retailOrder = $this->createRetailOrder($deliveryMan, [
            'order_status' => OrderService::STATUS_DELIVERED,
        ]);
        $pendingRetailOrder = $this->createRetailOrder($deliveryMan, [
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        $response = $this->getJson(self::RETAIL_URI, $this->deliveryManHeaders($deliveryMan));

        $response->assertOk();
        $this->assertSame([$retailOrder->id], array_column($response->json('content.data'), 'id'));
        $this->assertNotContains($wholesaleOrder->id, array_column($response->json('content.data'), 'id'));
        $this->assertNotContains($pendingRetailOrder->id, array_column($response->json('content.data'), 'id'));
    }

    #[DataProvider('earningUris')]
    public function test_retail_and_wholesale_earnings_both_list_newest_first(string $businessModule, string $uri): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $orderIds = [];

        foreach ([3, 2, 1] as $daysAgo) {
            $orderIds[] = $this->createDeliverymanOrder(deliveryMan: $deliveryMan, businessModule: $businessModule, overrides: [
                'order_status' => OrderService::STATUS_DELIVERED,
                'payment_status' => OrderService::PAYMENT_STATUS_PAID,
                'created_at' => now()->subDays($daysAgo),
            ])->id;
        }

        $response = $this->getJson($uri, $this->deliveryManHeaders($deliveryMan))->assertOk();

        $this->assertSame(array_reverse($orderIds), array_column($response->json('content.data'), 'id'));
    }

    public static function earningUris(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL, self::RETAIL_URI],
            'wholesale' => [BusinessModule::WHOLESALE, self::WHOLESALE_URI],
        ];
    }

    public function test_forbidden_when_wholesale_is_off(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->disableWholesaleModule();

        $this->getJson(self::WHOLESALE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertForbidden()
            ->assertExactJson([
                'identical_code' => 'wholesale_feature_disabled_403',
                'message' => 'Wholesale feature is not available for delivery men',
                'content' => null,
                'errors' => [],
            ]);
    }
}
