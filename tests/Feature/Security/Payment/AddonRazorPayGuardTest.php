<?php

namespace Tests\Feature\Security\Payment;

use App\Services\Cache\AppCache;
use App\Services\New\PaymentRequestGuardService;
use ArrayObject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Razorpay\Api\Api;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\InteractsWithAddonGatewayGuard;
use Tests\TestCase;

class AddonRazorPayGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAddonGatewayGuard;
    use InteractsWithApiTestEnvironment;

    private const CAPTURED_PAYMENT = ['id' => 'pay_1', 'status' => 'captured', 'amount' => 10000, 'currency' => 'INR', 'order_id' => 'order_A'];

    public static array $payment = [];

    public static array $createdOrders = [];

    public static array $captures = [];

    public static string $captureStatus = 'captured';

    public static ?array $paymentAfterCapture = null;

    public static int $hookFailures = 0;

    private string $createOrderUri;

    private string $verifyPaymentUri;

    private string $callbackUri;

    private string $paymentUri;

    private string $cancelUri;

    private ?string $realVerifyPaymentUri;

    private ?string $realCreateOrderUri;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->prepareAddonGatewayGuard();
        Log::spy();
        self::$createdOrders = [];
        self::$captures = [];
        self::$captureStatus = 'captured';
        self::$paymentAfterCapture = null;
        self::$hookFailures = 0;
        self::$payment = self::CAPTURED_PAYMENT;
        config(['payment-gateway-guard.unbound_order_cutoff' => now()->subHour()->toDateTimeString()]);
        $this->storeGatewayCredentials(gateway: 'razor_pay', values: ['api_key' => 'rzp_test_key', 'api_secret' => 'rzp_test_secret']);
        $this->bindFakeApi();

        $this->realVerifyPaymentUri = $this->addonRouteUri(name: 'razor-pay.verify-payment');
        $this->realCreateOrderUri = $this->addonRouteUri(name: 'razor-pay.create-order');
        $addonResponse = fn () => 'addon-reached';
        $this->createOrderUri = $this->registerAddonStubRoute(name: 'razor-pay.create-order', methods: ['POST'], action: $addonResponse);
        $this->verifyPaymentUri = $this->registerAddonStubRoute(name: 'razor-pay.verify-payment', methods: ['GET', 'POST'], action: $addonResponse);
        $this->callbackUri = $this->registerAddonStubRoute(name: 'razor-pay.callback', methods: ['POST'], action: $addonResponse);
        $this->paymentUri = $this->registerAddonStubRoute(name: 'razor-pay.payment', methods: ['POST'], action: $addonResponse);
        $this->cancelUri = $this->registerAddonStubRoute(name: 'razor-pay.cancel', methods: ['GET'], action: $addonResponse);
    }

    public function test_create_order_refuses_a_tampered_amount_currency_or_unknown_or_paid_request(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', isPaid: 1);

        foreach ([
            [['payment_request_id' => $request->id, 'payment_amount' => '1', 'currency_code' => 'INR'], 'amount-mismatch'],
            [['payment_request_id' => $request->id, 'payment_amount' => '100', 'currency_code' => 'USD'], 'currency-mismatch'],
            [['payment_request_id' => $request->id, 'payment_amount' => '100'], 'currency-mismatch'],
            [['payment_request_id' => '7b0b8b8e-0000-4000-8000-000000000000', 'payment_amount' => '100', 'currency_code' => 'INR'], 'payment-request-not-found'],
            [['payment_request_id' => $paidRequest->id, 'payment_amount' => '100', 'currency_code' => 'INR'], 'already-paid'],
        ] as [$body, $reason]) {
            $this->postJson($this->createOrderUri, $body)->assertOk()->assertJson(['status' => false]);
            $this->assertRefusedFor(reason: $reason);
        }

        $this->assertSame([], self::$createdOrders);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference'));
        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_create_order_builds_the_order_from_the_stored_amount_and_binds_it_to_the_request(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'razor_pay', amount: '19.990000000000', currency: 'INR');

        $this->postJson($this->createOrderUri, ['payment_request_id' => $request->id, 'payment_amount' => $request->payment_amount, 'currency_code' => 'inr'])
            ->assertOk()
            ->assertJson(['status' => true, 'payment_request_id' => $request->id, 'order_id' => 'order_new', 'amount' => 1999, 'currency' => 'INR']);
        $this->postJson($this->createOrderUri, ['payment_request_id' => $request->id, 'payment_amount' => '19.99', 'currency_code' => 'INR'])
            ->assertJson(['status' => true, 'order_id' => 'order_new', 'amount' => 1999]);

        $this->assertCount(1, self::$createdOrders);
        $this->assertSame(1999, self::$createdOrders[0]['amount']);
        $this->assertSame('order_new', DB::table('payment_requests')->where('id', $request->id)->value('gateway_reference'));
        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_create_order_in_a_three_decimal_currency_sends_whole_tens_and_refuses_other_amounts(): void
    {
        $customerId = $this->insertWalletCustomer();
        $chargeable = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: '295.990', currency: 'KWD');
        $unchargeable = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: '295.991', currency: 'KWD');

        $this->postJson($this->createOrderUri, ['payment_request_id' => $chargeable->id, 'payment_amount' => '295.990', 'currency_code' => 'KWD'])->assertJson(['status' => true, 'amount' => 295990, 'currency' => 'KWD']);
        $this->postJson($this->createOrderUri, ['payment_request_id' => $unchargeable->id, 'payment_amount' => '295.991', 'currency_code' => 'KWD'])
            ->assertJson(['status' => false, 'message' => translate('Razorpay cannot charge this amount in this currency')]);

        $this->assertCount(1, self::$createdOrders);
        $this->assertRefusedFor(reason: PaymentRequestGuardService::REASON_AMOUNT_NOT_CHARGEABLE);
    }

    public function test_a_payment_on_another_order_or_not_captured_is_refused_without_marking_the_request(): void
    {
        foreach ([
            [['order_id' => 'order_other'], 'reference-mismatch'],
            [['status' => 'created'], 'not-captured'],
            [['id' => 'pay_other'], 'reference-mismatch'],
        ] as $index => [$override, $reason]) {
            $orderId = 'order_refused_'.$index;
            $customerId = $this->insertWalletCustomer();
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: $orderId);
            self::$payment = [...self::CAPTURED_PAYMENT, 'order_id' => $orderId, ...$override];

            $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => $orderId]))->assertRedirectContains('payment-fail');

            $this->assertRefusedFor(reason: $reason);
            $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
            $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
        }
    }

    public function test_a_captured_payment_on_the_requests_order_with_a_different_amount_or_currency_is_marked_unapplied(): void
    {
        foreach ([[['amount' => 5000], 'amount-mismatch'], [['currency' => 'USD'], 'currency-mismatch']] as $index => [$override, $reason]) {
            $orderId = 'order_unapplied_'.$index;
            $paymentId = 'pay_unapplied_'.$index;
            $customerId = $this->insertWalletCustomer();
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: $orderId);
            self::$payment = [...self::CAPTURED_PAYMENT, 'id' => $paymentId, 'order_id' => $orderId, ...$override];

            $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => $paymentId, 'order_id' => $orderId]))->assertRedirectContains('payment-fail');

            $this->assertUnapplied(paymentRequest: $request, customerId: $customerId, reason: $reason);
        }
    }

    public function test_a_request_from_before_the_guard_without_an_order_is_marked_unapplied(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        DB::table('payment_requests')->where('id', $request->id)->update(['created_at' => now()->subDays(2)]);
        self::$payment['order_id'] = 'order_addon_made';

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_addon_made']))->assertRedirectContains('payment-fail');

        $this->assertUnapplied(paymentRequest: $request, customerId: $customerId, reason: 'reference-mismatch');
    }

    public function test_an_unbound_request_created_after_the_cutoff_is_refused_without_writing(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        self::$payment['order_id'] = 'order_unbound';

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_unbound']))->assertRedirectContains('payment-fail');

        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_payment_on_an_order_bound_to_another_request_cannot_flag_an_unbound_old_request(): void
    {
        $customerId = $this->insertWalletCustomer();
        $victimRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        DB::table('payment_requests')->where('id', $victimRequest->id)->update(['created_at' => now()->subDays(2)]);
        $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'razor_pay', amount: 1, currency: 'INR', gatewayReference: 'order_attacker');
        self::$payment = [...self::CAPTURED_PAYMENT, 'amount' => 100, 'order_id' => 'order_attacker'];

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $victimRequest->id, 'payment_id' => 'pay_1']))->assertRedirectContains('payment-fail');

        $this->assertRefusedFor(reason: PaymentRequestGuardService::REASON_REFERENCE_IN_USE);
        $this->assertNotSettled(paymentRequest: $victimRequest, customerId: $customerId);
        $this->assertNull(DB::table('payment_requests')->where('id', $victimRequest->id)->value('unapplied_reason'));
    }

    public function test_a_failed_payment_on_an_unbound_request_is_refused_without_running_the_failure_hook(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        DB::table('payment_requests')->where('id', $request->id)->update(['created_at' => now()->subDays(2), 'failure_hook' => __NAMESPACE__.'\\recordAddonRazorPayFailureHook']);
        self::$payment = [...self::CAPTURED_PAYMENT, 'status' => 'failed', 'order_id' => 'order_unbound_failed'];
        AddonRazorPayFailureHookCalls::$calls = 0;

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1']))->assertRedirectContains('payment-fail');

        $this->assertSame(0, AddonRazorPayFailureHookCalls::$calls);
        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
    }

    public function test_an_authorized_payment_is_captured_by_core_before_it_settles(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        self::$payment['status'] = 'authorized';

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']))->assertRedirectContains('payment-success');

        $this->assertSame([['amount' => 10000, 'currency' => 'INR']], self::$captures);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_a_capture_that_raced_an_auto_capture_settles_after_a_refetch(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        self::$payment['status'] = 'authorized';
        self::$captureStatus = 'error';
        self::$paymentAfterCapture = self::CAPTURED_PAYMENT;

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']))->assertRedirectContains('payment-success');

        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_a_capture_timeout_is_refused_without_writing_so_a_retry_settles(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        $query = http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']);
        self::$payment['status'] = 'authorized';
        self::$captureStatus = 'error';
        self::$paymentAfterCapture = [];

        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-fail');

        $this->assertRefusedFor(reason: PaymentRequestGuardService::REASON_PROVIDER_UNAVAILABLE);
        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));

        self::$payment = self::CAPTURED_PAYMENT;
        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-success');
        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $request->id)->value('is_paid'));
    }

    public function test_a_hook_that_throws_after_capture_marks_the_request_unapplied_and_never_settles_twice(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        DB::table('payment_requests')->where('id', $request->id)->update(['success_hook' => __NAMESPACE__.'\\failOnceThenCreditAddonRazorPayTopUp']);
        self::$hookFailures = 1;
        $query = http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']);

        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-fail');

        $this->assertRefusedFor(reason: PaymentRequestGuardService::REASON_SETTLEMENT_FAILED);
        $this->assertUnapplied(paymentRequest: $request, customerId: $customerId, reason: 'settlement-failed');

        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-fail');
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));
        $this->assertSame(0, self::$hookFailures);
    }

    public function test_a_second_captured_payment_on_a_paid_request_is_reported(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'razor_pay', amount: 100, currency: 'INR', isPaid: 1, gatewayReference: 'order_A', transactionId: 'pay_first');

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']))->assertRedirectContains('payment-fail');

        Log::shouldHaveReceived('critical')->with('Gateway payment received but not attributed to a payment request', Mockery::on(fn (array $context): bool => $context['reference'] === 'pay_1' && $context['payment_request_id'] === $request->id))->once();
    }

    public function test_a_held_payment_on_an_unbound_new_request_is_reported(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        self::$payment['order_id'] = 'order_unbound_new';

        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1']))->assertRedirectContains('payment-fail');

        Log::shouldHaveReceived('critical')->with('Gateway payment received but not attributed to a payment request', Mockery::any())->once();
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_an_invalid_cutoff_falls_back_to_the_install_time_without_failing(): void
    {
        $guardService = app(PaymentRequestGuardService::class);

        $this->assertSame('2026-11-01 10:00:00', $guardService->resolveUnboundCutoff(override: 'not a date', installedAt: '2026-11-01 10:00:00')->toDateTimeString());
        $this->assertSame('2026-11-02 00:00:00', $guardService->resolveUnboundCutoff(override: '2026-11-02 00:00:00', installedAt: '2026-11-01 10:00:00')->toDateTimeString());
        $this->assertSame('2026-11-01 10:00:00', $guardService->resolveUnboundCutoff(override: '2026-11-02', installedAt: '2026-11-01 10:00:00')->toDateTimeString());
        $this->assertSame(0, $guardService->resolveUnboundCutoff(override: null, installedAt: null)->getTimestamp());
        Log::shouldHaveReceived('warning')->with('payment_gateway_guard_cutoff_invalid', Mockery::any())->twice();
    }

    public function test_verify_payment_settles_once_in_core_a_reload_answers_success_and_the_addon_is_never_reached(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        $query = http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A', 'signature' => 'any']);

        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-success');
        $balanceAfterPayment = $this->walletBalance(customerId: $customerId);
        $this->get($this->verifyPaymentUri.'?'.$query)->assertRedirectContains('payment-success');
        $this->get($this->verifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_2', 'order_id' => 'order_A']))->assertRedirectContains('payment-fail');

        $this->assertSame(0, $this->addonControllerCalls);
        $this->assertSame('pay_1', DB::table('payment_requests')->where('id', $request->id)->value('transaction_id'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $balanceAfterPayment, 0.0001);
        $this->assertEqualsWithDelta($balanceAfterPayment, $this->walletBalance(customerId: $customerId), 0.0001);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_settlement_already_in_progress_for_the_request_is_refused(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');
        $query = http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_A']);

        $response = AppCache::lock(
            key: PaymentRequestGuardService::SETTLEMENT_LOCK_PREFIX.$request->id,
            seconds: 10,
            callback: fn () => $this->get($this->verifyPaymentUri.'?'.$query),
        );

        $response->assertRedirectContains('payment-fail');
        $this->assertRefusedFor(reason: PaymentRequestGuardService::REASON_SETTLEMENT_IN_PROGRESS);
        $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
    }

    public function test_callback_resolves_the_request_from_its_order_and_payment_route_settles_by_id(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_A');

        $this->post($this->callbackUri, ['razorpay_payment_id' => 'pay_1'])->assertRedirectContains('payment-fail');
        $this->post($this->callbackUri, ['razorpay_payment_id' => 'pay_1', 'razorpay_order_id' => 'order_A'])->assertRedirectContains('payment-success');
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $customerId), 0.0001);

        $otherCustomerId = $this->insertWalletCustomer();
        $otherRequest = $this->insertTopUpRequest(customerId: $otherCustomerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', gatewayReference: 'order_B');
        self::$payment = [...self::CAPTURED_PAYMENT, 'id' => 'pay_2', 'order_id' => 'order_B'];
        $this->post($this->paymentUri, ['payment_id' => $otherRequest->id, 'razorpay_payment_id' => 'pay_2'])->assertRedirectContains('payment-success');

        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $otherCustomerId), 0.0001);
        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_cancel_refuses_unknown_and_paid_requests_and_passes_an_unpaid_one(): void
    {
        $customerId = $this->insertWalletCustomer();
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', isPaid: 1);
        $unpaidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');

        $this->get($this->cancelUri.'?payment_id='.$paidRequest->id)->assertRedirectContains('payment-fail');
        $this->get($this->cancelUri.'?payment_id=7b0b8b8e-0000-4000-8000-000000000000')->assertRedirectContains('payment-fail');
        $this->assertSame(0, $this->addonControllerCalls);

        $this->get($this->cancelUri.'?payment_id='.$unpaidRequest->id)->assertOk()->assertSee('addon-reached');
    }

    public function test_the_real_addon_routes_are_answered_by_core(): void
    {
        if ($this->realVerifyPaymentUri === null || $this->realCreateOrderUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');

        $this->postJson($this->realCreateOrderUri, ['payment_request_id' => $request->id, 'payment_amount' => '1', 'currency_code' => 'INR'])->assertJson(['status' => false]);
        $this->postJson($this->realCreateOrderUri, ['payment_request_id' => $request->id, 'payment_amount' => '100', 'currency_code' => 'INR'])->assertJson(['status' => true, 'order_id' => 'order_new', 'amount' => 10000]);
        self::$payment['order_id'] = 'order_new';
        $this->get($this->realVerifyPaymentUri.'?'.http_build_query(['payment_request_id' => $request->id, 'payment_id' => 'pay_1', 'order_id' => 'order_new']))->assertRedirectContains('payment-success');

        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    private function assertRefusedFor(string $reason): void
    {
        Log::shouldHaveReceived('warning')->with('payment_verification_failed', Mockery::on(fn (array $context): bool => $context['reason'] === $reason))->atLeast()->once();
    }

    private function bindFakeApi(): void
    {
        $fakeApi = new class('rzp_test_key', 'rzp_test_secret') extends Api
        {
            public function __get($name)
            {
                return match ($name) {
                    'payment' => new class
                    {
                        public function fetch(string $paymentId): ArrayObject
                        {
                            if (AddonRazorPayGuardTest::$payment === []) {
                                throw new RuntimeException('Fetch timed out');
                            }

                            return new class(AddonRazorPayGuardTest::$payment) extends ArrayObject
                            {
                                public function capture(array $attributes): ArrayObject
                                {
                                    AddonRazorPayGuardTest::$captures[] = $attributes;
                                    if (AddonRazorPayGuardTest::$paymentAfterCapture !== null) {
                                        AddonRazorPayGuardTest::$payment = AddonRazorPayGuardTest::$paymentAfterCapture;
                                    }
                                    if (AddonRazorPayGuardTest::$captureStatus === 'error') {
                                        throw new RuntimeException('Capture timed out');
                                    }

                                    return new ArrayObject(['status' => AddonRazorPayGuardTest::$captureStatus]);
                                }
                            };
                        }
                    },
                    'order' => new class
                    {
                        public function create(array $attributes): ArrayObject
                        {
                            AddonRazorPayGuardTest::$createdOrders[] = $attributes;

                            return new ArrayObject(['id' => 'order_new', ...$attributes]);
                        }
                    },
                };
            }
        };

        $this->app->bind(Api::class, fn () => $fakeApi);
    }
}

final class AddonRazorPayFailureHookCalls
{
    public static int $calls = 0;
}

function recordAddonRazorPayFailureHook(mixed $paymentData): void
{
    AddonRazorPayFailureHookCalls::$calls++;
}

function failOnceThenCreditAddonRazorPayTopUp(mixed $paymentData): void
{
    if (AddonRazorPayGuardTest::$hookFailures > 0) {
        AddonRazorPayGuardTest::$hookFailures--;

        throw new RuntimeException('Hook failed');
    }

    add_fund_to_wallet_success($paymentData);
}
