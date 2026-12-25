<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Models\DeliveryMan;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Modules\Wholesale\app\Services\OrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class DeliveryManStatusCountsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const PROFILE_URI = 'api/v6/delivery-man/profile';

    private const WHOLESALE_SUMMARY_URI = 'api/v6/wholesale/delivery-man/orders/summary';

    private const EXPECTED_COUNTS = [
        'total_delivery' => 9,
        'ongoing' => 4,
        'to_deliver' => 2,
        'completed' => 1,
        'paused' => 2,
        'failed' => 1,
        'canceled' => 1,
        'returned' => 2,
    ];

    private const EMPTY_COUNTS = [
        'total_delivery' => 0,
        'ongoing' => 0,
        'to_deliver' => 0,
        'completed' => 0,
        'paused' => 0,
        'failed' => 0,
        'canceled' => 0,
        'returned' => 0,
    ];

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

    public static function businessModules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL, BusinessModule::WHOLESALE],
            'wholesale' => [BusinessModule::WHOLESALE, BusinessModule::RETAIL],
        ];
    }

    #[DataProvider('businessModules')]
    public function test_profile_counts_paused_orders_only_as_paused_and_counts_failed_canceled_and_returned(string $businessModule, string $otherModule): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createOrderMix(deliveryMan: $deliveryMan, businessModule: $businessModule);

        $statistics = $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data.delivery_statistics');

        $this->assertSame(self::EXPECTED_COUNTS, $statistics[$businessModule]);
        $this->assertSame(self::EMPTY_COUNTS, $statistics[$otherModule]);
    }

    public function test_wholesale_summary_carries_the_same_counts(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createOrderMix(deliveryMan: $deliveryMan, businessModule: BusinessModule::WHOLESALE);
        $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: ['order_status' => OrderService::STATUS_FAILED]);

        $summary = $this->getJson(self::WHOLESALE_SUMMARY_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');

        $this->assertSame(self::EXPECTED_COUNTS, $summary);
    }

    private function createOrderMix(DeliveryMan $deliveryMan, string $businessModule): void
    {
        $orders = [
            ['order_status' => OrderService::STATUS_PENDING, 'is_pause' => 0],
            ['order_status' => OrderService::STATUS_OUT_FOR_DELIVERY, 'is_pause' => 0],
            ['order_status' => OrderService::STATUS_PROCESSING, 'is_pause' => 1],
            ['order_status' => OrderService::STATUS_CONFIRMED, 'is_pause' => 1],
            ['order_status' => OrderService::STATUS_DELIVERED, 'is_pause' => 0],
            ['order_status' => OrderService::STATUS_FAILED, 'is_pause' => 0],
            ['order_status' => OrderService::STATUS_CANCELED, 'is_pause' => 1],
            ['order_status' => OrderService::STATUS_RETURNED, 'is_pause' => 0],
            ['order_status' => OrderService::STATUS_RETURNED, 'is_pause' => 0],
        ];

        foreach ($orders as $overrides) {
            $this->createDeliverymanOrder(deliveryMan: $deliveryMan, businessModule: $businessModule, overrides: $overrides);
        }
    }
}
