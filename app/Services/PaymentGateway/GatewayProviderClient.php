<?php

namespace App\Services\PaymentGateway;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Razorpay\Api\Api;

class GatewayProviderClient
{
    private const MERCADOPAGO_PAYMENT_ENDPOINT = 'https://api.mercadopago.com/v1/payments/';

    private const MERCADOPAGO_ACCOUNT_ENDPOINT = 'https://api.mercadopago.com/users/me';

    private const MERCADOPAGO_ACCOUNT_CACHE_KEY = 'mercadopago-account-currency';

    public const MERCADOPAGO_SITE_CURRENCIES = [
        'MLA' => 'ARS',
        'MLB' => 'BRL',
        'MLM' => 'MXN',
        'MLU' => 'UYU',
        'MCO' => 'COP',
        'MLC' => 'CLP',
        'MPE' => 'PEN',
        'MLV' => 'VES',
    ];

    private const PAYSTACK_VERIFY_ENDPOINT = 'https://api.paystack.co/transaction/verify/';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    public function createRazorPayOrder(string $apiKey, string $apiSecret, int $amountMinorUnits, string $currency): ?string
    {
        if ($apiKey === '' || $apiSecret === '') {
            return null;
        }

        try {
            $order = $this->razorPayApi(apiKey: $apiKey, apiSecret: $apiSecret)->order->create([
                'receipt' => 'order_'.uniqid(),
                'amount' => $amountMinorUnits,
                'currency' => $currency,
                'payment_capture' => 1,
            ]);
        } catch (Exception) {
            return null;
        }

        $orderId = (string) ($order['id'] ?? '');

        return $orderId === '' ? null : $orderId;
    }

    public function getRazorPayPayment(string $apiKey, string $apiSecret, string $paymentId): ?array
    {
        if ($apiKey === '' || $apiSecret === '' || $paymentId === '') {
            return null;
        }

        try {
            $payment = $this->razorPayApi(apiKey: $apiKey, apiSecret: $apiSecret)->payment->fetch($paymentId);
        } catch (Exception) {
            return null;
        }

        if (! $payment) {
            return null;
        }

        return [
            'id' => (string) ($payment['id'] ?? ''),
            'status' => (string) ($payment['status'] ?? ''),
            'amount' => $payment['amount'] ?? null,
            'currency' => (string) ($payment['currency'] ?? ''),
            'order_id' => (string) ($payment['order_id'] ?? ''),
        ];
    }

    public function captureRazorPayPayment(string $apiKey, string $apiSecret, string $paymentId, int $amountMinorUnits, string $currency): ?string
    {
        if ($apiKey === '' || $apiSecret === '' || $paymentId === '') {
            return null;
        }

        try {
            $captured = $this->razorPayApi(apiKey: $apiKey, apiSecret: $apiSecret)->payment->fetch($paymentId)->capture([
                'amount' => $amountMinorUnits,
                'currency' => $currency,
            ]);
        } catch (Exception) {
            return null;
        }

        return (string) ($captured['status'] ?? '');
    }

    public function getMercadoPagoAccountCurrency(string $accessToken): ?string
    {
        if ($accessToken === '') {
            return null;
        }

        $params = ['token' => hash('sha256', $accessToken)];
        $currency = AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::MERCADOPAGO_ACCOUNT_CACHE_KEY,
            build: fn (): ?string => $this->fetchMercadoPagoAccountCurrency(accessToken: $accessToken),
            params: $params,
        );

        if ($currency === null) {
            AppCache::forget(group: CacheGroup::SETTINGS, key: self::MERCADOPAGO_ACCOUNT_CACHE_KEY, params: $params);
        }

        return $currency;
    }

    public function getMercadoPagoPayment(string $accessToken, string $paymentId): ?array
    {
        if ($accessToken === '' || $paymentId === '') {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->get(self::MERCADOPAGO_PAYMENT_ENDPOINT.rawurlencode($paymentId));
        } catch (ConnectionException) {
            return null;
        }

        $payment = $response->successful() ? $response->json() : null;

        return is_array($payment) ? $payment : null;
    }

    public function getPaystackTransaction(string $secretKey, string $reference): ?array
    {
        if ($secretKey === '' || $reference === '') {
            return null;
        }

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->get(self::PAYSTACK_VERIFY_ENDPOINT.rawurlencode($reference));
        } catch (ConnectionException) {
            return null;
        }

        $transaction = $response->json();

        return is_array($transaction) ? $transaction : null;
    }

    private function fetchMercadoPagoAccountCurrency(string $accessToken): ?string
    {
        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->get(self::MERCADOPAGO_ACCOUNT_ENDPOINT);
        } catch (ConnectionException) {
            return null;
        }

        $siteId = $response->successful() ? $response->json('site_id') : null;

        return is_string($siteId) ? (self::MERCADOPAGO_SITE_CURRENCIES[strtoupper($siteId)] ?? null) : null;
    }

    private function razorPayApi(string $apiKey, string $apiSecret): Api
    {
        return app(Api::class, ['key' => $apiKey, 'secret' => $apiSecret]);
    }
}
