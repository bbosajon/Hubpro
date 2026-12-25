<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RetailExpectedDeliveryHistoryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const NEW_DATE = '2031-04-05';

    private const CAUSE = 'Customer asked for a later slot';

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

    public function test_a_delivery_man_reschedule_records_one_history_row_and_moves_the_order_date(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createOrder(seller: null, deliveryMan: $deliveryMan);

        $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/expected-delivery', ['expected_delivery_date' => self::NEW_DATE, 'cause' => self::CAUSE], $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $this->assertHistory(order: $order, userId: $deliveryMan->id, userType: 'delivery_man', cause: self::CAUSE);
        $this->assertSame(self::CAUSE, $order->refresh()->cause);
    }

    public function test_a_vendor_api_schedule_change_records_one_history_row_and_moves_the_order_date(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, deliveryMan: null);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/delivery-schedule', ['expected_delivery_date' => self::NEW_DATE], $this->sellerHeaders($seller))
            ->assertOk();

        $this->assertHistory(order: $order, userId: $seller->id, userType: 'seller', cause: null);
    }

    public function test_a_vendor_api_items_update_with_a_new_date_records_one_history_row_and_moves_the_order_date(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, deliveryMan: null);

        $this->putJson('api/v6/seller/orders/'.$order->id.'/items', ['payment_status' => OrderService::PAYMENT_STATUS_UNPAID, 'expected_delivery_date' => self::NEW_DATE], $this->sellerHeaders($seller))
            ->assertOk();

        $this->assertHistory(order: $order, userId: $seller->id, userType: 'seller', cause: null);
    }

    public function test_an_admin_schedule_change_records_one_history_row_and_moves_the_order_date(): void
    {
        $order = $this->createOrder(seller: null, deliveryMan: null);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.orders.amount-date-update'), ['order_id' => $order->id, 'field_name' => 'expected_delivery_date', 'field_val' => self::NEW_DATE])
            ->assertOk();

        $this->assertHistory(order: $order, userId: 0, userType: 'admin', cause: null);
    }

    public function test_a_vendor_web_schedule_change_records_one_history_row_and_moves_the_order_date(): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, deliveryMan: null);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.retail.orders.amount-date-update'), ['order_id' => $order->id, 'field_name' => 'expected_delivery_date', 'field_val' => self::NEW_DATE])
            ->assertOk();

        $this->assertHistory(order: $order, userId: $seller->id, userType: 'seller', cause: null);
    }

    private function assertHistory(Order $order, int $userId, string $userType, ?string $cause): void
    {
        $rows = DB::table('order_expected_delivery_histories')->where('order_id', $order->id)->get();

        $this->assertCount(1, $rows);
        $this->assertSame($userId, (int) $rows[0]->user_id);
        $this->assertSame($userType, $rows[0]->user_type);
        $this->assertSame(self::NEW_DATE, substr((string) $rows[0]->expected_delivery_date, 0, 10));
        $this->assertSame($cause, $rows[0]->cause);
        $this->assertSame(self::NEW_DATE, substr((string) DB::table('orders')->where('id', $order->id)->value('expected_delivery_date'), 0, 10));
    }

    private function createOrder(?Seller $seller, ?DeliveryMan $deliveryMan): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_id' => $seller?->id ?? self::IN_HOUSE_SELLER_ID,
            'seller_is' => $seller === null ? 'admin' : 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'expected-delivery-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_CONFIRMED,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'expected_delivery_date' => null,
            'delivery_man_id' => $deliveryMan?->id,
            'deliveryman_charge' => 0,
            'cause' => null,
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
            'email' => 'expected-delivery-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Schedule',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'expected-delivery-rider-'.Str::lower(Str::random(10)).'@example.test',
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

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
