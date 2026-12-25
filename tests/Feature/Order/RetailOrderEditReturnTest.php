<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderEditEvent;
use App\Events\OrderEditReturnPaymentEvent;
use App\Models\Admin;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\OrderService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Order\Concerns\WholesaleEditOrderFixtures;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class RetailOrderEditReturnTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;
    use WholesaleEditOrderFixtures;

    private const RETURN_AMOUNT = 100;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        Event::fake([OrderEditEvent::class, OrderEditReturnPaymentEvent::class]);
        $this->pinBusinessSetting(type: 'wallet_status', value: 1);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_retail_admin_return_still_settles_through_the_shared_listener(): void
    {
        $order = $this->createOrder(attributes: [
            'business_module' => BusinessModule::RETAIL,
            'payment_method' => 'pay_by_wallet',
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'edited_status' => 1,
            'edit_return_amount' => self::RETURN_AMOUNT,
        ]);
        $historyId = DB::table('order_edit_histories')->insertGetId([
            'u_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'edit_by' => 'admin',
            'edited_user_id' => 1,
            'edited_user_name' => 'Fixture admin',
            'order_amount' => self::FIXTURE_ORDER_AMOUNT,
            'order_due_amount' => 0,
            'order_return_amount' => self::RETURN_AMOUNT,
            'order_return_payment_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin')
            ->withSession(['local' => 'en'])
            ->post(route('admin.retail.orders.customer-return-amount'), [
                'order_id' => $order->id,
                'amount' => self::RETURN_AMOUNT,
                'order_return_payment_method' => 'manually',
                'order_return_payment_note' => 'Bank transfer reference',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertEqualsWithDelta(self::FIXTURE_ORDER_AMOUNT - self::RETURN_AMOUNT, (float) $order->order_amount, 0.001);
        $this->assertEqualsWithDelta(0, (float) $order->edit_return_amount, 0.001);
        $this->assertSame('returned', DB::table('order_edit_histories')->where('id', $historyId)->value('order_return_payment_status'));
        $this->assertDatabaseHas('ledger_journals', ['idempotency_key' => 'order_edit:'.$historyId.':amount_refunded']);
        Event::assertDispatched(OrderEditReturnPaymentEvent::class);
    }

    public function test_the_retail_admin_cannot_return_a_wholesale_order(): void
    {
        $order = $this->createOrder(attributes: ['edited_status' => 1, 'edit_return_amount' => self::RETURN_AMOUNT]);

        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin')
            ->post(route('admin.retail.orders.customer-return-amount'), [
                'order_id' => $order->id,
                'amount' => self::RETURN_AMOUNT,
                'order_return_payment_method' => 'manually',
                'order_return_payment_note' => 'Bank transfer reference',
            ])
            ->assertSessionHasErrors('order_id');

        $this->assertEqualsWithDelta(self::RETURN_AMOUNT, (float) $order->refresh()->edit_return_amount, 0.001);
    }
}
