<?php

namespace Tests\Feature\Payment;

use App\Services\New\PaymentRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PaymentRequestClaimTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FIRST_TRANSACTION_ID = 'claim-first-gateway-ref';

    private const REPLAYED_TRANSACTION_ID = 'claim-replayed-gateway-ref';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_unpaid_payment_request_is_claimed_as_paid_only_once(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $paymentRequestService = app(PaymentRequestService::class);

        $isFirstClaimed = $paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: ['payment_method' => 'stripe', 'transaction_id' => self::FIRST_TRANSACTION_ID]);
        $isReplayClaimed = $paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: ['payment_method' => 'stripe', 'transaction_id' => self::REPLAYED_TRANSACTION_ID]);

        $this->assertTrue($isFirstClaimed);
        $this->assertFalse($isReplayClaimed);
        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paymentRequestId)->value('is_paid'));
        $this->assertSame(self::FIRST_TRANSACTION_ID, DB::table('payment_requests')->where('id', $paymentRequestId)->value('transaction_id'));
    }

    public function test_an_already_paid_payment_request_is_not_claimed_again(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'transaction_id' => self::FIRST_TRANSACTION_ID]);

        $isClaimed = app(PaymentRequestService::class)->claimAsPaid(id: $paymentRequestId, attributes: ['payment_method' => 'stripe', 'transaction_id' => self::REPLAYED_TRANSACTION_ID]);

        $this->assertFalse($isClaimed);
        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paymentRequestId)->value('is_paid'));
        $this->assertSame(self::FIRST_TRANSACTION_ID, DB::table('payment_requests')->where('id', $paymentRequestId)->value('transaction_id'));
    }

    public function test_an_unknown_payment_request_is_not_claimed(): void
    {
        $isClaimed = app(PaymentRequestService::class)->claimAsPaid(id: (string) Str::uuid(), attributes: ['payment_method' => 'stripe', 'transaction_id' => self::FIRST_TRANSACTION_ID]);

        $this->assertFalse($isClaimed);
    }

    private function unpaidPaymentRequest(): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => 'add_fund_to_wallet_success',
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}
