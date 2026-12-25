<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderEditDuePaymentEvent;
use App\Models\Order;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Services\OrderService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Order\Concerns\WholesaleEditOrderFixtures;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class RetailWebDuePaymentSwitchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;
    use WholesaleEditOrderFixtures;

    private const DUE_AMOUNT = 80;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        Event::fake([OrderEditDuePaymentEvent::class]);
        $this->pinBusinessSettings(settings: ['cash_on_delivery' => ['status' => 1], 'offline_payment' => ['status' => 1], 'digital_payment' => ['status' => 1]]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_cash_on_delivery_is_recorded_while_on_and_refused_while_off(): void
    {
        $order = $this->createRetailDueOrder();

        $this->payDue(order: $order, data: ['payment_method' => 'cash_on_delivery'])->assertRedirect();
        $this->assertSame('cash_on_delivery', $this->dueMethod(order: $order));

        $secondOrder = $this->createRetailDueOrder();
        $this->pinBusinessSetting(type: 'cash_on_delivery', value: ['status' => 0]);

        $this->payDue(order: $secondOrder, data: ['payment_method' => 'cash_on_delivery'])->assertRedirect();
        $this->assertNull($this->dueMethod(order: $secondOrder));
    }

    public function test_offline_payment_is_refused_while_off_or_for_an_inactive_method(): void
    {
        $order = $this->createRetailDueOrder();

        $this->payDue(order: $order, data: ['payment_method' => 'offline_payment', 'method_id' => $this->createOfflineMethod(status: 0)])->assertRedirect();
        $this->assertNull($this->dueMethod(order: $order));

        $this->pinBusinessSetting(type: 'offline_payment', value: ['status' => 0]);

        $this->payDue(order: $order, data: ['payment_method' => 'offline_payment', 'method_id' => $this->createOfflineMethod(status: 1)])->assertRedirect();
        $this->assertNull($this->dueMethod(order: $order));
    }

    public function test_digital_payment_is_refused_while_off_or_for_an_inactive_gateway(): void
    {
        $order = $this->createRetailDueOrder();

        $this->payDue(order: $order, data: ['payment_method' => 'no_such_gateway'])->assertRedirect()->assertSessionMissing('payment_link');

        $this->pinBusinessSetting(type: 'digital_payment', value: ['status' => 0]);

        $this->payDue(order: $order, data: ['payment_method' => 'ssl_commerz'])->assertRedirect();

        $this->assertSame(0, DB::table('payment_requests')->where('additional_data', 'like', '%"order_id":'.$order->id.'%')->count());
    }

    private function payDue(Order $order, array $data): TestResponse
    {
        return $this->actingAs($this->customer(), 'customer')
            ->withSession(['local' => 'en'])
            ->from('/')
            ->post(route('customer.customer-order-edit-pay-amount'), ['order_id' => $order->id, 'payment_platform' => 'web', ...$data]);
    }

    private function dueMethod(Order $order): ?string
    {
        return DB::table('order_edit_histories')->where('order_id', $order->id)->value('order_due_payment_method');
    }

    private function createRetailDueOrder(): Order
    {
        $order = $this->createOrder(attributes: [
            'business_module' => BusinessModule::RETAIL,
            'payment_method' => 'pay_by_wallet',
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'edited_status' => 1,
            'edit_due_amount' => self::DUE_AMOUNT,
        ]);

        DB::table('order_edit_histories')->insert([
            'u_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'edit_by' => 'admin',
            'edited_user_id' => 1,
            'edited_user_name' => 'Fixture admin',
            'order_amount' => self::FIXTURE_ORDER_AMOUNT + self::DUE_AMOUNT,
            'order_due_amount' => self::DUE_AMOUNT,
            'order_due_payment_status' => 'unpaid',
            'order_return_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function createOfflineMethod(int $status): int
    {
        return DB::table('offline_payment_methods')->insertGetId([
            'method_name' => 'Retail fixture bank '.Str::lower(Str::random(6)),
            'method_fields' => json_encode([]),
            'method_informations' => json_encode([['customer_input' => 'account_number', 'customer_placeholder' => 'Account', 'is_required' => 1]]),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
