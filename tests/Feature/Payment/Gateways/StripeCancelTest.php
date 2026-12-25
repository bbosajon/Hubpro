<?php

namespace Tests\Feature\Payment\Gateways;

use App\Models\PaymentRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Payment\Support\RequiresCorePaymentRoutes;
use Tests\TestCase;

class StripeCancelTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresCorePaymentRoutes;

    private const SESSION_ID = 'cs_test_cancel';

    public const NEW_SESSION_ID = 'cs_test_new';

    private const PAYMENT_INTENT_ID = 'pi_test_cancel';

    public const SUCCESS_HOOK = __NAMESPACE__.'\\stripe_cancel_test_success_hook';

    public const FAILURE_HOOK = __NAMESPACE__.'\\stripe_cancel_test_failure_hook';

    public static int $successHookCalls = 0;

    public static int $failureHookCalls = 0;

    private object $stripe;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->requireCorePaymentRoutes('payment/stripe/cancel', 'payment/stripe/token');

        RequestMemo::flush();
        self::$successHookCalls = 0;
        self::$failureHookCalls = 0;
        $this->useGatewayConfig();
        $this->stripe = new class implements ClientInterface
        {
            public array $requests = [];

            public array $session = [];

            public bool $expireFails = false;

            public ?array $sessionAfterFailedExpire = null;

            public function request($method, $absUrl, $headers, $params, $hasFile): array
            {
                $this->requests[] = ['method' => strtoupper($method), 'url' => $absUrl, 'params' => $params];

                if (str_ends_with($absUrl, '/expire')) {
                    if ($this->expireFails) {
                        $this->session = $this->sessionAfterFailedExpire ?? $this->session;

                        return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'Only open sessions can be expired.']]), 400, []];
                    }

                    $this->session['status'] = 'expired';

                    return [json_encode($this->session), 200, []];
                }

                if (strtoupper($method) === 'POST' && str_ends_with($absUrl, '/v1/checkout/sessions')) {
                    return [json_encode(['id' => StripeCancelTest::NEW_SESSION_ID, 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid', 'cancel_url' => $params['cancel_url'] ?? null]), 200, []];
                }

                return [json_encode($this->session), 200, []];
            }
        };
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_cancelling_an_open_session_expires_it_frees_the_request_and_shows_the_failure(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid');

        $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect(route('payment-fail', [], true).'?'.http_build_query($this->failQuery()));

        $this->assertTrue(collect($this->stripe->requests)->contains(fn (array $request): bool => $request['method'] === 'POST' && str_ends_with($request['url'], '/v1/checkout/sessions/'.self::SESSION_ID.'/expire')));
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => null]);
        $this->assertSame(1, self::$failureHookCalls);
        $this->assertSame(0, self::$successHookCalls);
    }

    public function test_an_app_payment_cancel_returns_to_the_app_with_the_fail_flag(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(platform: 'app', externalRedirectLink: rtrim((string) config('app.url'), '/').'/app-return');
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid');

        $location = (string) $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/app-return?flag=fail', $location);
    }

    public function test_a_paid_session_is_never_cancelled_and_settles_the_payment(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'complete', paymentStatus: 'paid');

        $location = (string) $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString(route('payment-success'), $location);
        $this->assertFalse(collect($this->stripe->requests)->contains(fn (array $request): bool => str_ends_with($request['url'], '/expire')));
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'gateway_reference' => self::SESSION_ID, 'transaction_id' => self::PAYMENT_INTENT_ID]);
        $this->assertSame(1, self::$successHookCalls);
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_a_session_paid_while_cancelling_settles_instead_of_failing(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid');
        $this->stripe->expireFails = true;
        $this->stripe->sessionAfterFailedExpire = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'complete', paymentStatus: 'paid');

        $location = (string) $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString(route('payment-success'), $location);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 1, 'gateway_reference' => self::SESSION_ID]);
    }

    public function test_an_already_expired_session_is_not_expired_again_and_the_request_is_freed(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'expired', paymentStatus: 'unpaid');

        $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect();

        $this->assertFalse(collect($this->stripe->requests)->contains(fn (array $request): bool => str_ends_with($request['url'], '/expire')));
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => null]);
    }

    public function test_a_paid_request_answers_success_without_calling_stripe(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'transaction_id' => self::PAYMENT_INTENT_ID]);

        $location = (string) $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString(route('payment-success'), $location);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_an_invalid_payment_id_goes_to_the_failure_page(): void
    {
        $this->get(URL::signedRoute('stripe.cancel', ['payment_id' => 'not-a-uuid']))->assertRedirect(route('payment-fail'));
        $this->get(URL::signedRoute('stripe.cancel'))->assertRedirect(route('payment-fail'));

        $this->assertSame([], $this->stripe->requests);
    }

    public function test_new_checkout_sessions_send_the_customer_back_through_the_cancel_path(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest(gatewayReference: null);

        $this->get(route('stripe.token', ['payment_id' => $paymentRequestId]))->assertOk()->assertJson(['id' => self::NEW_SESSION_ID]);

        $create = collect($this->stripe->requests)->first(fn (array $request): bool => $request['method'] === 'POST' && str_ends_with($request['url'], '/v1/checkout/sessions'));
        $cancelUrl = (string) $create['params']['cancel_url'];
        parse_str((string) parse_url($cancelUrl, PHP_URL_QUERY), $query);

        $this->assertSame(parse_url(route('stripe.cancel'), PHP_URL_PATH), parse_url($cancelUrl, PHP_URL_PATH));
        $this->assertSame($paymentRequestId, $query['payment_id']);
        $this->assertTrue(URL::hasValidSignature(Request::create($cancelUrl)));
    }

    public function test_an_open_session_with_the_old_looping_cancel_url_is_replaced(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = [...$this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid'), 'cancel_url' => url('/payment/stripe/pay?payment_id='.$paymentRequestId)];

        $this->get(route('stripe.token', ['payment_id' => $paymentRequestId]))->assertOk()->assertJson(['id' => self::NEW_SESSION_ID]);

        $this->assertTrue(collect($this->stripe->requests)->contains(fn (array $request): bool => str_ends_with($request['url'], '/v1/checkout/sessions/'.self::SESSION_ID.'/expire')));
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => self::NEW_SESSION_ID]);
    }

    public function test_an_open_session_with_the_cancel_path_is_reused(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = [...$this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid'), 'cancel_url' => $this->cancelUrl(paymentRequestId: $paymentRequestId)];

        $this->get(route('stripe.token', ['payment_id' => $paymentRequestId]))->assertOk()->assertJson(['id' => self::SESSION_ID]);

        $this->assertFalse(collect($this->stripe->requests)->contains(fn (array $request): bool => str_ends_with($request['url'], '/expire')));
    }

    public function test_an_unsigned_or_altered_cancel_url_leaves_the_session_open(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $otherPaymentRequestId = $this->unpaidPaymentRequest(gatewayReference: 'cs_test_other');
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid');
        $alteredUrl = str_replace($otherPaymentRequestId, $paymentRequestId, $this->cancelUrl(paymentRequestId: $otherPaymentRequestId));

        $this->get(route('stripe.cancel', ['payment_id' => $paymentRequestId]))->assertForbidden();
        $this->get($alteredUrl)->assertForbidden();

        $this->assertSame([], $this->stripe->requests);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => self::SESSION_ID]);
        $this->assertSame(0, self::$failureHookCalls);
    }

    public function test_a_cancel_for_a_row_of_another_gateway_fails_without_calling_stripe_or_the_hook(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['payment_method' => 'paypal']);

        $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect();

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(0, self::$failureHookCalls);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'gateway_reference' => self::SESSION_ID]);
    }

    public function test_an_inactive_or_unconfigured_gateway_fails_cleanly_on_every_action(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'open', paymentStatus: 'unpaid');

        foreach ([['is_active' => 0], ['test_values' => json_encode(['gateway' => 'stripe', 'mode' => 'test', 'status' => 1, 'api_key' => ''])]] as $configChange) {
            $this->useGatewayConfig();
            DB::table('addon_settings')->where(['key_name' => 'stripe', 'settings_type' => 'payment_config'])->update($configChange);

            $this->get(route('stripe.pay', ['payment_id' => $paymentRequestId]))->assertOk()->assertJsonPath('response_code', 'gateways_default_204');
            $this->get(route('stripe.token', ['payment_id' => $paymentRequestId]))->assertOk()->assertJsonPath('response_code', 'gateways_default_204');
            $this->get(route('stripe.success', ['payment_session_id' => self::SESSION_ID, 'payment_id' => $paymentRequestId]))->assertRedirect(route('payment-fail'));
            $this->get($this->cancelUrl(paymentRequestId: $paymentRequestId))->assertRedirect();
        }

        $this->assertSame([], $this->stripe->requests);
        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => self::SESSION_ID]);
    }

    public function test_a_stored_session_that_expired_on_its_own_is_replaced_by_a_new_one(): void
    {
        $paymentRequestId = $this->unpaidPaymentRequest();
        $this->stripe->session = $this->checkoutSession(paymentRequestId: $paymentRequestId, status: 'expired', paymentStatus: 'unpaid');

        $this->get(route('stripe.token', ['payment_id' => $paymentRequestId]))->assertOk()->assertJson(['id' => self::NEW_SESSION_ID]);

        $this->assertDatabaseHas('payment_requests', ['id' => $paymentRequestId, 'is_paid' => 0, 'gateway_reference' => self::NEW_SESSION_ID]);
    }

    private function cancelUrl(string $paymentRequestId): string
    {
        return URL::signedRoute('stripe.cancel', ['payment_id' => $paymentRequestId]);
    }

    private function failQuery(): array
    {
        return ['token' => base64_encode('payment_method=stripe&&transaction_reference='), 'new_user' => 0, 'order_ids' => base64_encode(json_encode([]))];
    }

    private function checkoutSession(string $paymentRequestId, string $status, string $paymentStatus): array
    {
        return [
            'id' => self::SESSION_ID,
            'object' => 'checkout.session',
            'status' => $status,
            'payment_status' => $paymentStatus,
            'payment_intent' => self::PAYMENT_INTENT_ID,
            'client_reference_id' => $paymentRequestId,
            'amount_total' => 10000,
            'currency' => 'usd',
            'cancel_url' => null,
        ];
    }

    private function useGatewayConfig(): void
    {
        $values = json_encode(['gateway' => 'stripe', 'mode' => 'test', 'status' => 1, 'api_key' => 'sk_test_gateway_cancel', 'published_key' => 'pk_test_gateway_cancel']);
        $configQuery = DB::table('addon_settings')->where(['key_name' => 'stripe', 'settings_type' => 'payment_config']);

        if ($configQuery->exists()) {
            $configQuery->update(['mode' => 'test', 'test_values' => $values]);

            return;
        }

        DB::table('addon_settings')->insert([
            'id' => (string) Str::uuid(), 'key_name' => 'stripe', 'settings_type' => 'payment_config', 'mode' => 'test',
            'live_values' => $values, 'test_values' => $values, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function unpaidPaymentRequest(?string $gatewayReference = self::SESSION_ID, string $platform = 'web', ?string $externalRedirectLink = null): string
    {
        $paymentRequestId = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $paymentRequestId,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => 100,
            'success_hook' => self::SUCCESS_HOOK,
            'failure_hook' => self::FAILURE_HOOK,
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'payment_platform' => $platform,
            'external_redirect_link' => $externalRedirectLink,
            'additional_data' => json_encode(['payment_mode' => $platform]),
            'gateway_reference' => $gatewayReference,
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $paymentRequestId;
    }
}

function stripe_cancel_test_success_hook(PaymentRequest $paymentRequest): void
{
    StripeCancelTest::$successHookCalls++;
}

function stripe_cancel_test_failure_hook(PaymentRequest $paymentRequest): void
{
    StripeCancelTest::$failureHookCalls++;
}
