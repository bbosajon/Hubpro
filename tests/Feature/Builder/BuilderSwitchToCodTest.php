<?php

namespace Tests\Feature\Builder;

use App\Builder\OrderActionsProvider;
use App\Enums\BusinessModule;
use App\Services\New\OrderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Builder\app\Contracts\OrderActionsProvider as OrderActionsProviderContract;
use Tests\TestCase;

class BuilderSwitchToCodTest extends TestCase
{
    use DatabaseTransactions;

    private const DIGITAL_PAYMENT = 'digital_payment';

    protected function setUp(): void
    {
        parent::setUp();

        if (! interface_exists(OrderActionsProviderContract::class)) {
            $this->markTestSkipped('The Builder module is not installed.');
        }
    }

    public function test_an_unpaid_pending_order_switches_to_cash_on_delivery(): void
    {
        [$orderId, $customerId] = $this->createUnpaidOrder();

        $result = $this->orderActions()->switchToCod(scope: null, orderId: $orderId, customerId: $customerId, guestPhone: null);

        $this->assertTrue($result['success']);
        $this->assertSame(OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, $this->orderColumn(orderId: $orderId, column: 'payment_method'));
        $this->assertSame(OrderService::STATUS_PENDING, $this->orderColumn(orderId: $orderId, column: 'order_status'));
    }

    public function test_an_order_a_gateway_marked_paid_after_it_was_read_is_not_switched_to_cash_on_delivery(): void
    {
        [$orderId, $customerId] = $this->createUnpaidOrder();
        $this->markPaidAfterTheFirstOrderRead(orderId: $orderId);

        $result = $this->orderActions()->switchToCod(scope: null, orderId: $orderId, customerId: $customerId, guestPhone: null);

        $this->assertFalse($result['success']);
        $this->assertSame(self::DIGITAL_PAYMENT, $this->orderColumn(orderId: $orderId, column: 'payment_method'));
        $this->assertSame(OrderService::PAYMENT_STATUS_PAID, $this->orderColumn(orderId: $orderId, column: 'payment_status'));
    }

    private function markPaidAfterTheFirstOrderRead(int $orderId): void
    {
        $isPaid = false;

        DB::listen(function (QueryExecuted $query) use ($orderId, &$isPaid): void {
            $isUnlockedOrderRead = str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`orders`') && ! str_contains(strtolower($query->sql), 'for update');

            if ($isPaid || ! $isUnlockedOrderRead) {
                return;
            }

            $isPaid = true;
            DB::table('orders')->where('id', $orderId)->update(['payment_status' => OrderService::PAYMENT_STATUS_PAID]);
        });
    }

    private function createUnpaidOrder(): array
    {
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);
        $customerId = random_int(9000000, 9900000);

        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => $customerId, 'is_guest' => 0,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID, 'payment_method' => self::DIGITAL_PAYMENT, 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$orderId, $customerId];
    }

    private function orderColumn(int $orderId, string $column): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value($column);
    }

    private function orderActions(): OrderActionsProvider
    {
        return $this->app->make(OrderActionsProvider::class);
    }
}
