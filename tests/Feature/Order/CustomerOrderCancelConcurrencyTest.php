<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderStatusEvent;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Order\Concerns\SimulatesConcurrentCommit;
use Tests\TestCase;

class CustomerOrderCancelConcurrencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SimulatesConcurrentCommit;

    private const ORDER_QUANTITY = 2;

    private const STARTING_STOCK = 10;

    private bool $validatedKeyPermissions;

    private User $customer;

    private int $productId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        Event::fake([OrderStatusEvent::class]);

        $this->customer = $this->createCustomer();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_web_cancel_restores_the_stock_once_and_writes_one_history_row(): void
    {
        $order = $this->createPendingOrder();

        $this->actingAs($this->customer, 'customer')->post(route('order-cancel', ['id' => $order->id]))->assertRedirect();

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY, $this->currentStock());
        $this->assertSame(1, $this->canceledHistoryCount(order: $order));
    }

    public function test_a_web_cancel_cannot_restore_stock_another_cancel_already_restored(): void
    {
        $order = $this->createPendingOrder();
        $this->commitConcurrentCancelAfterLinesAreRead(order: $order);

        $this->actingAs($this->customer, 'customer')->post(route('order-cancel', ['id' => $order->id]))->assertRedirect();
        $this->actingAs($this->customer, 'customer')->post(route('order-cancel', ['id' => $order->id]))->assertRedirect();

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY, $this->currentStock());
        $this->assertSame(1, $this->canceledHistoryCount(order: $order));
    }

    public function test_an_api_cancel_cannot_restore_stock_another_cancel_already_restored(): void
    {
        $order = $this->createPendingOrder();
        $headers = $this->actingAsCustomer($this->customer);
        $this->commitConcurrentCancelAfterLinesAreRead(order: $order);

        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers);
        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers)
            ->assertJsonPath('identical_code', config('response.order_status_not_changeable.identical_code'));

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY, $this->currentStock());
    }

    public function test_an_api_cancel_racing_another_cancel_is_refused_and_restores_no_stock(): void
    {
        $order = $this->createPendingOrder();
        $headers = $this->actingAsCustomer($this->customer);
        $this->commitConcurrentlyAfterFirstRead(tables: ['orders'], rowId: $order->id, concurrentCommit: fn () => $this->cancelElsewhere(order: $order));

        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers)
            ->assertJsonPath('identical_code', config('response.order_status_not_changeable.identical_code'));

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY, $this->currentStock());
    }

    public function test_an_api_cancel_restores_the_stock_once(): void
    {
        $order = $this->createPendingOrder();
        $headers = $this->actingAsCustomer($this->customer);

        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers)
            ->assertJsonPath('identical_code', config('response.order_canceled.identical_code'));
        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers)
            ->assertJsonPath('identical_code', config('response.order_status_not_changeable.identical_code'));

        $this->assertSame(OrderService::STATUS_CANCELED, $order->refresh()->order_status);
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY, $this->currentStock());
    }

    public function test_an_api_cancel_writes_one_customer_history_row(): void
    {
        $order = $this->createPendingOrder();
        $headers = $this->actingAsCustomer($this->customer);

        $this->putJson('api/v6/customer/orders/'.$order->id.'/cancel', [], $headers)
            ->assertJsonPath('identical_code', config('response.order_canceled.identical_code'));

        $this->assertSame(1, $this->canceledHistoryCount(order: $order));
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'user_id' => $this->customer->id,
            'user_type' => 'customer',
            'status' => OrderService::STATUS_CANCELED,
        ]);
    }

    private function commitConcurrentCancelAfterLinesAreRead(Order $order): void
    {
        $this->commitConcurrentlyAfterFirstRead(
            tables: ['order_details'],
            rowId: $order->id,
            concurrentCommit: fn () => $this->cancelElsewhere(order: $order),
            disarmingLockTable: 'orders',
        );
    }

    private function cancelElsewhere(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update(['order_status' => OrderService::STATUS_CANCELED]);
        DB::table('order_details')->where('order_id', $order->id)->update(['is_stock_decreased' => 0, 'delivery_status' => OrderService::STATUS_CANCELED]);
        DB::table('products')->where('id', $this->productId)->increment('current_stock', self::ORDER_QUANTITY);
        DB::table('order_status_histories')->insert([
            'order_id' => $order->id,
            'user_id' => $this->customer->id,
            'user_type' => 'customer',
            'status' => OrderService::STATUS_CANCELED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function currentStock(): int
    {
        return (int) DB::table('products')->where('id', $this->productId)->value('current_stock');
    }

    private function canceledHistoryCount(Order $order): int
    {
        return DB::table('order_status_histories')->where(['order_id' => $order->id, 'status' => OrderService::STATUS_CANCELED])->count();
    }

    private function createPendingOrder(): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $product = $this->requireFixture(Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical')->orderBy('id')->first(), 'retail physical product');
        $this->productId = $product->id;
        DB::table('products')->where('id', $product->id)->update(['current_stock' => self::STARTING_STOCK]);

        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->customer->id,
            'is_guest' => 0,
            'order_type' => 'default_type',
            'order_group_id' => 'cancel-race-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'created_at' => now(),
        ])->save();

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode(['id' => $product->id]),
            'qty' => self::ORDER_QUANTITY,
            'price' => 50,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Cancel Race',
            'f_name' => 'Cancel',
            'l_name' => 'Race',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}
