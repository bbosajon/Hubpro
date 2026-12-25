<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class VendorOrderItemsUpdateGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const IN_HOUSE_SELLER_ID = 1;

    private const EXCHANGE_RATE = 120;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::flush();
        RequestMemo::flush();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_delivered_order_cannot_be_reversed_through_the_items_update(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, orderStatus: OrderService::STATUS_DELIVERED, deliveryMan: null);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/items', ['order_status' => OrderService::STATUS_CANCELED, 'payment_status' => OrderService::PAYMENT_STATUS_PAID], $this->sellerHeaders($seller))
            ->assertJsonPath('identical_code', config('response.order_status_already_delivered.identical_code'));

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status);
    }

    public function test_a_delivered_order_keeps_its_delivery_man_through_the_items_update(): void
    {
        $seller = $this->approvedSeller();
        $firstDeliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $secondDeliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $order = $this->createOrder(seller: $seller, orderStatus: OrderService::STATUS_DELIVERED, deliveryMan: $firstDeliveryMan);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/items', ['delivery_man_id' => $secondDeliveryMan->id, 'payment_status' => OrderService::PAYMENT_STATUS_PAID], $this->sellerHeaders($seller))
            ->assertJsonPath('identical_code', config('response.order_delivery_man_assign_not_allowed.identical_code'));

        $this->assertSame($firstDeliveryMan->id, (int) $order->refresh()->delivery_man_id);
    }

    public function test_assigning_a_delivery_man_through_the_items_update_records_when_it_happened(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $order = $this->createOrder(seller: $seller, orderStatus: OrderService::STATUS_CONFIRMED, deliveryMan: null);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/items', ['delivery_man_id' => $deliveryMan->id, 'payment_status' => OrderService::PAYMENT_STATUS_UNPAID], $this->sellerHeaders($seller))
            ->assertJsonPath('identical_code', config('response.order_items_updated.identical_code'));

        $order->refresh();
        $this->assertSame($deliveryMan->id, (int) $order->delivery_man_id);
        $this->assertNotNull($order->deliveryman_assigned_at);
    }

    public function test_the_deliveryman_charge_is_stored_in_usd(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, orderStatus: OrderService::STATUS_CONFIRMED, deliveryMan: null);
        $this->pinCurrencies(rates: ['USD' => 1, 'BDT' => self::EXCHANGE_RATE], defaultCode: 'BDT');

        $this->putJson('api/v6/seller/orders/'.$order->id.'/items', ['deliveryman_charge' => 240, 'payment_status' => OrderService::PAYMENT_STATUS_UNPAID], $this->sellerHeaders($seller))
            ->assertJsonPath('identical_code', config('response.order_items_updated.identical_code'));

        $this->assertEqualsWithDelta(240 / self::EXCHANGE_RATE, (float) $order->refresh()->deliveryman_charge, 0.0001);
    }

    private function createOrder(Seller $seller, string $orderStatus, ?DeliveryMan $deliveryMan): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'items-guard-'.Str::lower(Str::random(16)),
            'order_status' => $orderStatus,
            'payment_status' => $orderStatus === OrderService::STATUS_DELIVERED ? OrderService::PAYMENT_STATUS_PAID : OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'delivery_man_id' => $deliveryMan?->id,
            'deliveryman_charge' => 0,
            'deliveryman_assigned_at' => null,
            'is_pause' => 0,
            'created_at' => now(),
        ])->saveQuietly();

        return $order;
    }

    private function createCustomer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'items-guard-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Items',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'items-guard-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'auth_token' => Str::random(50),
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }
}
