<?php

namespace Tests\Feature\Courier;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\Product;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\CourierProviders\CourierProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CourierDeliveryPaymentSyncTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ORDER_AMOUNT = 100;

    private const WEBHOOK_SECRET = 'pathao-merchant-chosen-secret';

    private const PATHAO_INTEGRATION_SECRET = 'f3992ecc-59da-4cbe-a049-a13da2018d51';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! class_exists(CourierShipment::class) || ! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        Http::preventStrayRequests();
        Cache::flush();
        RequestMemo::flush();
    }

    public function test_a_pathao_delivered_webhook_marks_a_cash_on_delivery_order_delivered_paid_and_earned(): void
    {
        $owner = CourierOwner::platform();
        $order = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $consignmentId = $this->dispatchWithPathao(order: $order, owner: $owner);

        $response = $this->sendPathaoEvent(consignmentId: $consignmentId, order: $order, event: 'order.delivered', owner: $owner);

        $response->assertStatus(202)->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', self::PATHAO_INTEGRATION_SECRET);
        $this->assertOrderDeliveredPaidAndEarned(order: $order);
    }

    public function test_a_pathao_delivered_webhook_settles_a_wholesale_order_the_same_way(): void
    {
        $owner = CourierOwner::platform(BusinessModule::WHOLESALE);
        $order = $this->createOrder(businessModule: BusinessModule::WHOLESALE);
        $consignmentId = $this->dispatchWithPathao(order: $order, owner: $owner);

        $this->sendPathaoEvent(consignmentId: $consignmentId, order: $order, event: 'order.delivered', owner: $owner)->assertStatus(202);

        $this->assertOrderDeliveredPaidAndEarned(order: $order);
    }

    public function test_the_pathao_payment_invoice_records_the_cash_on_delivery_remittance(): void
    {
        $owner = CourierOwner::platform();
        $order = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $consignmentId = $this->dispatchWithPathao(order: $order, owner: $owner);

        $this->sendPathaoEvent(consignmentId: $consignmentId, order: $order, event: 'order.delivered', owner: $owner)->assertStatus(202);
        $this->sendPathaoEvent(consignmentId: $consignmentId, order: $order, event: 'order.paid', owner: $owner)->assertStatus(202);

        $shipment = CourierShipment::query()->where('consignment_id', $consignmentId)->firstOrFail();
        $this->assertSame((float) self::ORDER_AMOUNT, (float) $shipment->cod_remitted_amount);
        $this->assertNotNull($shipment->cod_remitted_at);
    }

    public function test_the_scheduled_status_sync_settles_an_order_whose_webhook_never_arrived(): void
    {
        $owner = CourierOwner::platform();
        $order = $this->createOrder(businessModule: BusinessModule::RETAIL);
        $consignmentId = $this->dispatchWithPathao(order: $order, owner: $owner);

        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'sandbox-token', 'expires_in' => 3600]),
            "*/aladdin/api/v1/orders/{$consignmentId}/info" => Http::response(['data' => ['consignment_id' => $consignmentId, 'order_status' => 'Delivered', 'order_status_slug' => 'Delivered']]),
            '*' => Http::response(['data' => []]),
        ]);

        $this->artisan('courier:sync-shipment-statuses')->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, CourierShipment::query()->where('consignment_id', $consignmentId)->firstOrFail()->status);
        $this->assertOrderDeliveredPaidAndEarned(order: $order);
    }

    private function assertOrderDeliveredPaidAndEarned(Order $order): void
    {
        $order->refresh();

        $this->assertSame(OrderService::STATUS_DELIVERED, $order['order_status']);
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $order['payment_status']);
        $this->assertSame(1, DB::table('order_transactions')->where('order_id', $order['id'])->where('seller_is', 'admin')->where('status', 'disburse')->count());
    }

    private function sendPathaoEvent(string $consignmentId, Order $order, string $event, CourierOwner $owner): TestResponse
    {
        $uri = '/courier/webhook/pathao'.($owner->isDefaultPlatform() ? '' : '/'.$owner->routeKey());

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PATHAO_SIGNATURE' => self::WEBHOOK_SECRET,
        ], (string) json_encode([
            'consignment_id' => $consignmentId,
            'merchant_order_id' => (string) $order['id'],
            'updated_at' => now()->format('Y-m-d H:i:s'),
            'timestamp' => now()->toIso8601String(),
            'store_id' => 130820,
            'event' => $event,
            'collected_amount' => self::ORDER_AMOUNT,
        ]));
    }

    private function dispatchWithPathao(Order $order, CourierOwner $owner): string
    {
        CourierProviderSetting::query()->forOwner($owner)->where('provider', 'pathao')->delete();
        CourierProviderSetting::query()->create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => 'pathao',
            'is_active' => true,
            'credentials' => [
                'client_id' => 'sandbox-client',
                'client_secret' => 'sandbox-client-secret',
                'username' => 'merchant@example.test',
                'password' => 'sandbox-password',
                'webhook_secret' => self::WEBHOOK_SECRET,
            ],
            'settings' => ['environment' => CourierProvider::ENVIRONMENT_SANDBOX],
        ]);

        $consignmentId = 'DT'.Str::upper(Str::random(12));

        CourierShipment::query()->where('host_order_reference', (string) $order['id'])->delete();
        CourierShipment::query()->create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => 'pathao',
            'consignment_id' => $consignmentId,
            'host_order_reference' => (string) $order['id'],
            'status' => ShipmentStatus::Pending,
            'cod_amount' => self::ORDER_AMOUNT,
        ]);

        return $consignmentId;
    }

    private function createOrder(string $businessModule): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => $businessModule,
            'customer_id' => 0,
            'is_guest' => 1,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'courier-sync-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'admin_commission' => 0,
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'is_pause' => 0,
            'created_at' => now(),
        ])->save();

        $this->createOrderDetail(order: $order, businessModule: $businessModule);

        return $order;
    }

    private function createOrderDetail(Order $order, string $businessModule): void
    {
        $product = $this->requireFixture(Product::query()->where('business_module', $businessModule)->where('product_type', 'physical')->orderBy('id')->first(), $businessModule.' physical product');

        DB::table('products')->where('id', $product->id)->update(['current_stock' => 10]);

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'product_details' => json_encode($product->toArray()),
            'qty' => 1,
            'price' => self::ORDER_AMOUNT,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
