<?php

namespace Tests\Feature\Security\Payment;

use App\Enums\BusinessModule;
use App\Events\OrderPaymentReceivedEvent;
use App\Http\Middleware\PaymentGatewayGuardMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Services\New\OrderService;
use App\Services\New\PaymentRequestGuardService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route as RouteRegistrar;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Modules\Auction\app\Events\AuctionClaimPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionEntryFeePaymentReceivedEvent;
use Modules\Wholesale\app\Events\DigitalPaymentReceivedEvent;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\InteractsWithAddonGatewayGuard;
use Tests\Feature\Payment\Support\StubHubtelPaymentController;
use Tests\TestCase;

class AddonGatewaySettlementGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAddonGatewayGuard;
    use InteractsWithApiTestEnvironment;

    private const ADDON_RAZOR_PAY_CONTROLLER = 'Modules\\Gateways\\app\\Http\\Controllers\\RazorPayController';

    private const ADDON_STRIPE_CONTROLLER = 'Modules\\Gateways\\app\\Http\\Controllers\\StripePaymentController';

    private const CORE_RAZOR_PAY_CONTROLLER = 'App\\Http\\Controllers\\Payment_Methods\\RazorPayController';

    private const HUBTEL_STUB_URI = '__payment-gateway-guard-test/hubtel/success';

    private const SWISH_STUB_URI = '__payment-gateway-guard-test/swish/callback';

    private const VIVA_STUB_URI = '__payment-gateway-guard-test/viva/success';

    private const SUCCESS_HOOKS = [
        'add_fund_to_wallet_success',
        'retail_payment_success',
        'wholesale_payment_success',
        'customer_order_edit_pay_due_amount_success',
        'auction_entry_fee_success',
        'auction_claim_payment_success',
        'auction_cod_commission_success',
        'auction_commission_payment_success',
    ];

    private ?string $crossSettledRequestId = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->prepareAddonGatewayGuard();
        StubHubtelPaymentController::$calls = 0;
        Http::preventStrayRequests();
        Http::fake([
            'api.mercadopago.com/users/me' => Http::response(['site_id' => 'MLB']),
            'api.mercadopago.com/v1/payments/*' => Http::response(['id' => 9001, 'status' => 'approved', 'transaction_amount' => 100, 'currency_id' => 'BRL']),
        ]);
        $this->storeGatewayCredentials(gateway: 'mercadopago', values: ['access_token' => 'TEST-token-'.uniqid()]);
    }

    public function test_a_settlement_verified_for_one_request_cannot_credit_another(): void
    {
        $successUri = $this->registerAddonStubRoute(name: 'mercadopago.success', methods: ['GET'], action: fn () => $this->settleLikeTheAddon(paymentRequestId: (string) $this->crossSettledRequestId, paymentMethod: 'mercadopago', transactionId: '9001'));
        $otherCustomerId = $this->insertWalletCustomer();
        $verifiedRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: '9001');
        $otherRequest = $this->insertTopUpRequest(customerId: $otherCustomerId, paymentMethod: 'mercadopago', amount: 100000, currency: 'BRL');
        $this->crossSettledRequestId = $otherRequest->id;

        $this->get($successUri.'?payment_id='.$verifiedRequest->id)->assertOk();

        $this->assertSame(1, $this->addonControllerCalls);
        $this->assertSame(0.0, $this->walletBalance(customerId: $otherCustomerId));
        $this->assertNull(DB::table('payment_requests')->where('id', $otherRequest->id)->value('unapplied_reason'));
    }

    public function test_every_success_hook_refuses_to_settle_from_a_guarded_route_without_verification(): void
    {
        Event::fake([OrderPaymentReceivedEvent::class, DigitalPaymentReceivedEvent::class, AuctionEntryFeePaymentReceivedEvent::class, AuctionClaimPaymentReceivedEvent::class, AuctionCommissionPaymentReceivedEvent::class]);
        $chargeUri = $this->registerAddonStubRoute(name: 'mercadopago.make_payment', methods: ['POST'], action: fn (Request $request) => $this->settleLikeTheAddon(paymentRequestId: (string) $request['payment_id'], paymentMethod: 'mercadopago', transactionId: 'mp_unverified'));
        $customerId = $this->insertWalletCustomer();

        foreach (self::SUCCESS_HOOKS as $hook) {
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL');
            DB::table('payment_requests')->where('id', $request->id)->update(['success_hook' => $hook]);

            $this->postJson($chargeUri.'?payment_id='.$request->id, ['transactionAmount' => 100])->assertOk();

            $this->assertSame(PaymentRequestGuardService::REASON_SETTLEMENT_UNVERIFIED, DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'), $hook);
        }

        $this->assertSame(count(self::SUCCESS_HOOKS), $this->addonControllerCalls);
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));
        Event::assertNotDispatched(OrderPaymentReceivedEvent::class);
        Event::assertNotDispatched(DigitalPaymentReceivedEvent::class);
        Event::assertNotDispatched(AuctionEntryFeePaymentReceivedEvent::class);
        Event::assertNotDispatched(AuctionClaimPaymentReceivedEvent::class);
        Event::assertNotDispatched(AuctionCommissionPaymentReceivedEvent::class);
    }

    public function test_an_addon_gateway_cannot_settle_a_request_created_for_another_gateway(): void
    {
        $this->registerHubtelStub();
        $customerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');

        $this->get('/'.self::HUBTEL_STUB_URI.'?payment_id='.$razorPayRequest->id.'&checkoutid=forged')->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertNotSettled(paymentRequest: $razorPayRequest, customerId: $customerId);
    }

    public function test_array_and_unlisted_id_fields_cannot_bypass_the_creation_snapshot(): void
    {
        $this->registerHubtelStub();
        $customerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');

        $this->get('/'.self::HUBTEL_STUB_URI.'?payment_id[]='.$razorPayRequest->id.'&checkoutid=forged')->assertRedirectContains('payment-fail');
        $this->get('/'.self::HUBTEL_STUB_URI.'/data?payment_data_id='.$razorPayRequest->id)->assertRedirectContains('payment-fail');
        $this->post('/'.self::HUBTEL_STUB_URI.'/momo', ['paymentID' => $razorPayRequest->id])->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertNotSettled(paymentRequest: $razorPayRequest, customerId: $customerId);
    }

    public function test_a_row_settled_by_an_unconfigured_lookup_is_refused_and_a_configured_lookup_passes(): void
    {
        $this->registerHubtelStub();
        $customerId = $this->insertWalletCustomer();
        $hubtelRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'hubtel', amount: 100, currency: 'GHS', transactionId: 'hub_ref_1');

        $this->get('/'.self::HUBTEL_STUB_URI.'/transaction?ref=hub_ref_1')->assertOk();

        $this->assertNull(DB::table('payment_requests')->where('id', $hubtelRequest->id)->value('unapplied_reason'));
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));

        $allowedCustomerId = $this->insertWalletCustomer();
        $allowedRequest = $this->insertTopUpRequest(customerId: $allowedCustomerId, paymentMethod: 'hubtel', amount: 100, currency: 'GHS', transactionId: 'hub_ref_2');
        config(['payment-gateway-guard.lookup_actions' => [StubHubtelPaymentController::class.'@callbackByTransaction' => ['source' => 'input', 'field' => 'ref', 'column' => 'transaction_id']]]);

        $this->get('/'.self::HUBTEL_STUB_URI.'/transaction?ref=hub_ref_2')->assertOk();

        $this->assertNull(DB::table('payment_requests')->where('id', $allowedRequest->id)->value('unapplied_reason'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'GHS'), $this->walletBalance(customerId: $allowedCustomerId), 0.0001);
    }

    public function test_a_forged_swish_style_callback_cannot_settle_another_gateways_or_an_ambiguous_row(): void
    {
        $this->registerSwishStub();
        $customerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', attributeId: '1730100001');
        foreach ([1, 2] as $index) {
            $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100002');
        }

        $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100001')->assertRedirectContains('payment-fail');
        $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100002')->assertRedirectContains('payment-fail');
        $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100009')->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertSame(0, DB::table('payment_requests')->whereIn('attribute_id', ['1730100001', '1730100002'])->where('is_paid', 1)->count());
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));
    }

    public function test_a_swish_style_callback_with_a_single_matching_row_settles(): void
    {
        $this->registerSwishStub();
        $customerId = $this->insertWalletCustomer();
        $swishRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100003');

        $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100003')->assertOk()->assertSee('swish-settled');

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $swishRequest->id)->value('is_paid'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'SEK'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_an_inactive_gateways_routes_are_refused(): void
    {
        $this->registerSwishStub();
        $this->deactivateGateway(gateway: 'swish');
        $customerId = $this->insertWalletCustomer();
        $swishRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100004');

        $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100004')->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertNotSettled(paymentRequest: $swishRequest, customerId: $customerId);
    }

    public function test_padding_the_request_with_decoy_ids_is_refused(): void
    {
        $this->registerHubtelStub();
        $customerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        $decoys = array_map(fn (): string => (string) Str::uuid(), range(1, 20));

        $this->get('/'.self::HUBTEL_STUB_URI.'?'.http_build_query(['decoy' => $decoys, 'payment_id' => $razorPayRequest->id, 'checkoutid' => 'forged']))->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertNotSettled(paymentRequest: $razorPayRequest, customerId: $customerId);
    }

    public function test_the_real_swish_and_viva_callbacks_refuse_forged_lookups_and_settle_their_own_row(): void
    {
        $swishCallbackUri = $this->addonRouteUri(name: 'swish.callback');
        $vivaSuccessUri = $this->addonRouteUri(name: 'viva.success');
        if ($swishCallbackUri === null || $vivaSuccessUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $this->activateGateway(gateway: 'swish');
        $this->activateGateway(gateway: 'viva_wallet');
        $victimCustomerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $victimCustomerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', transactionId: 'viva_order_forged', attributeId: '1730100005');

        $this->postSwishCallback(uri: $swishCallbackUri, reference: '1730100005')->assertRedirectContains('payment-fail');
        $this->get($vivaSuccessUri.'?s=viva_order_forged&t=forged')->assertRedirectContains('payment-fail');
        $this->assertNotSettled(paymentRequest: $razorPayRequest, customerId: $victimCustomerId);

        $customerId = $this->insertWalletCustomer();
        $swishRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100006');
        $this->postSwishCallback(uri: $swishCallbackUri, reference: '1730100006')->assertRedirect();

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $swishRequest->id)->value('is_paid'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'SEK'), $this->walletBalance(customerId: $customerId), 0.0001);

        $this->deactivateGateway(gateway: 'swish');
        $inactiveRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100007');
        $this->postSwishCallback(uri: $swishCallbackUri, reference: '1730100007')->assertRedirectContains('payment-fail');
        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', $inactiveRequest->id)->value('is_paid'));
    }

    public function test_an_addon_gateway_still_settles_a_request_created_for_itself(): void
    {
        $this->registerHubtelStub();
        $customerId = $this->insertWalletCustomer();
        $hubtelRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'hubtel', amount: 100, currency: 'GHS');

        $this->get('/'.self::HUBTEL_STUB_URI.'?payment_id='.$hubtelRequest->id.'&checkoutid=chk_1')->assertOk()->assertSee('hubtel-settled');

        $this->assertSame(1, StubHubtelPaymentController::$calls);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'GHS'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_the_real_hubtel_success_route_refuses_another_gateways_request_and_settles_its_own(): void
    {
        $hubtelSuccessUri = $this->addonRouteUri(name: 'hubtel.success');
        if ($hubtelSuccessUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $this->activateGateway(gateway: 'hubtel');
        $customerId = $this->insertWalletCustomer();
        $razorPayRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        $hubtelRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'hubtel', amount: 100, currency: 'GHS');

        $this->get($hubtelSuccessUri.'?payment_id='.$razorPayRequest->id.'&checkoutid=forged')->assertRedirectContains('payment-fail');
        $this->get($hubtelSuccessUri.'?payment_id[]='.$razorPayRequest->id.'&checkoutid=forged')->assertRedirectContains('payment-fail');
        $this->get($hubtelSuccessUri.'?payment_id='.$hubtelRequest->id.'&checkoutid=chk_real')->assertRedirect();

        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', $razorPayRequest->id)->value('is_paid'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'GHS'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_the_hook_guard_compares_the_settling_gateway_with_the_creation_snapshot(): void
    {
        $guardService = app(PaymentRequestGuardService::class);
        $customerId = $this->insertWalletCustomer();
        $settledByStripe = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'stripe', amount: 100, currency: 'INR', isPaid: 1, transactionId: 'pi_9');
        $paidRazorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', isPaid: 1, transactionId: 'pay_9');
        $unpaidRazorPayRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR');
        $paymobRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'paymob', amount: 100, currency: 'EGP', isPaid: 1, transactionId: 'pm_9');

        $reason = fn (string $paymentRequestId, ?string $controllerClass, ?string $method, mixed $verified = null, array $creationMethods = []): ?string => $guardService->getSettlementHookRefusalReason(
            paymentRequestId: $paymentRequestId,
            routeName: null,
            controllerClass: $controllerClass,
            controllerMethod: $method,
            verifiedSettlement: $verified,
            creationSnapshot: array_map(fn (string $paymentMethod): array => ['payment_method' => $paymentMethod, 'is_paid' => 0], $creationMethods),
        );

        $this->assertSame(PaymentRequestGuardService::REASON_SETTLEMENT_UNVERIFIED, $reason($settledByStripe->id, self::ADDON_STRIPE_CONTROLLER, 'success', null, [$settledByStripe->id => 'razor_pay']));
        $this->assertNull($reason($settledByStripe->id, self::ADDON_STRIPE_CONTROLLER, 'success', null, [$settledByStripe->id => 'stripe']));
        $this->assertNull($reason($paymobRequest->id, 'Modules\\Gateways\\app\\Http\\Controllers\\PaymobController', 'callback', null, [$paymobRequest->id => 'paymob_accept']));
        $this->assertSame(PaymentRequestGuardService::REASON_SETTLEMENT_UNVERIFIED, $reason($paidRazorPayRequest->id, self::ADDON_RAZOR_PAY_CONTROLLER, 'aRenamedAction'));
        $this->assertSame(PaymentRequestGuardService::REASON_NOT_PAID, $reason($unpaidRazorPayRequest->id, self::ADDON_RAZOR_PAY_CONTROLLER, 'verifyPayment', ['payment_request_id' => $unpaidRazorPayRequest->id, 'transaction_id' => '']));
        $this->assertNull($reason($paidRazorPayRequest->id, self::ADDON_RAZOR_PAY_CONTROLLER, 'verifyPayment', ['payment_request_id' => $paidRazorPayRequest->id, 'transaction_id' => 'pay_9']));
        $this->assertSame(PaymentRequestGuardService::REASON_SETTLEMENT_UNVERIFIED, $reason($paidRazorPayRequest->id, self::ADDON_RAZOR_PAY_CONTROLLER, 'verifyPayment', ['payment_request_id' => $paidRazorPayRequest->id, 'transaction_id' => 'pay_other']));
        $this->assertNull($reason($paidRazorPayRequest->id, self::CORE_RAZOR_PAY_CONTROLLER, 'verifyPayment'));
        $this->assertNull($reason($paidRazorPayRequest->id, null, null));
    }

    public function test_failure_hooks_do_nothing_for_a_paid_request(): void
    {
        $customerId = $this->insertWalletCustomer();
        $orderId = (int) DB::table('orders')->max('id') + random_int(100000, 900000);
        DB::table('orders')->insert([
            'id' => $orderId, 'business_module' => BusinessModule::RETAIL, 'customer_id' => $customerId, 'is_guest' => 0,
            'seller_id' => 1, 'seller_is' => 'admin', 'order_type' => 'default_type', 'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID, 'payment_method' => 'digital_payment', 'order_amount' => 100,
            'edit_due_amount' => 50, 'edit_return_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $historyId = (int) DB::table('order_edit_histories')->insertGetId([
            'order_id' => $orderId, 'edit_by' => 'admin', 'order_amount' => 150, 'order_due_amount' => 50,
            'order_due_payment_status' => 'unpaid', 'order_due_payment_method' => 'stripe', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'stripe', amount: 50, currency: 'USD', isPaid: 1, transactionId: 'pi_paid');
        DB::table('payment_requests')->where('id', $paidRequest->id)->update(['additional_data' => json_encode(['order_id' => $orderId])]);
        $stalePaymentData = [...$paidRequest->fresh()->toArray(), 'is_paid' => 0];

        customer_order_edit_pay_due_amount_failed($stalePaymentData);

        $this->assertSame('unpaid', DB::table('order_edit_histories')->where('id', $historyId)->value('order_due_payment_status'));
        $this->assertTrue(isGatewayFailureIgnored(paymentData: $stalePaymentData));
        $this->assertFalse(isGatewayFailureIgnored(paymentData: ['additional_data' => '{}']));
    }

    public function test_a_hook_called_outside_a_gateway_route_still_settles(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'razor_pay', amount: 100, currency: 'INR', isPaid: 1, transactionId: 'pay_core');

        add_fund_to_wallet_success($request);

        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'INR'), $this->walletBalance(customerId: $customerId), 0.0001);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('unapplied_reason'));
    }

    public function test_a_viva_style_rewrite_cannot_point_at_another_rows_transaction(): void
    {
        $this->registerVivaStub();
        $victimCustomerId = $this->insertWalletCustomer();
        $victimRequest = $this->insertTopUpRequest(customerId: $victimCustomerId, paymentMethod: 'stripe', amount: 100, currency: 'USD', isPaid: 1, transactionId: 'pi_victim');
        $attackerRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'viva_wallet', amount: 1, currency: 'EUR', transactionId: 'viva_order_attacker');

        $this->get('/'.self::VIVA_STUB_URI.'?s=viva_order_attacker&t=pi_victim')->assertRedirectContains('payment-fail');
        $this->get('/'.self::VIVA_STUB_URI.'?s=viva_order_attacker&t='.urlencode('bad value!'))->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertNull(DB::table('payment_requests')->where('id', $victimRequest->id)->value('unapplied_reason'));
        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', $attackerRequest->id)->value('is_paid'));
    }

    public function test_a_hook_refusal_never_writes_to_a_row_outside_the_requests_snapshot(): void
    {
        $this->registerVivaStub();
        $victimRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'stripe', amount: 100, currency: 'USD', isPaid: 1, transactionId: 'pi_victim_hook');
        $attackerRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'viva_wallet', amount: 1, currency: 'EUR', transactionId: 'viva_order_hook');
        config(['payment-gateway-guard.lookup_actions.'.StubHubtelPaymentController::class.'@vivaSuccess' => ['source' => 'input', 'field' => 's', 'column' => 'transaction_id']]);

        $this->get('/'.self::VIVA_STUB_URI.'?s=viva_order_hook&t=pi_victim_hook');

        $this->assertNull(DB::table('payment_requests')->where('id', $victimRequest->id)->value('unapplied_reason'));
        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $victimRequest->id)->value('is_paid'));
        $this->assertNotNull($attackerRequest);
    }

    public function test_the_real_viva_success_route_cannot_flag_a_victims_paid_row(): void
    {
        $vivaSuccessUri = $this->addonRouteUri(name: 'viva.success');
        if ($vivaSuccessUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $this->activateGateway(gateway: 'viva_wallet');
        $victimRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'stripe', amount: 100, currency: 'USD', isPaid: 1, transactionId: 'pi_victim_poc');
        DB::table('payment_requests')->where('id', $victimRequest->id)->update(['id' => '00000000-0000-4000-8000-000000000001']);
        $attackerRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'viva_wallet', amount: 1, currency: 'EUR', transactionId: 'viva_order_attacker_poc');
        DB::table('payment_requests')->where('id', $attackerRequest->id)->update(['id' => 'ffffffff-0000-4000-8000-000000000001']);

        $this->get($vivaSuccessUri.'?s=viva_order_attacker_poc&t=pi_victim_poc')->assertRedirectContains('payment-fail');

        $this->assertNull(DB::table('payment_requests')->where('id', '00000000-0000-4000-8000-000000000001')->value('unapplied_reason'));
        $this->assertSame(0, (int) DB::table('payment_requests')->where('id', 'ffffffff-0000-4000-8000-000000000001')->value('is_paid'));
    }

    public function test_a_swish_style_rewrite_cannot_make_a_victims_esewa_lookup_ambiguous(): void
    {
        $this->registerSwishStub();
        $victimRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'esewa', amount: 100, currency: 'NPR', transactionId: 'esewa-uuid-victim');
        $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'swish', amount: 1, currency: 'SEK', attributeId: '1730100010');

        $this->call('POST', '/'.self::SWISH_STUB_URI, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['id' => 'esewa-uuid-victim', 'payeePaymentReference' => '1730100010', 'status' => 'PAID']))
            ->assertRedirectContains('payment-fail');

        $this->assertSame(0, StubHubtelPaymentController::$calls);
        $this->assertSame(1, DB::table('payment_requests')->where('transaction_id', 'esewa-uuid-victim')->count());
        $lookup = app(PaymentRequestGuardService::class)->resolveLookupAction(
            lookup: config('payment-gateway-guard.lookup_actions')['Modules\\Gateways\\app\\Http\\Controllers\\EsewaPaymentController@verify'],
            value: 'esewa-uuid-victim',
            gatewayKey: 'esewa',
        );
        $this->assertNull($lookup['reason']);
        $this->assertArrayHasKey($victimRequest->id, $lookup['snapshot']);
    }

    public function test_a_refused_paid_swish_notification_is_reported_and_refusals_redirect_without_the_row(): void
    {
        Log::spy();
        $this->registerSwishStub();
        foreach ([1, 2] as $index) {
            $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'swish', amount: 100, currency: 'SEK', attributeId: '1730100011');
        }

        $response = $this->postSwishCallback(uri: '/'.self::SWISH_STUB_URI, reference: '1730100011');

        $response->assertRedirect(route('payment-fail'));
        Log::shouldHaveReceived('critical')->with('Gateway payment received but not attributed to a payment request', Mockery::on(fn (array $context): bool => $context['reference'] === '1730100011' && $context['gateway'] === 'swish'))->once();
    }

    public function test_the_viva_fail_route_needs_a_single_unpaid_viva_row(): void
    {
        $vivaFailUri = $this->addonRouteUri(name: 'viva.fail');
        if ($vivaFailUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $this->activateGateway(gateway: 'viva_wallet');
        $paidRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'viva_wallet', amount: 100, currency: 'EUR', isPaid: 1, transactionId: 'viva_order_paid');
        $otherGatewayRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'stripe', amount: 100, currency: 'USD', transactionId: 'viva_order_stripe');

        $this->get($vivaFailUri.'?s=viva_order_paid')->assertRedirect(route('payment-fail'));
        $this->get($vivaFailUri.'?s=viva_order_stripe')->assertRedirect(route('payment-fail'));
        $this->get($vivaFailUri.'?s=viva_order_unknown')->assertRedirect(route('payment-fail'));

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paidRequest->id)->value('is_paid'));
        $this->assertNotNull($otherGatewayRequest);
    }

    public function test_every_addon_payment_controller_is_mapped_to_its_gateway_key(): void
    {
        $controllerDirectory = base_path('Modules/Gateways/app/Http/Controllers');
        if (! is_dir($controllerDirectory)) {
            $this->markTestSkipped('The Gateways addon is not installed on this install.');
        }

        $mappedControllers = array_keys(config('payment-gateway-guard.addon_gateway_keys'));
        foreach (glob($controllerDirectory.'/*.php') as $file) {
            $source = (string) file_get_contents($file);
            if (! str_contains($source, 'success_hook') && ! str_contains($source, 'payment_response(')) {
                continue;
            }

            $this->assertContains('Modules\\Gateways\\app\\Http\\Controllers\\'.basename($file, '.php'), $mappedControllers, basename($file).' settles payments but is not in payment-gateway-guard.addon_gateway_keys');
        }
    }

    public function test_the_guard_is_attached_to_every_listed_route_of_the_installed_gateways_addon(): void
    {
        $gatewayControllers = config('payment-gateway-guard.gateways');
        $addonRoutes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => in_array($route->getControllerClass(), $gatewayControllers, true))
            ->keyBy(fn (Route $route): string => (string) $route->getName());

        if ($addonRoutes->isEmpty()) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $this->assertContains(PaymentGatewayGuardMiddleware::class, app('router')->getMiddlewareGroups()['web']);

        foreach (config('payment-gateway-guard.routes') as $name => $guardedRoute) {
            $route = $addonRoutes->get($name);

            $this->assertNotNull($route, "The addon no longer has the route {$name}.");
            $this->assertSame($gatewayControllers[$guardedRoute['gateway']], $route->getControllerClass(), $name);
            $this->assertSame($guardedRoute['action'], $route->getActionMethod(), $name);
            $this->assertContains('web', $route->middleware(), $name);
            $this->assertSame($name, app(PaymentRequestGuardService::class)->getGuardedRoute(routeName: $route->getName(), controllerClass: $route->getControllerClass(), controllerMethod: $route->getActionMethod())['name']);
        }

        foreach (array_keys(config('payment-gateway-guard.addon_gateway_keys')) as $controllerClass) {
            $this->assertTrue(class_exists($controllerClass), $controllerClass);
        }
    }

    private function registerVivaStub(): void
    {
        $this->activateGateway(gateway: 'viva_wallet');
        config([
            'payment-gateway-guard.addon_controller_namespaces' => ['Modules\\Gateways\\', 'Tests\\Feature\\Payment\\Support\\'],
            'payment-gateway-guard.addon_gateway_keys.'.StubHubtelPaymentController::class => 'viva_wallet',
            'payment-gateway-guard.lookup_actions.'.StubHubtelPaymentController::class.'@vivaSuccess' => ['source' => 'input', 'field' => 's', 'column' => 'transaction_id', 'rewrite' => ['source' => 'input', 'field' => 't']],
        ]);

        RouteRegistrar::middleware('web')->get(self::VIVA_STUB_URI, [StubHubtelPaymentController::class, 'vivaSuccess']);
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function registerSwishStub(): void
    {
        $this->activateGateway(gateway: 'swish');
        config([
            'payment-gateway-guard.addon_controller_namespaces' => ['Modules\\Gateways\\', 'Tests\\Feature\\Payment\\Support\\'],
            'payment-gateway-guard.addon_gateway_keys.'.StubHubtelPaymentController::class => 'swish',
            'payment-gateway-guard.lookup_actions.'.StubHubtelPaymentController::class.'@swishCallback' => [
                'source' => 'json',
                'field' => 'payeePaymentReference',
                'column' => 'attribute_id',
                'rewrite' => ['source' => 'json', 'field' => 'id'],
                'paid_status' => ['field' => 'status', 'value' => 'PAID'],
            ],
        ]);

        RouteRegistrar::middleware('web')->post(self::SWISH_STUB_URI, [StubHubtelPaymentController::class, 'swishCallback'])->withoutMiddleware([VerifyCsrfToken::class]);
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function postSwishCallback(string $uri, string $reference): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['id' => 'swish_'.$reference, 'payeePaymentReference' => $reference, 'status' => 'PAID']));
    }

    private function registerHubtelStub(): void
    {
        $this->activateGateway(gateway: 'hubtel');
        config([
            'payment-gateway-guard.addon_controller_namespaces' => ['Modules\\Gateways\\', 'Tests\\Feature\\Payment\\Support\\'],
            'payment-gateway-guard.addon_gateway_keys.'.StubHubtelPaymentController::class => 'hubtel',
        ]);

        RouteRegistrar::middleware('web')->get(self::HUBTEL_STUB_URI, [StubHubtelPaymentController::class, 'success']);
        RouteRegistrar::middleware('web')->get(self::HUBTEL_STUB_URI.'/data', [StubHubtelPaymentController::class, 'callbackByPaymentDataId']);
        RouteRegistrar::middleware('web')->post(self::HUBTEL_STUB_URI.'/momo', [StubHubtelPaymentController::class, 'callbackByPaymentId'])->withoutMiddleware([VerifyCsrfToken::class]);
        RouteRegistrar::middleware('web')->get(self::HUBTEL_STUB_URI.'/transaction', [StubHubtelPaymentController::class, 'callbackByTransaction']);
        app('router')->getRoutes()->refreshNameLookups();
    }
}
