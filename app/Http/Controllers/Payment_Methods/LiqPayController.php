<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Exception;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Liqpay Payment Module
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @category        LiqPay
 *
 * @version         3.0
 *
 * @author          Liqpay
 * @copyright      Copyright (c) 2014 Liqpay
 * @license         http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 *
 * EXTENSION INFORMATION
 *
 * LIQPAY API       https://www.liqpay.ua/documentation/en
 */
class LiqPay
{
    const CURRENCY_EUR = 'EUR';

    const CURRENCY_USD = 'USD';

    const CURRENCY_UAH = 'UAH';

    const CURRENCY_RUB = 'RUB';

    const CURRENCY_RUR = 'RUR';

    private $_api_url = 'https://www.liqpay.ua/api/';

    private $_checkout_url = 'https://www.liqpay.ua/api/3/checkout';

    protected $_supportedCurrencies = [
        self::CURRENCY_EUR,
        self::CURRENCY_USD,
        self::CURRENCY_UAH,
        self::CURRENCY_RUB,
        self::CURRENCY_RUR,
    ];

    private $_public_key;

    private $_private_key;

    private $_server_response_code = null;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct($public_key, $private_key, $api_url = null)
    {
        if (empty($public_key)) {
            throw new InvalidArgumentException('public_key is empty');
        }

        if (empty($private_key)) {
            throw new InvalidArgumentException('private_key is empty');
        }

        $this->_public_key = $public_key;
        $this->_private_key = $private_key;

        if ($api_url !== null) {
            $this->_api_url = $api_url;
        }
    }

    public function api($path, $params = [], $timeout = 15)
    {
        if (! isset($params['version'])) {
            throw new InvalidArgumentException('version is null');
        }
        $url = $this->_api_url.$path;
        $public_key = $this->_public_key;
        $private_key = $this->_private_key;
        $data = $this->encode_params(array_merge(compact('public_key'), $params));
        $signature = $this->str_to_sign($private_key.$data.$private_key);
        $postfields = http_build_query([
            'data' => $data,
            'signature' => $signature,
        ]);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min($timeout, self::CONNECT_TIMEOUT_SECONDS));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postfields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $server_output = curl_exec($ch);
        $this->_server_response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return json_decode($server_output);
    }

    public function get_response_code()
    {
        return $this->_server_response_code;
    }

    public function cnb_form($params)
    {
        $language = 'en';
        if (isset($params['language']) && $params['language'] == 'en') {
            $language = 'en';
        }

        $params = $this->cnb_params($params);
        $data = $this->encode_params($params);
        $signature = $this->cnb_signature($params);

        return sprintf('
            <form method="POST" action="%s" accept-charset="utf-8">
                %s
                %s
                <input type="image" src="//static.liqpay.ua/buttons/p1%s.radius.png" name="btn_text" />
            </form>
            ',
            $this->_checkout_url,
            sprintf('<input type="hidden" name="%s" value="%s" />', 'data', $data),
            sprintf('<input type="hidden" name="%s" value="%s" />', 'signature', $signature),
            $language
        );
    }

    public function cnb_form_raw($params)
    {
        $params = $this->cnb_params($params);

        return [
            'url' => $this->_checkout_url,
            'data' => $this->encode_params($params),
            'signature' => $this->cnb_signature($params),
        ];
    }

    public function cnb_signature($params)
    {
        $params = $this->cnb_params($params);
        $private_key = $this->_private_key;

        $json = $this->encode_params($params);
        $signature = $this->str_to_sign($private_key.$json.$private_key);

        return $signature;
    }

    private function cnb_params($params)
    {
        $params['public_key'] = $this->_public_key;

        if (! isset($params['version'])) {
            throw new InvalidArgumentException('version is null');
        }
        if (! isset($params['amount'])) {
            throw new InvalidArgumentException('amount is null');
        }
        if (! isset($params['currency'])) {
            throw new InvalidArgumentException('currency is null');
        }
        if (! in_array($params['currency'], $this->_supportedCurrencies)) {
            throw new InvalidArgumentException('currency is not supported');
        }
        if ($params['currency'] == self::CURRENCY_RUR) {
            $params['currency'] = self::CURRENCY_RUB;
        }
        if (! isset($params['description'])) {
            throw new InvalidArgumentException('description is null');
        }

        return $params;
    }

    private function encode_params($params)
    {
        return base64_encode(json_encode($params));
    }

    public function decode_params($params)
    {
        return json_decode(base64_decode($params), true);
    }

    public function str_to_sign($str)
    {
        $signature = base64_encode(sha1($str, 1));

        return $signature;
    }
}

