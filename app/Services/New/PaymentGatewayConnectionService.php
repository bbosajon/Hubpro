<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Traits\ConnectionTestCheckTrait;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

class PaymentGatewayConnectionService
{
    use ConnectionTestCheckTrait;

    public const CHECK_MODE = 'mode';

    public const CHECK_PUBLIC_KEY = 'public_key';

    public const CHECK_CREDENTIALS = 'credentials';

    public const CHECK_FIELDS = 'fields';

    public const CHECK_PROVIDER = 'provider';

    public const GATEWAY_SSL_COMMERZ = 'ssl_commerz';

    public const GATEWAY_PAYPAL = 'paypal';

    public const GATEWAY_STRIPE = 'stripe';

    public const GATEWAY_RAZOR_PAY = 'razor_pay';

    public const GATEWAY_SENANG_PAY = 'senang_pay';

    public const GATEWAY_PAYTABS = 'paytabs';

    public const GATEWAY_PAYSTACK = 'paystack';

    public const GATEWAY_PAYMOB_ACCEPT = 'paymob_accept';

    public const GATEWAY_MERCADOPAGO = 'mercadopago';

    public const GATEWAY_LIQPAY = 'liqpay';

    public const GATEWAY_FLUTTERWAVE = 'flutterwave';

    public const GATEWAY_PAYTM = 'paytm';

    public const GATEWAY_BKASH = 'bkash';

    public const MODE_LIVE = 'live';

    public const MODE_TEST = 'test';

    public const CREDENTIAL_FIELDS = [
        self::GATEWAY_SSL_COMMERZ => ['store_id', 'store_password'],
        self::GATEWAY_PAYPAL => ['client_id', 'client_secret'],
        self::GATEWAY_STRIPE => ['api_key', 'published_key'],
        self::GATEWAY_RAZOR_PAY => ['api_key', 'api_secret'],
        self::GATEWAY_SENANG_PAY => ['merchant_id', 'secret_key'],
        self::GATEWAY_PAYTABS => ['profile_id', 'server_key', 'base_url'],
        self::GATEWAY_PAYSTACK => ['public_key', 'secret_key'],
        self::GATEWAY_PAYMOB_ACCEPT => ['public_key', 'secret_key', 'integration_id', 'hmac'],
        self::GATEWAY_MERCADOPAGO => ['access_token', 'public_key'],
        self::GATEWAY_LIQPAY => ['public_key', 'private_key'],
        self::GATEWAY_FLUTTERWAVE => ['secret_key', 'public_key'],
        self::GATEWAY_PAYTM => ['merchant_key', 'merchant_id'],
        self::GATEWAY_BKASH => ['app_key', 'app_secret', 'username', 'password'],
    ];

    private const FORMAT_ONLY_GATEWAYS = [self::GATEWAY_SSL_COMMERZ, self::GATEWAY_SENANG_PAY, self::GATEWAY_PAYTABS, self::GATEWAY_PAYMOB_ACCEPT, self::GATEWAY_LIQPAY, self::GATEWAY_PAYTM];

    private const SECRET_KEY_PREFIXES = [
        self::GATEWAY_STRIPE => ['field' => 'api_key', self::MODE_TEST => ['sk_test_', 'rk_test_'], self::MODE_LIVE => ['sk_live_', 'rk_live_']],
        self::GATEWAY_RAZOR_PAY => ['field' => 'api_key', self::MODE_TEST => ['rzp_test_'], self::MODE_LIVE => ['rzp_live_']],
        self::GATEWAY_PAYSTACK => ['field' => 'secret_key', self::MODE_TEST => ['sk_test_'], self::MODE_LIVE => ['sk_live_']],
        self::GATEWAY_FLUTTERWAVE => ['field' => 'secret_key', self::MODE_TEST => ['FLWSECK_TEST-'], self::MODE_LIVE => ['FLWSECK-']],
        self::GATEWAY_MERCADOPAGO => ['field' => 'access_token', self::MODE_TEST => ['TEST-'], self::MODE_LIVE => []],
    ];

