<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class PaymobController extends Controller
{
    use Processor;

    private const GATEWAY_KEY = 'paymob_accept';

    private const DEFAULT_COUNTRY = 'egypt';

    private const INTENTION_EXPIRATION_SECONDS = 3600;

    private const MINOR_UNIT_EXPONENT = 2;

    private const FALLBACK_BILLING_VALUE = 'NA';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 15;

    private const API_BASE_URLS = [
        'egypt' => 'https://accept.paymob.com',
        'PAK' => 'https://pakistan.paymob.com',
        'KSA' => 'https://ksa.paymob.com',
        'oman' => 'https://oman.paymob.com',
        'UAE' => 'https://uae.paymob.com',
    ];

    private const CHECKOUT_URLS = [
        'egypt' => 'https://eg.checkout.paymob.com/',
        'PAK' => 'https://pakistan.paymob.com/unifiedcheckout/',
        'KSA' => 'https://ksa.checkout.paymob.com/',
        'oman' => 'https://om.checkout.paymob.com/',
        'UAE' => 'https://uae.checkout.paymob.com/',
    ];

    private const HMAC_FIELDS = [
        'amount_cents',
        'created_at',
        'currency',
        'error_occured',
        'has_parent_transaction',
        'id',
        'integration_id',
        'is_3d_secure',
        'is_auth',
        'is_capture',
        'is_refunded',
        'is_standalone_payment',
        'is_voided',
        'order',
        'owner',
        'pending',
        'source_data.pan',
        'source_data.sub_type',
        'source_data.type',
        'success',
    ];

    private array $configValues = [];

    private string $country;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
        if ($config !== null && in_array($config->mode, ['live', 'test'])) {
            $this->configValues = json_decode($config->{$config->mode.'_values'}, true) ?? [];
        }

        $configuredCountry = $this->configValues['supported_country'] ?? '';
        $this->country = array_key_exists($configuredCountry, self::API_BASE_URLS) ? $configuredCountry : self::DEFAULT_COUNTRY;
    }

    public function credit(Request $request): JsonResponse|RedirectResponse|Application|Redirector
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $paymentData = $this->paymentRequestService->find(id: $request['payment_id']);
        if ($paymentData === null || $paymentData->is_paid != 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if ((string) $paymentData->gateway_reference !== '') {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'intention_not_reusable', 'payment_request_id' => $paymentData->id]);

            return $this->payment_response($paymentData, 'fail');
        }

        $clientSecret = $this->createIntention(paymentData: $paymentData);
        if ($clientSecret === null) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        return redirect()->away(self::CHECKOUT_URLS[$this->country].'?'.http_build_query([
            'publicKey' => $this->configValues['public_key'] ?? '',
            'clientSecret' => $clientSecret,
        ]));
    }

    public function callback(Request $request): RedirectResponse|JsonResponse
    {
        $transaction = $request->query();
        $transaction['source_data.pan'] = $transaction['source_data_pan'] ?? '';
        $transaction['source_data.sub_type'] = $transaction['source_data_sub_type'] ?? '';
        $transaction['source_data.type'] = $transaction['source_data_type'] ?? '';
        $transaction['order'] = $transaction['order'] ?? $transaction['order_id'] ?? '';

        if (! $this->isAuthentic(transaction: $transaction, hmac: (string) $request->query('hmac'))) {
            return $this->payment_response(null, 'fail');
        }

        $paymentData = $this->findPaymentRequestByOrder(orderId: (string) $transaction['order']);

        if ($paymentData !== null && $this->isSuccessfulPaymentFor(transaction: $transaction, paymentData: $paymentData)) {
            $paidPaymentData = $this->claimAndRunSuccessHook(paymentData: $paymentData, transactionId: (string) $transaction['id']);

            return $this->payment_response($paidPaymentData, 'success');
        }

        if (isset($paymentData) && $paymentData->is_paid == 0 && function_exists($paymentData->failure_hook)) {
            call_user_func($paymentData->failure_hook, $paymentData);
        }

        return $this->payment_response($paymentData, 'fail');
    }

    public function webhook(Request $request): JsonResponse
    {
        $transaction = $request->input('obj', []);
        if ($request->input('type') !== 'TRANSACTION' || ! is_array($transaction)) {
            return response()->json(['received' => true]);
        }

        $transaction = $this->flattenProcessedTransaction(transaction: $transaction);
        if (! $this->isAuthentic(transaction: $transaction, hmac: (string) $request->query('hmac'))) {
            return response()->json(['received' => false], 401);
        }

        $paymentData = $this->findPaymentRequestByOrder(orderId: (string) $transaction['order']);

        if ($paymentData !== null && $this->isSuccessfulPaymentFor(transaction: $transaction, paymentData: $paymentData)) {
            $this->claimAndRunSuccessHook(paymentData: $paymentData, transactionId: (string) $transaction['id']);
        }

        return response()->json(['received' => true]);
    }

    private function createIntention(PaymentRequest $paymentData): ?string
    {
        $payer = json_decode($paymentData['payer_information']);

        try {
            $amountCents = $this->paymentRequestService->getMinorUnitsFromAmount(
                amount: $paymentData->payment_amount,
                currency: (string) $paymentData->currency_code,
                exponent: self::MINOR_UNIT_EXPONENT,
            );
        } catch (InvalidArgumentException) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'amount_invalid', 'payment_request_id' => $paymentData->id]);

            return null;
        }

        [$firstName, $lastName] = $this->splitName(name: $payer->name ?? '');

        $response = Http::withHeaders(['Authorization' => 'Token '.($this->configValues['secret_key'] ?? '')])
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::REQUEST_TIMEOUT_SECONDS)
            ->acceptJson()
            ->asJson()
            ->post(self::API_BASE_URLS[$this->country].'/v1/intention/', [
                'amount' => $amountCents,
                'currency' => $paymentData->currency_code,
                'payment_methods' => $this->integrationIds(),
                'items' => [
                    [
                        'name' => 'Payable amount',
                        'amount' => $amountCents,
                        'description' => 'Payment ID: '.$paymentData->id,
                        'quantity' => 1,
                    ],
                ],
                'billing_data' => [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => ! empty($payer->email) ? $payer->email : 'customer@example.com',
                    'phone_number' => ! empty($payer->phone) ? $payer->phone : self::FALLBACK_BILLING_VALUE,
                    'apartment' => self::FALLBACK_BILLING_VALUE,
                    'floor' => self::FALLBACK_BILLING_VALUE,
                    'street' => self::FALLBACK_BILLING_VALUE,
                    'building' => self::FALLBACK_BILLING_VALUE,
                    'city' => self::FALLBACK_BILLING_VALUE,
                    'state' => self::FALLBACK_BILLING_VALUE,
                    'country' => self::FALLBACK_BILLING_VALUE,
                    'postal_code' => self::FALLBACK_BILLING_VALUE,
                ],
                'customer' => [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => ! empty($payer->email) ? $payer->email : 'customer@example.com',
                ],
                'special_reference' => $paymentData->id.'-'.time(),
                'expiration' => self::INTENTION_EXPIRATION_SECONDS,
                'notification_url' => route('paymob.webhook'),
                'redirection_url' => route('paymob.callback'),
            ]);

        $orderId = (string) $response->json('intention_order_id');
        if (! $response->successful() || ! $response->json('client_secret') || ! $this->paymentRequestService->recordGatewayReference(id: $paymentData->id, reference: $orderId)) {
            Log::warning('Paymob intention request failed', [
                'payment_id' => $paymentData->id,
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);

            return null;
        }

        return $response->json('client_secret');
    }

    private function integrationIds(): array
    {
        return collect(explode(',', (string) ($this->configValues['integration_id'] ?? '')))
            ->map(fn (string $integrationId): string => trim($integrationId))
            ->filter(fn (string $integrationId): bool => $integrationId !== '')
            ->map(fn (string $integrationId): int => (int) $integrationId)
            ->values()
            ->all();
    }

    private function flattenProcessedTransaction(array $transaction): array
    {
        $flattened = [];
        foreach (self::HMAC_FIELDS as $field) {
            $flattened[$field] = match ($field) {
                'order' => data_get($transaction, 'order.id'),
                default => data_get($transaction, $field),
            };
        }
        $flattened['merchant_order_id'] = data_get($transaction, 'order.merchant_order_id');

        return array_map(fn (mixed $value): string => $this->stringifyHmacValue(value: $value), $flattened);
    }

    private function isAuthentic(array $transaction, string $hmac): bool
    {
        $secret = (string) ($this->configValues['hmac'] ?? '');
        $signedString = collect(self::HMAC_FIELDS)
            ->map(fn (string $field): string => $this->stringifyHmacValue(value: $transaction[$field] ?? ''))
            ->implode('');

        $isAuthentic = $secret !== '' && $hmac !== '' && hash_equals(hash_hmac('sha512', $signedString, $secret), $hmac);
        if (! $isAuthentic) {
            Log::warning('Paymob callback signature mismatch, check the HMAC secret in the Paymob gateway settings', [
                'transaction_id' => $transaction['id'] ?? null,
                'merchant_order_id' => $transaction['merchant_order_id'] ?? null,
                'is_hmac_received' => $hmac !== '',
            ]);
        }

        return $isAuthentic;
    }

    private function isSuccessfulPaymentFor(array $transaction, PaymentRequest $paymentData): bool
    {
        if (($transaction['success'] ?? '') !== 'true' || ($transaction['pending'] ?? '') !== 'false' || ! ctype_digit((string) ($transaction['amount_cents'] ?? ''))) {
            return false;
        }

        $storedCurrency = strtoupper((string) $paymentData->currency_code);

        try {
            $expectedCents = $this->paymentRequestService->getMinorUnitsFromAmount(
                amount: $paymentData->payment_amount,
                currency: $storedCurrency,
                exponent: self::MINOR_UNIT_EXPONENT,
            );
        } catch (InvalidArgumentException) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'amount_invalid', 'payment_request_id' => $paymentData->id]);

            return false;
        }

        return strtoupper(trim((string) ($transaction['currency'] ?? ''))) === $storedCurrency
            && (int) $transaction['amount_cents'] === $expectedCents;
    }

    private function claimAndRunSuccessHook(PaymentRequest $paymentData, string $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentData, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentData->id, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $transactionId !== '' ? $transactionId : $paymentData->id,
            ]);
            $paidPaymentData = $this->paymentRequestService->find(id: $paymentData->id);

            if ($isClaimed && $paidPaymentData !== null) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paidPaymentData);
            }

            return $paidPaymentData;
        });
    }

    private function findPaymentRequestByOrder(string $orderId): ?PaymentRequest
    {
        return $this->paymentRequestService->findByGatewayReference(paymentMethod: self::GATEWAY_KEY, reference: $orderId);
    }

    private function stringifyHmacValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            default => (string) $value,
        };
    }

    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];
        $firstName = ($parts[0] ?? '') !== '' ? $parts[0] : self::FALLBACK_BILLING_VALUE;

        return [$firstName, $parts[1] ?? $firstName];
    }
}
