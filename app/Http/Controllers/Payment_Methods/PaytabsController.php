<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class Paytabs
{
    use Processor;

    private $config_values;

    public function __construct()
    {
        $config = $this->payment_config('paytabs', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }
    }

    public function send_api_request($request_url, $data, $request_method = null)
    {
        $data['profile_id'] = $this->config_values->profile_id;
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $this->config_values->base_url.'/'.$request_url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CUSTOMREQUEST => isset($request_method) ? $request_method : 'POST',
            CURLOPT_POSTFIELDS => json_encode($data, true),
            CURLOPT_HTTPHEADER => [
                'authorization:'.$this->config_values->server_key,
                'Content-Type:application/json',
            ],
        ]);

        $response = json_decode(curl_exec($curl), true);
        curl_close($curl);

        return $response;
    }

    public function is_valid_redirect($post_values)
    {
        $serverKey = $this->config_values->server_key;
        $requestSignature = $post_values['signature'];
        unset($post_values['signature']);
        $fields = array_filter($post_values);
        ksort($fields);
        $query = http_build_query($fields);
        $signature = hash_hmac('sha256', $query, $serverKey);
        if (hash_equals($signature, $requestSignature) === true) {
            return true;
        } else {
            return false;
        }
    }
}

class PaytabsController extends Controller
{
    use Processor;

    public function __construct(private readonly PaymentRequestService $paymentRequestService) {}

    public function payment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $payment_data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($payment_data) || (int) $payment_data->is_paid !== 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payer = json_decode($payment_data['payer_information']);

        $plugin = app(Paytabs::class);
        $request_url = 'payment/request';
        $data = [
            'tran_type' => 'sale',
            'tran_class' => 'ecom',
            'cart_id' => $payment_data->id,
            'cart_currency' => $payment_data->currency_code,
            'cart_amount' => $this->getCartAmount(paymentRequest: $payment_data),
            'cart_description' => 'products',
            'paypage_lang' => 'en',
            'callback' => route('paytabs.callback', ['payment_id' => $payment_data->id]),
            'return' => route('paytabs.callback', ['payment_id' => $payment_data->id]),
            'customer_details' => [
                'name' => $payer->name,
                'email' => $payer->email,
                'phone' => $payer->phone ?? '000000',
                'street1' => 'N/A',
                'city' => 'N/A',
                'state' => 'N/A',
                'country' => 'N/A',
                'zip' => '00000',
            ],
            'shipping_details' => [
                'name' => 'N/A',
                'email' => 'N/A',
                'phone' => 'N/A',
                'street1' => 'N/A',
                'city' => 'N/A',
                'state' => 'N/A',
                'country' => 'N/A',
                'zip' => '0000',
            ],
            'user_defined' => [
                'udf9' => 'UDF9',
                'udf3' => 'UDF3',
            ],
        ];

        $page = $plugin->send_api_request($request_url, $data);
        if (! isset($page['redirect_url'])) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        header('Location:'.$page['redirect_url']);
        exit();
    }

    public function callback(Request $request)
    {
        $plugin = app(Paytabs::class);
        $response_data = $request->post();
        $transRef = $request->post('tranRef');

        if (! $transRef) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $is_valid = $plugin->is_valid_redirect($response_data);
        if (! $is_valid) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $request_url = 'payment/query';
        $data = [
            'tran_ref' => $transRef,
        ];
        $verify_result = $plugin->send_api_request($request_url, $data);
        $paymentRequest = $this->paymentRequestService->find(id: (string) $request->post('cartId'));
        $isCompleted = ($verify_result['payment_result']['response_status'] ?? null) === 'A';

        if ($verify_result === null) {
            Log::warning('payment_verification_failed', ['gateway' => 'paytabs', 'reason' => 'gateway_unreachable', 'payment_request_id' => $paymentRequest?->id]);

            return $this->payment_response($paymentRequest, 'fail');
        }

        $failureReason = match (true) {
            ! $isCompleted => 'not_approved',
            ! isset($paymentRequest) || ($verify_result['cart_id'] ?? null) !== $paymentRequest->id => 'cart_mismatch',
            default => $this->getCartFailureReason(paymentRequest: $paymentRequest, verifyResult: $verify_result),
        };

        if ($failureReason === null) {
            $payment_data = $this->claimPaidAndRunSuccessHook(paymentRequestId: (string) $paymentRequest->id, transactionId: $transRef);

            return $this->payment_response($payment_data, 'success');
        }

        Log::warning('payment_verification_failed', ['gateway' => 'paytabs', 'reason' => $failureReason, 'payment_request_id' => $paymentRequest?->id]);
        if (isset($paymentRequest) && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    private function getCartAmount(Model $paymentRequest): float
    {
        $currency = (string) $paymentRequest->currency_code;
        $exponent = $this->paymentRequestService->getMinorUnitExponent(currency: $currency);
        $minorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $paymentRequest->payment_amount, currency: $currency, exponent: $exponent);

        return (float) ($exponent === 0
            ? (string) $minorUnits
            : intdiv($minorUnits, 10 ** $exponent).'.'.str_pad((string) ($minorUnits % (10 ** $exponent)), $exponent, '0', STR_PAD_LEFT));
    }

    private function getCartFailureReason(Model $paymentRequest, array $verifyResult): ?string
    {
        $currency = strtoupper((string) ($verifyResult['cart_currency'] ?? ''));
        if ($currency === '' || $currency !== strtoupper((string) $paymentRequest->currency_code)) {
            return 'cart_mismatch';
        }

        $exponent = $this->paymentRequestService->getMinorUnitExponent(currency: $currency);

        try {
            $reportedMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $verifyResult['cart_amount'] ?? '', currency: $currency, exponent: $exponent);
            $expectedMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: $paymentRequest->payment_amount, currency: $currency, exponent: $exponent);
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return $reportedMinorUnits === $expectedMinorUnits ? null : 'amount_mismatch';
    }

    public function response(Request $request)
    {
        return response()->json($this->response_formatter(GATEWAYS_DEFAULT_200), 200);
    }

    private function claimPaidAndRunSuccessHook(string $paymentRequestId, mixed $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => 'paytabs',
                'transaction_id' => $transactionId,
            ]);

            if (! $isClaimed) {
                $this->paymentRequestService->markDuplicateCapture(id: $paymentRequestId, transactionId: (string) $transactionId);
            }

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);

            if ($isClaimed && isset($paymentRequest)) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }

            return $paymentRequest;
        });
    }
}
