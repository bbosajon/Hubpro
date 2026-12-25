<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderEditDuePaymentEvent;
use App\Events\OrderEditDueWalletPaymentRequestedEvent;
use App\Models\PaymentRequest;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\PaymentRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderEditDuePaymentTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $customerId;

    private int $orderId;

    private int $historyId;

    private MockInterface $ledgerPostingService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasColumn('orders', 'business_module')) {
            $this->markTestSkipped('Test database predates the business module columns.');
        }

        Event::fake([OrderEditDuePaymentEvent::class]);
        $this->ledgerPostingService = $this->mock(LedgerPostingService::class);
        $this->ledgerPostingService->shouldReceive('postOrderEditDueCollected')->andReturn(LedgerPostingService::RESULT_POSTED);
        $this->ledgerPostingService->shouldReceive('postWalletTransaction')->andReturn(LedgerPostingService::RESULT_POSTED);

        $this->customerId = (int) DB::table('users')->insertGetId([
            'name' => 'Edit due customer', 'f_name' => 'Edit', 'l_name' => 'Due', 'email' => 'edit-due-'.Str::lower(Str::random(10)).'@example.com',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)), 'wallet_balance' => 500, 'loyalty_point' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);
        DB::table('orders')->insert([
            'id' => $this->orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => $this->customerId, 'is_guest' => 0,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID, 'payment_method' => 'digital_payment', 'order_amount' => 100,
            'edit_due_amount' => 50, 'edit_return_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->historyId = (int) DB::table('order_edit_histories')->insertGetId([
            'order_id' => $this->orderId, 'edit_by' => 'admin', 'order_amount' => 150, 'order_due_amount' => 50,
            'order_due_payment_status' => 'unpaid', 'order_due_payment_method' => 'wallet', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_wallet_due_payment_is_taken_only_once(): void
    {
        $firstPayment = new OrderEditDueWalletPaymentRequestedEvent(orderId: $this->orderId, customerId: $this->customerId);
        event($firstPayment);
        $secondPayment = new OrderEditDueWalletPaymentRequestedEvent(orderId: $this->orderId, customerId: $this->customerId);
        event($secondPayment);

        $this->assertNull($firstPayment->failureReason);
        $this->assertSame(OrderService::REASON_EDIT_DUE_NOT_PAYABLE, $secondPayment->failureReason);
        $this->assertEquals(450, DB::table('users')->where('id', $this->customerId)->value('wallet_balance'));
        $this->assertEquals(150, DB::table('orders')->where('id', $this->orderId)->value('order_amount'));
        $this->assertEquals(0, DB::table('orders')->where('id', $this->orderId)->value('edit_due_amount'));
        $this->ledgerPostingService->shouldHaveReceived('postWalletTransaction')->once();
    }

    public function test_a_wallet_debit_refused_by_the_guard_rolls_the_due_payment_status_back(): void
    {
        DB::table('users')->where('id', $this->customerId)->update(['wallet_balance' => 10]);
        $customerService = Mockery::mock(app(CustomerService::class));
        $customerService->shouldReceive('isWalletBalanceSufficient')->andReturnTrue();
        $this->app->instance(CustomerService::class, $customerService);

        $payment = new OrderEditDueWalletPaymentRequestedEvent(orderId: $this->orderId, customerId: $this->customerId);
        event($payment);

        $this->assertSame(OrderService::REASON_INSUFFICIENT_WALLET_BALANCE, $payment->failureReason);
        $this->assertSame('unpaid', DB::table('order_edit_histories')->where('id', $this->historyId)->value('order_due_payment_status'));
        $this->assertEquals(10, DB::table('users')->where('id', $this->customerId)->value('wallet_balance'));
        $this->assertEquals(50, DB::table('orders')->where('id', $this->orderId)->value('edit_due_amount'));
        $this->ledgerPostingService->shouldNotHaveReceived('postWalletTransaction');
    }

    public function test_a_wallet_turned_off_before_the_debit_answers_wallet_disabled_and_leaves_the_due_unpaid(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 0]);

        $payment = new OrderEditDueWalletPaymentRequestedEvent(orderId: $this->orderId, customerId: $this->customerId);
        event($payment);

        $this->assertSame(OrderService::REASON_WALLET_DISABLED, $payment->failureReason);
        $this->assertSame('unpaid', DB::table('order_edit_histories')->where('id', $this->historyId)->value('order_due_payment_status'));
        $this->assertEquals(500, DB::table('users')->where('id', $this->customerId)->value('wallet_balance'));
    }

    public function test_a_gateway_failure_after_the_due_is_paid_keeps_it_paid(): void
    {
        DB::table('order_edit_histories')->where('id', $this->historyId)->update(['order_due_payment_status' => 'paid']);

        customer_order_edit_pay_due_amount_failed(['additional_data' => json_encode(['order_id' => $this->orderId]), 'transaction_id' => 'late-failure']);

        $this->assertSame('paid', DB::table('order_edit_histories')->where('id', $this->historyId)->value('order_due_payment_status'));
    }

    public function test_a_gateway_payment_made_for_an_earlier_due_does_not_settle_a_changed_due(): void
    {
        $paymentRequest = $this->paidDuePaymentRequest(linkOrderAmount: 150, transactionId: 'gateway-ref');
        DB::table('orders')->where('id', $this->orderId)->update(['edit_due_amount' => 80]);

        customer_order_edit_pay_due_amount_success($paymentRequest);

        $this->assertEquals(100, DB::table('orders')->where('id', $this->orderId)->value('order_amount'));
        $this->assertEquals(80, DB::table('orders')->where('id', $this->orderId)->value('edit_due_amount'));
        $this->assertSame('unpaid', DB::table('order_edit_histories')->where('id', $this->historyId)->value('order_due_payment_status'));
        $this->assertSame(PaymentRequestService::UNAPPLIED_AMOUNT_MISMATCH, DB::table('payment_requests')->where('id', $paymentRequest->id)->value('unapplied_reason'));
    }

    public function test_a_gateway_payment_matching_the_due_settles_it_once_and_a_second_payment_is_flagged(): void
    {
        $firstPayment = $this->paidDuePaymentRequest(linkOrderAmount: 150, transactionId: 'gateway-ref');
        $secondPayment = $this->paidDuePaymentRequest(linkOrderAmount: 150, transactionId: 'gateway-ref-second');

        customer_order_edit_pay_due_amount_success($firstPayment);
        customer_order_edit_pay_due_amount_success($secondPayment);

        $this->assertEquals(150, DB::table('orders')->where('id', $this->orderId)->value('order_amount'));
        $this->assertEquals(0, DB::table('orders')->where('id', $this->orderId)->value('edit_due_amount'));
        $this->assertSame('gateway-ref', DB::table('order_edit_histories')->where('id', $this->historyId)->value('order_due_transaction_ref'));
        $this->assertNull(DB::table('payment_requests')->where('id', $firstPayment->id)->value('unapplied_reason'));
        $this->assertSame(PaymentRequestService::UNAPPLIED_NOTHING_DUE, DB::table('payment_requests')->where('id', $secondPayment->id)->value('unapplied_reason'));
    }

    private function paidDuePaymentRequest(float $linkOrderAmount, string $transactionId): PaymentRequest
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => (string) $this->customerId,
            'receiver_id' => '100',
            'payment_amount' => 50,
            'success_hook' => 'customer_order_edit_pay_due_amount_success',
            'failure_hook' => 'customer_order_edit_pay_due_amount_failed',
            'currency_code' => 'USD',
            'payment_method' => 'ssl_commerz',
            'payment_platform' => 'web',
            'transaction_id' => $transactionId,
            'additional_data' => json_encode(['order_id' => $this->orderId, 'order_amount' => $linkOrderAmount]),
            'is_paid' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($paymentRequestId);
    }
}
