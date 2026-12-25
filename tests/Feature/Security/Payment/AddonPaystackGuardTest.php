<?php

namespace Tests\Feature\Security\Payment;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestGuardService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Modules\Auction\app\Events\AuctionEntryFeePaymentReceivedEvent;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\InteractsWithAddonGatewayGuard;
use Tests\TestCase;

class AddonPaystackGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAddonGatewayGuard;
    use InteractsWithApiTestEnvironment;

    private const VERIFY_ENDPOINT = 'api.paystack.co/transaction/verify/*';

    private string $paymentUri;

    private string $callbackUri;

    private string $cancelUri;

    private ?string $realCallbackUri;

    private ?string $realPaymentUri;

    private array $verifications = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->prepareAddonGatewayGuard();
        Log::spy();
        config(['payment-gateway-guard.unbound_order_cutoff' => now()->subHour()->toDateTimeString()]);
        Http::preventStrayRequests();
        Http::fake([self::VERIFY_ENDPOINT => fn ($sent) => Http::response($this->verifications[rawurldecode(basename(parse_url($sent->url(), PHP_URL_PATH)))] ?? ['status' => false, 'message' => 'Transaction reference not found'])]);
        $this->storeGatewayCredentials(gateway: 'paystack', values: ['public_key' => 'pk_test', 'secret_key' => 'sk_test', 'merchant_email' => 'merchant@example.com']);

        $this->realCallbackUri = $this->addonRouteUri(name: 'paystack.callback');
        $this->realPaymentUri = $this->addonRouteUri(name: 'paystack.payment');
        $this->paymentUri = $this->registerAddonStubRoute(name: 'paystack.payment', methods: ['POST'], action: fn () => 'addon-redirected');
        $this->callbackUri = $this->registerAddonStubRoute(name: 'paystack.callback', methods: ['GET', 'POST'], action: fn () => 'addon-reached');
        $this->cancelUri = $this->registerAddonStubRoute(name: 'paystack.cancel', methods: ['GET'], action: fn () => 'addon-cancelled');
    }

    public function test_payment_refuses_a_tampered_amount_quantity_currency_or_attribute(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: 100, currency: 'NGN');

        foreach ([
            [['amount' => '100'], 'amount-mismatch'],
            [['amount' => '2500', 'quantity' => '2'], 'amount-mismatch'],
            [['amount' => '10000', 'quantity' => '0'], 'amount-mismatch'],
            [['currency' => 'GHS'], 'currency-mismatch'],
            [['orderID' => 'someone-else'], 'reference-mismatch'],
        ] as [$override, $reason]) {
            $this->post($this->paymentUri.'?token='.$request->id, [...$this->paymentForm(paymentRequest: $request), ...$override])->assertRedirectContains('payment-fail');
            $this->assertRefusedFor(reason: $reason);
        }

        $this->assertSame(0, $this->addonControllerCalls);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference'));
    }

    public function test_payment_refuses_unknown_and_paid_requests(): void
    {
        $paidRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: 100, currency: 'NGN', isPaid: 1);

        $this->post($this->paymentUri.'?token='.$paidRequest->id, $this->paymentForm(paymentRequest: $paidRequest))->assertRedirectContains('payment-fail');
        $this->assertRefusedFor(reason: 'already-paid');
        $this->post($this->paymentUri.'?token=7b0b8b8e-0000-4000-8000-000000000000', $this->paymentForm(paymentRequest: $paidRequest))->assertRedirectContains('payment-fail');
        $this->assertRefusedFor(reason: 'payment-request-not-found');

        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_payment_with_the_stored_amount_reaches_the_addon_with_server_values_only(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: '100.004000000000', currency: 'NGN');

        $this->post($this->paymentUri.'?token='.$request->id, [
            ...$this->paymentForm(paymentRequest: $request),
            'amount' => '10000.4',
            'metadata' => json_encode(['orderID' => 'someone-else']),
            'plan' => 'PLN_cheap',
            'subaccount' => 'ACCT_attacker',
            'split' => '{}',
            'callback_url' => 'https://attacker.example/callback',
        ])->assertOk()->assertSee('addon-redirected');

        $metadata = json_decode($this->addonControllerInputs['metadata'], true);
        $this->assertSame('10000', $this->addonControllerInputs['amount']);
        $this->assertSame('1', $this->addonControllerInputs['quantity']);
        $this->assertSame('NGN', $this->addonControllerInputs['currency']);
        $this->assertSame((string) $request->attribute_id, $metadata['orderID']);
        $this->assertSame($request->id, $metadata['payment_request_id']);
        foreach (['plan', 'subaccount', 'split', 'callback_url'] as $removedField) {
            $this->assertArrayNotHasKey($removedField, $this->addonControllerInputs);
        }
        $boundReference = (string) DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference');
        $this->assertSame(PaymentRequestGuardService::PAYSTACK_REFERENCE_LENGTH, strlen($boundReference));
        $this->assertNotSame('ref_'.$request->id, $boundReference);
        $this->assertSame($boundReference, $this->addonControllerInputs['reference']);
        $this->assertStringContainsString('reference='.$boundReference, $metadata['cancel_action']);
    }

    public function test_callback_refuses_a_body_reference_that_differs_from_the_query(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_query');
        $this->verifications['ref_query'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_query');

        $this->post($this->callbackUri.'?trxref=ref_query', ['trxref' => 'ref_other'])->assertRedirectContains('payment-fail');

        $this->assertRefusedFor(reason: 'reference-mismatch');
        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
    }

    public function test_callback_refuses_a_transaction_that_is_not_successful_or_not_this_reference(): void
    {
        foreach ([[['status' => 'abandoned'], 'not-captured'], [['reference' => 'ref_other'], 'reference-mismatch']] as $index => [$override, $reason]) {
            $reference = 'ref_refused_'.$index;
            $customerId = $this->insertWalletCustomer();
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: $reference);
            $this->verifications[$reference] = $this->successfulVerification(paymentRequest: $request, reference: $reference, override: $override);

            $this->get($this->callbackUri.'?trxref='.$reference)->assertRedirectContains('payment-fail');

            $this->assertRefusedFor(reason: $reason);
            $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        }
    }

    public function test_callback_marks_a_successful_transaction_with_another_amount_or_currency_unapplied(): void
    {
        foreach ([[['amount' => 100], 'amount-mismatch'], [['currency' => 'GHS'], 'currency-mismatch']] as $index => [$override, $reason]) {
            $reference = 'ref_unapplied_'.$index;
            $customerId = $this->insertWalletCustomer();
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: $reference);
            $this->verifications[$reference] = $this->successfulVerification(paymentRequest: $request, reference: $reference, override: $override);

            $this->get($this->callbackUri.'?trxref='.$reference)->assertRedirectContains('payment-fail');

            $this->assertUnapplied(paymentRequest: $request, customerId: $customerId, reason: $reason);
        }
    }

    public function test_requests_sharing_an_attribute_id_settle_independently_and_the_addon_mass_update_never_runs(): void
    {
        $attributeId = (string) idate('U');
        $customerId = $this->insertWalletCustomer();
        $otherCustomerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_first', attributeId: $attributeId);
        $otherRequest = $this->insertTopUpRequest(customerId: $otherCustomerId, paymentMethod: 'paystack', amount: 250, currency: 'NGN', gatewayReference: 'ref_second', attributeId: $attributeId);
        $this->verifications['ref_first'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_first');
        $this->verifications['ref_second'] = $this->successfulVerification(paymentRequest: $otherRequest, reference: 'ref_second', override: ['amount' => 25000]);

        $this->get($this->callbackUri.'?trxref=ref_first&reference=ref_first')->assertRedirectContains('payment-success');

        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', $otherRequest->id)->value('is_paid'));
        $this->assertSame(0.0, $this->walletBalance(customerId: $otherCustomerId));

        $this->get($this->callbackUri.'?trxref=ref_second&reference=ref_second')->assertRedirectContains('payment-success');

        $this->assertSame(0, $this->addonControllerCalls);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'NGN'), $this->walletBalance(customerId: $customerId), 0.0001);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 250, currency: 'NGN'), $this->walletBalance(customerId: $otherCustomerId), 0.0001);
    }

    public function test_an_auction_payment_whose_attribute_is_the_auction_id_settles(): void
    {
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        Event::fake([AuctionEntryFeePaymentReceivedEvent::class]);
        $customerId = $this->insertWalletCustomer();
        $auctionProductId = 987654;
        $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: 50, currency: 'NGN', attributeId: (string) $auctionProductId);
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 50, currency: 'NGN', gatewayReference: 'ref_auction', attributeId: (string) $auctionProductId);
        DB::table('payment_requests')->where('id', $request->id)->update([
            'success_hook' => 'auction_entry_fee_success',
            'additional_data' => json_encode(['auction_product_id' => $auctionProductId, 'payment_mode' => 'web']),
        ]);
        $this->verifications['ref_auction'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_auction', override: ['amount' => 5000]);

        $this->get($this->callbackUri.'?trxref=ref_auction')->assertRedirectContains('payment-success');

        Event::assertDispatched(AuctionEntryFeePaymentReceivedEvent::class, fn (AuctionEntryFeePaymentReceivedEvent $event): bool => $event->paymentRequestId === $request->id && $event->transactionRef === 'ref_auction');
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_replaced_reference_rebinds_to_its_unpaid_request_from_the_metadata(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_retry');
        $this->verifications['ref_original'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_original');

        $this->get($this->callbackUri.'?trxref=ref_original')->assertRedirectContains('payment-success');

        $this->assertSame('ref_original', DB::table('payment_requests')->where('id', $request->id)->value('transaction_id'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'NGN'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_a_rebound_reference_with_another_amount_is_refused_without_writing(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_current');
        $this->verifications['ref_cheap'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_cheap', override: ['amount' => 100]);

        $this->get($this->callbackUri.'?trxref=ref_cheap')->assertRedirectContains('payment-fail');

        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        $this->assertSame('ref_current', DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference'));
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_transaction_whose_metadata_names_another_request_is_refused_without_writing(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_bound');
        $otherRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: 100, currency: 'NGN');
        $this->verifications['ref_bound'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_bound', override: ['metadata' => ['payment_request_id' => $otherRequest->id]]);

        $this->get($this->callbackUri.'?trxref=ref_bound')->assertRedirectContains('payment-fail');

        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', $otherRequest->id)->value('is_paid'));
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_transaction_started_before_the_guard_settles_its_single_unbound_request(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', attributeId: '1730000001');
        DB::table('payment_requests')->where('id', $request->id)->update(['created_at' => now()->subDays(2)]);
        $this->verifications['ref_legacy'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_legacy', override: ['metadata' => ['orderID' => '1730000001']]);

        $this->get($this->callbackUri.'?trxref=ref_legacy')->assertRedirectContains('payment-success');

        $this->assertSame('ref_legacy', DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'NGN'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_a_legacy_transaction_matching_several_or_new_requests_is_refused_and_logged(): void
    {
        $customerId = $this->insertWalletCustomer();
        $newRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', attributeId: '1730000002');
        $this->verifications['ref_new'] = $this->successfulVerification(paymentRequest: $newRequest, reference: 'ref_new', override: ['metadata' => ['orderID' => '1730000002']]);
        foreach ([1, 2] as $index) {
            $shared = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'paystack', amount: 100, currency: 'NGN', attributeId: '1730000003');
            DB::table('payment_requests')->where('id', $shared->id)->update(['created_at' => now()->subDays(2)]);
        }
        $this->verifications['ref_shared'] = $this->successfulVerification(paymentRequest: $newRequest, reference: 'ref_shared', override: ['metadata' => ['orderID' => '1730000003']]);

        $this->get($this->callbackUri.'?trxref=ref_new')->assertRedirectContains('payment-fail');
        $this->get($this->callbackUri.'?trxref=ref_shared')->assertRedirectContains('payment-fail');

        $this->assertNotSettled(paymentRequest: $newRequest, customerId: $customerId);
        $this->assertSame(0, DB::table('payment_requests')->where('attribute_id', '1730000003')->where('is_paid', 1)->count());
        Log::shouldHaveReceived('critical')->with('Gateway payment received but not attributed to a payment request', Mockery::any())->twice();
    }

    public function test_a_reference_longer_than_the_transaction_column_is_refused(): void
    {
        $this->get($this->callbackUri.'?trxref='.str_repeat('r', 101))->assertRedirectContains('payment-fail');

        $this->assertRefusedFor(reason: 'reference-mismatch');
        Http::assertNothingSent();
    }

    public function test_callback_refuses_unknown_references_settles_once_and_a_reload_answers_success(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_good');
        $this->verifications['ref_good'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_good');

        $this->get($this->callbackUri.'?trxref=ref_unknown')->assertRedirectContains('payment-fail');
        $this->get($this->callbackUri.'?trxref=ref_good&reference=ref_good')->assertRedirectContains('payment-success');
        $balanceAfterPayment = $this->walletBalance(customerId: $customerId);
        $this->get($this->callbackUri.'?trxref=ref_good&reference=ref_good')->assertRedirectContains('payment-success');

        $this->assertSame(0, $this->addonControllerCalls);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'NGN'), $balanceAfterPayment, 0.0001);
        $this->assertEqualsWithDelta($balanceAfterPayment, $this->walletBalance(customerId: $customerId), 0.0001);
        Http::assertSent(fn ($sent) => $sent->url() === 'https://api.paystack.co/transaction/verify/ref_good' && $sent->hasHeader('Authorization', 'Bearer '.env('PAYSTACK_SECRET_KEY', 'sk_test')));
    }

    public function test_cancel_needs_the_requests_own_reference_and_an_unpaid_request(): void
    {
        $customerId = $this->insertWalletCustomer();
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', isPaid: 1, gatewayReference: 'ref_paid_cancel');
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_cancel');

        $this->get($this->cancelUri.'?payments_id='.$paidRequest->id.'&reference=ref_paid_cancel')->assertRedirectContains('payment-fail');
        $this->get($this->cancelUri.'?payments_id='.$request->id)->assertRedirectContains('payment-fail');
        $this->get($this->cancelUri.'?payments_id='.$request->id.'&reference=ref_paid_cancel')->assertRedirectContains('payment-fail');
        $this->assertSame(0, $this->addonControllerCalls);

        $this->get($this->cancelUri.'?payments_id='.$request->id.'&reference=ref_cancel')->assertOk()->assertSee('addon-cancelled');
    }

    public function test_the_real_addon_routes_are_guarded_and_the_callback_is_answered_by_core(): void
    {
        if ($this->realCallbackUri === null || $this->realPaymentUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paystack', amount: 100, currency: 'NGN', gatewayReference: 'ref_real');
        $this->verifications['ref_real'] = $this->successfulVerification(paymentRequest: $request, reference: 'ref_real');

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post($this->realPaymentUri.'?token='.$request->id, [...$this->paymentForm(paymentRequest: $request), 'amount' => '100'])
            ->assertRedirectContains('payment-fail');
        $this->get($this->realCallbackUri.'?trxref=ref_real&reference=ref_real')->assertRedirectContains('payment-success');

        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'NGN'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    private function paymentForm(PaymentRequest $paymentRequest): array
    {
        return [
            'email' => 'guard@example.com',
            'orderID' => (string) $paymentRequest->attribute_id,
            'amount' => '10000',
            'quantity' => '1',
            'currency' => 'NGN',
            'metadata' => json_encode(['orderID' => (string) $paymentRequest->attribute_id]),
            'reference' => 'ref_'.$paymentRequest->id,
        ];
    }

    private function successfulVerification(PaymentRequest $paymentRequest, string $reference, array $override = []): array
    {
        return [
            'status' => true,
            'message' => 'Verification successful',
            'data' => [
                ...[
                    'status' => 'success',
                    'reference' => $reference,
                    'amount' => 10000,
                    'currency' => 'NGN',
                    'metadata' => ['orderID' => (string) $paymentRequest->attribute_id, 'payment_request_id' => $paymentRequest->id],
                ],
                ...$override,
            ],
        ];
    }

    private function assertRefusedFor(string $reason): void
    {
        Log::shouldHaveReceived('warning')->with('payment_verification_failed', Mockery::on(fn (array $context): bool => $context['reason'] === $reason))->atLeast()->once();
    }
}