    private const PUBLIC_KEY_PREFIXES = [
        self::GATEWAY_STRIPE => ['field' => 'published_key', self::MODE_TEST => ['pk_test_'], self::MODE_LIVE => ['pk_live_']],
        self::GATEWAY_PAYSTACK => ['field' => 'public_key', self::MODE_TEST => ['pk_test_'], self::MODE_LIVE => ['pk_live_']],
        self::GATEWAY_FLUTTERWAVE => ['field' => 'public_key', self::MODE_TEST => ['FLWPUBK_TEST-'], self::MODE_LIVE => ['FLWPUBK-']],
    ];

    private const STRIPE_BALANCE_URL = 'https://api.stripe.com/v1/balance';

    private const PAYPAL_HOSTS = [self::MODE_TEST => 'https://api-m.sandbox.paypal.com', self::MODE_LIVE => 'https://api-m.paypal.com'];

    private const RAZORPAY_PAYMENTS_URL = 'https://api.razorpay.com/v1/payments';

    private const PAYSTACK_BALANCE_URL = 'https://api.paystack.co/balance';

    private const FLUTTERWAVE_BALANCES_URL = 'https://api.flutterwave.com/v3/balances';

    private const MERCADOPAGO_USER_URL = 'https://api.mercadopago.com/users/me';