class LiqPayController extends Controller
{
    use Processor;

    private const GATEWAY_KEY = 'liqpay';

    private const FAILURE_STATUSES = ['failure', 'error', 'reversed'];

    public function __construct(private readonly PaymentRequestService $paymentRequestService) {}

    public function payment(Request $request): JsonResponse|string|RedirectResponse
    {
        try {
            $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
            if (! is_null($config) && $config->mode == 'live') {
                $values = json_decode($config->live_values);
            } elseif (! is_null($config) && $config->mode == 'test') {
                $values = json_decode($config->test_values);
            }

            $tran = Str::random(6).'-'.rand(1, 1000);
            $data = $this->paymentRequestService->find(id: $request['payment_id']);
            if ($data === null || $data->is_paid != 0) {
                return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
            }

            $liqpay = new LiqPay($values->public_key, $values->private_key);

            return $liqpay->cnb_form([
                'action' => 'pay',
                'amount' => round($data->payment_amount, 2),
                'currency' => $data->currency_code,
                'description' => 'Transaction ID: '.$tran,
                'order_id' => $data->id,
                'result_url' => route('liqpay.callback', ['payment_id' => $data->id]),
                'server_url' => route('liqpay.callback', ['payment_id' => $data->id]),
                'version' => '3',
            ]);
        } catch (Exception $exception) {
            return back();
        }
    }

    public function callback(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $payload = $this->getVerifiedPayload(data: (string) $request->input('data'), signature: (string) $request->input('signature'));
        if ($payload === null) {
            $this->logVerificationFailure(reason: 'invalid_signature');

            return $this->payment_response(null, 'fail');
        }

        $paymentRequest = $this->paymentRequestService->find(id: (string) ($payload['order_id'] ?? ''));
        if ($paymentRequest === null) {
            $this->logVerificationFailure(reason: 'unknown_payment_request');

            return $this->payment_response(null, 'fail');
        }

        if ($this->isSuccessStatus(status: $payload['status'] ?? null)) {
            $amountFailureReason = $this->getAmountFailureReason(paymentRequest: $paymentRequest, payload: $payload);
            if ($amountFailureReason !== null) {
                $this->logVerificationFailure(reason: $amountFailureReason, paymentRequestId: $paymentRequest->id);

                return $this->payment_response($paymentRequest, 'fail');
            }

            $paymentRequest = $this->claimAndRunSuccessHook(paymentId: $paymentRequest->id, transactionId: isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null);

            return $this->payment_response($paymentRequest, 'success');
        }

        if (in_array($payload['status'] ?? null, self::FAILURE_STATUSES, true) && $paymentRequest->is_paid == 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    private function isSuccessStatus(mixed $status): bool
    {
        return $status === 'success' || ($status === 'sandbox' && $this->payment_config(self::GATEWAY_KEY, 'payment_config')?->mode == 'test');
    }

    private function getVerifiedPayload(string $data, string $signature): ?array
    {
        $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
        $values = match (true) {
            $config === null => null,
            $config->mode == 'live' => json_decode($config->live_values),
            default => json_decode($config->test_values),
        };

        if ($data === '' || $signature === '' || empty($values->public_key) || empty($values->private_key)) {
            return null;
        }

        $liqpay = new LiqPay($values->public_key, $values->private_key);
        if (! hash_equals($liqpay->str_to_sign($values->private_key.$data.$values->private_key), $signature)) {
            return null;
        }

        $payload = $liqpay->decode_params($data);

        return is_array($payload) ? $payload : null;
    }

    private function getAmountFailureReason(Model $paymentRequest, array $payload): ?string
    {
        if (! isset($payload['amount'], $payload['currency']) || ! is_numeric($payload['amount'])) {
            return 'amount_invalid';
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $payload['amount'], currency: (string) $payload['currency']);
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $amountMinorUnits, currency: (string) $payload['currency'])
            ? null
            : 'amount_mismatch';
    }

    private function logVerificationFailure(string $reason, ?string $paymentRequestId = null): void
    {
        Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => $reason, 'payment_request_id' => $paymentRequestId]);
    }

    private function claimAndRunSuccessHook(string $paymentId, ?string $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentId, attributes: [
                'payment_method' => self::GATEWAY_KEY,
                'transaction_id' => $transactionId,
            ]);
            $paymentRequest = $this->paymentRequestService->find(id: $paymentId);

            if ($isClaimed && $paymentRequest !== null) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }

            return $paymentRequest;
        });
    }
}
