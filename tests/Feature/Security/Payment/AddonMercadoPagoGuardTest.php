<?php

namespace Tests\Feature\Security\Payment;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\InteractsWithAddonGatewayGuard;
use Tests\TestCase;

class AddonMercadoPagoGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAddonGatewayGuard;
    use InteractsWithApiTestEnvironment;

    private const PAYMENT_ENDPOINT = 'api.mercadopago.com/v1/payments/*';

    private const ACCOUNT_ENDPOINT = 'api.mercadopago.com/users/me';

    private const APPROVED_PAYMENT = ['id' => 9001, 'status' => 'approved', 'transaction_amount' => 100, 'currency_id' => 'BRL'];

    private array $gatewayPayment = self::APPROVED_PAYMENT;

    private ?string $accountSite = 'MLB';

    private string $makePaymentUri;

    private string $successUri;

    private string $failedUri;

    private ?string $realSuccessUri;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->prepareAddonGatewayGuard();
        Log::spy();
        Http::preventStrayRequests();
        Http::fake([
            self::ACCOUNT_ENDPOINT => fn () => $this->accountSite === null ? Http::response([], 401) : Http::response(['id' => 1, 'site_id' => $this->accountSite]),
            self::PAYMENT_ENDPOINT => fn () => Http::response($this->gatewayPayment),
        ]);
        $this->storeGatewayCredentials(gateway: 'mercadopago', values: ['access_token' => 'TEST-token-'.uniqid(), 'public_key' => 'TEST-public']);

        $this->realSuccessUri = $this->addonRouteUri(name: 'mercadopago.success');
        $this->makePaymentUri = $this->registerAddonStubRoute(name: 'mercadopago.make_payment', methods: ['POST'], action: function (Request $request) {
            DB::table('payment_requests')->where('id', (string) $request['payment_id'])->update(['transaction_id' => '9001']);

            return response()->json(['status' => 'approved', 'id' => 9001]);
        });
        $this->successUri = $this->registerAddonStubRoute(name: 'mercadopago.success', methods: ['GET'], action: fn (Request $request) => $this->settleLikeTheAddon(
            paymentRequestId: (string) $request['payment_id'],
            paymentMethod: 'mercadopago',
            transactionId: (string) DB::table('payment_requests')->where('id', (string) $request['payment_id'])->value('transaction_id'),
        ));
        $this->failedUri = $this->registerAddonStubRoute(name: 'mercadopago.failed', methods: ['GET'], action: fn () => 'addon-failed');
    }

    public function test_make_payment_refuses_a_tampered_amount_and_unknown_paid_or_already_charged_requests(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL');
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', isPaid: 1);
        $chargedRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: '8001');

        foreach ([
            [$request->id, 1, 'amount-mismatch'],
            [$request->id, 99.99, 'amount-mismatch'],
            [$request->id, 'abc', 'amount-mismatch'],
            [$paidRequest->id, 100, 'already-paid'],
            [$chargedRequest->id, 100, 'already-charged'],
            ['7b0b8b8e-0000-4000-8000-000000000000', 100, 'payment-request-not-found'],
        ] as [$paymentRequestId, $amount, $reason]) {
            $this->postJson($this->makePaymentUri.'?payment_id='.$paymentRequestId, ['transactionAmount' => $amount, 'token' => 'card'])
                ->assertOk()
                ->assertJson(['status' => 'rejected'])
                ->assertJsonStructure(['error']);
            $this->assertRefusedFor(reason: $reason);
        }

        $this->assertSame(0, $this->addonControllerCalls);
        $this->assertNull(DB::table('payment_requests')->where('id', $request->id)->value('transaction_id'));
    }

    public function test_make_payment_refuses_a_request_in_another_currency_than_the_mercadopago_account(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'mercadopago', amount: 100, currency: 'USD');

        $this->postJson($this->makePaymentUri.'?payment_id='.$request->id, ['transactionAmount' => 100])->assertJson(['status' => 'rejected']);

        $this->assertRefusedFor(reason: 'currency-mismatch');
        $this->assertSame(0, $this->addonControllerCalls);
        Http::assertSent(fn ($sent) => $sent->url() === 'https://api.mercadopago.com/users/me');
    }

    public function test_make_payment_refuses_before_charging_when_the_account_currency_cannot_be_read(): void
    {
        $this->accountSite = null;
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'mercadopago', amount: 100, currency: 'BRL');

        $this->postJson($this->makePaymentUri.'?payment_id='.$request->id, ['transactionAmount' => 100])->assertJson(['status' => 'rejected']);

        $this->assertRefusedFor(reason: 'provider-unavailable');
        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_make_payment_with_the_stored_amount_reaches_the_addon_with_the_stored_value(): void
    {
        $request = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'mercadopago', amount: '100.004000000000', currency: 'BRL');

        $this->postJson($this->makePaymentUri.'?payment_id='.$request->id, ['transactionAmount' => 100, 'token' => 'card'])->assertJson(['status' => 'approved']);

        $this->assertSame(1, $this->addonControllerCalls);
        $this->assertSame('100.00', $this->addonControllerInputs['transactionAmount']);
    }

    public function test_success_refuses_a_payment_that_is_not_this_requests_or_not_approved(): void
    {
        foreach ([[['status' => 'pending'], 'not-captured'], [['id' => 9002], 'reference-mismatch']] as [$override, $reason]) {
            $customerId = $this->insertWalletCustomer();
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: '9001');
            $this->gatewayPayment = [...self::APPROVED_PAYMENT, ...$override];

            $this->get($this->successUri.'?payment_id='.$request->id)->assertRedirectContains('payment-fail');

            $this->assertRefusedFor(reason: $reason);
            $this->assertNotSettled(paymentRequest: $request, customerId: $customerId);
        }
    }

    public function test_success_marks_an_approved_payment_with_another_amount_or_currency_unapplied(): void
    {
        foreach ([[['transaction_amount' => 1], 'amount-mismatch'], [['currency_id' => 'USD'], 'currency-mismatch']] as $index => [$override, $reason]) {
            $customerId = $this->insertWalletCustomer();
            $transactionId = (string) (9100 + $index);
            $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: $transactionId);
            $this->gatewayPayment = [...self::APPROVED_PAYMENT, 'id' => (int) $transactionId, ...$override];

            $this->get($this->successUri.'?payment_id='.$request->id)->assertRedirectContains('payment-fail');

            $this->assertUnapplied(paymentRequest: $request, customerId: $customerId, reason: $reason);
            $this->assertSame(0, $this->addonControllerCalls);
        }
    }

    public function test_success_refuses_unknown_and_uncharged_requests(): void
    {
        $customerId = $this->insertWalletCustomer();
        $unchargedRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL');

        $this->get($this->successUri.'?payment_id='.$unchargedRequest->id)->assertRedirectContains('payment-fail');
        $this->get($this->successUri.'?payment_id=7b0b8b8e-0000-4000-8000-000000000000')->assertRedirectContains('payment-fail');

        $this->assertNotSettled(paymentRequest: $unchargedRequest, customerId: $customerId);
    }

    public function test_success_with_a_matching_approved_payment_settles_once_and_a_reload_answers_success(): void
    {
        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: '9001');

        $this->get($this->successUri.'?payment_id='.$request->id)->assertOk()->assertSee('addon-settled');
        $balanceAfterPayment = $this->walletBalance(customerId: $customerId);
        $this->get($this->successUri.'?payment_id='.$request->id)->assertRedirectContains('payment-success');

        $this->assertSame(1, $this->addonControllerCalls);
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'BRL'), $balanceAfterPayment, 0.0001);
        $this->assertEqualsWithDelta($balanceAfterPayment, $this->walletBalance(customerId: $customerId), 0.0001);
    }

    public function test_failed_refuses_a_paid_request_before_the_addon_runs_its_failure_hook(): void
    {
        $customerId = $this->insertWalletCustomer();
        $paidRequest = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', isPaid: 1, transactionId: '9001');

        $this->get($this->failedUri.'?payment_id='.$paidRequest->id)->assertRedirectContains('payment-fail');

        $this->assertSame(0, $this->addonControllerCalls);
    }

    public function test_the_real_addon_success_route_settles_a_verified_payment(): void
    {
        if ($this->realSuccessUri === null) {
            $this->markTestSkipped('The Gateways addon is not installed and published on this install.');
        }

        $customerId = $this->insertWalletCustomer();
        $request = $this->insertTopUpRequest(customerId: $customerId, paymentMethod: 'mercadopago', amount: 100, currency: 'BRL', transactionId: '9001');
        $tamperedRequest = $this->insertTopUpRequest(customerId: $this->insertWalletCustomer(), paymentMethod: 'mercadopago', amount: 1000, currency: 'BRL', transactionId: '9003');

        $this->get($this->realSuccessUri.'?payment_id='.$request->id)->assertRedirect();
        $this->gatewayPayment = [...self::APPROVED_PAYMENT, 'id' => 9003];
        $this->get($this->realSuccessUri.'?payment_id='.$tamperedRequest->id)->assertRedirectContains('payment-fail');

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $request->id)->value('is_paid'));
        $this->assertSame('amount-mismatch', DB::table('payment_requests')->where('id', $tamperedRequest->id)->value('unapplied_reason'));
        $this->assertEqualsWithDelta($this->expectedWalletCredit(amount: 100, currency: 'BRL'), $this->walletBalance(customerId: $customerId), 0.0001);
    }

    private function assertRefusedFor(string $reason): void
    {
        Log::shouldHaveReceived('warning')->with('payment_verification_failed', Mockery::on(fn (array $context): bool => $context['reason'] === $reason))->atLeast()->once();
    }
}