    private const BKASH_HOSTS = [self::MODE_TEST => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta', self::MODE_LIVE => 'https://tokenized.pay.bka.sh/v1.2.0-beta'];

    private const BKASH_SUCCESS_CODE = '0000';

    public function isFormatOnlyGateway(string $gateway): bool
    {
        return in_array($gateway, self::FORMAT_ONLY_GATEWAYS, true);
    }

    /**
     * @param  array<string, string>  $credentials
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    public function testGateway(string $gateway, string $mode, array $credentials): array
    {
        if ($this->isFormatOnlyGateway(gateway: $gateway)) {
            return [
                'connected' => true,
                'reason' => null,
                'checks' => [self::CHECK_FIELDS => ConnectionTestOutcome::STATE_PASSED, self::CHECK_PROVIDER => ConnectionTestOutcome::STATE_WARNING],
            ];
        }

        $checkOrder = [self::CHECK_MODE, self::CHECK_PUBLIC_KEY, self::CHECK_CREDENTIALS];

        if ($this->isKeyFromOtherMode(prefixes: self::SECRET_KEY_PREFIXES[$gateway] ?? null, mode: $mode, credentials: $credentials)
            || $this->isKeyFromOtherMode(prefixes: self::PUBLIC_KEY_PREFIXES[$gateway] ?? null, mode: $mode, credentials: $credentials)) {
            return $this->gatewayTestResult(gateway: $gateway, checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_MODE_MISMATCH, failedCheck: self::CHECK_MODE);
        }

        if (! $this->isPublicKeyRecognised(prefixes: self::PUBLIC_KEY_PREFIXES[$gateway] ?? null, credentials: $credentials)) {
            return $this->gatewayTestResult(gateway: $gateway, checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_INVALID_FORMAT, failedCheck: self::CHECK_PUBLIC_KEY);
        }

        try {
            $reason = $this->verifyCredentials(gateway: $gateway, mode: $mode, credentials: $credentials);
        } catch (ConnectionException) {
            $reason = ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE;
        }

        return $this->gatewayTestResult(gateway: $gateway, checkOrder: $checkOrder, reason: $reason, failedCheck: self::CHECK_CREDENTIALS);
    }

    /** @param  array<string, string>  $credentials */
    private function verifyCredentials(string $gateway, string $mode, array $credentials): ?string
    {
        $response = match ($gateway) {
            self::GATEWAY_STRIPE => $this->connectionTestClient()->withToken($credentials['api_key'])->get(self::STRIPE_BALANCE_URL),
            self::GATEWAY_PAYPAL => $this->connectionTestClient()
                ->withBasicAuth($credentials['client_id'], $credentials['client_secret'])
                ->asForm()
                ->post(self::PAYPAL_HOSTS[$mode].'/v1/oauth2/token', ['grant_type' => 'client_credentials']),
            self::GATEWAY_RAZOR_PAY => $this->connectionTestClient()
                ->withBasicAuth($credentials['api_key'], $credentials['api_secret'])
                ->get(self::RAZORPAY_PAYMENTS_URL, ['count' => 1]),
            self::GATEWAY_PAYSTACK => $this->connectionTestClient()->withToken($credentials['secret_key'])->get(self::PAYSTACK_BALANCE_URL),
            self::GATEWAY_FLUTTERWAVE => $this->connectionTestClient()->withToken($credentials['secret_key'])->get(self::FLUTTERWAVE_BALANCES_URL),
            self::GATEWAY_MERCADOPAGO => $this->connectionTestClient()->withToken($credentials['access_token'])->get(self::MERCADOPAGO_USER_URL),
            self::GATEWAY_BKASH => $this->connectionTestClient()
                ->withHeaders(['username' => $credentials['username'], 'password' => $credentials['password']])
                ->post(self::BKASH_HOSTS[$mode].'/tokenized/checkout/token/grant', [
                    'app_key' => $credentials['app_key'],
                    'app_secret' => $credentials['app_secret'],
                ]),
        };

        if ($gateway === self::GATEWAY_BKASH) {
            return $this->bkashFailureReason(response: $response);
        }

        return $response->successful() ? null : $this->httpFailureReason(response: $response);
    }

    private function bkashFailureReason(Response $response): ?string
    {
        if ($response->serverError()) {
            return ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE;
        }

        return $response->json('statusCode') === self::BKASH_SUCCESS_CODE && filled($response->json('id_token'))
            ? null
            : ConnectionTestOutcome::REASON_INVALID_CREDENTIALS;
    }

    /** @param  array<string, string>  $credentials */
    private function isKeyFromOtherMode(?array $prefixes, string $mode, array $credentials): bool
    {
        if ($prefixes === null) {
            return false;
        }

        $otherMode = $mode === self::MODE_LIVE ? self::MODE_TEST : self::MODE_LIVE;

        return $this->startsWithAny(value: (string) ($credentials[$prefixes['field']] ?? ''), prefixes: $prefixes[$otherMode]);
    }

    /** @param  array<string, string>  $credentials */
    private function isPublicKeyRecognised(?array $prefixes, array $credentials): bool
    {
        if ($prefixes === null) {
            return true;
        }

        return $this->startsWithAny(
            value: (string) ($credentials[$prefixes['field']] ?? ''),
            prefixes: [...$prefixes[self::MODE_TEST], ...$prefixes[self::MODE_LIVE]],
        );
    }

    /** @param  array<int, string>  $prefixes */
    private function startsWithAny(string $value, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with(trim($value), $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $checkOrder
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    private function gatewayTestResult(string $gateway, array $checkOrder, ?string $reason, string $failedCheck): array
    {
        $result = $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: $reason, failedCheck: $failedCheck);
        $notApplicable = array_filter([
            self::CHECK_MODE => ! isset(self::SECRET_KEY_PREFIXES[$gateway]),
            self::CHECK_PUBLIC_KEY => ! isset(self::PUBLIC_KEY_PREFIXES[$gateway]),
        ]);

        foreach (array_keys($notApplicable) as $check) {
            if ($result['checks'][$check] === ConnectionTestOutcome::STATE_PASSED) {
                $result['checks'][$check] = ConnectionTestOutcome::STATE_NOT_CHECKED;
            }
        }

        return $result;
    }
}
