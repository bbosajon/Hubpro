<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SenangPayController extends Controller
{
    use Processor;

    private const GATEWAY_KEY = 'senang_pay';

    private const STATUS_DECLINED = '0';

    private $config_values;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config(self::GATEWAY_KEY, 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }
    }

    public function index(Request $request): View|Factory|JsonResponse|Application
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $payment_data = $this->paymentRequestService->find(id: $request['payment_id']);
        if ($payment_data === null || $payment_data->is_paid != 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payer = json_decode($payment_data['payer_information']);
        $config = $this->config_values;
        $orderId = (string) $payment_data->id;
        $detail = trim((string) ($payment_data->attribute ?? ''));
        $amount = number_format((float) $payment_data->payment_amount, 2, '.', '');
        $secretKey = trim((string) ($config->secret_key ?? ''));
        $hash = hash_hmac('sha256', $secretKey.$detail.$amount.$orderId, $secretKey);

        return view('payment.senang-pay', compact('payment_data', 'payer', 'config', 'orderId', 'detail', 'amount', 'hash'));
    }

    public function return_senang_pay(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        if (! $this->isReturnHashValid($request)) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'invalid_hash']);

            return $this->payment_response(null, 'fail');
        }

        $paymentRequest = $this->paymentRequestService->find(id: (string) $request->input('order_id'));
        if ($paymentRequest === null) {
            Log::warning('payment_verification_failed', ['gateway' => self::GATEWAY_KEY, 'reason' => 'unknown_payment_request']);

            return $this->payment_response(null, 'fail');
        }

        if ($request->input('status_id') == 1) {
            $paymentRequest = $this->claimAndRunSuccessHook(paymentId: $paymentRequest->id, transactionId: $request->input('transaction_id'));

            return $this->payment_response($paymentRequest, 'success');
        }

        $isDeclined = (string) $request->input('status_id') === self::STATUS_DECLINED;
        if ($isDeclined && $paymentRequest->is_paid == 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        return $this->payment_response($paymentRequest, 'fail');
    }

    private function isReturnHashValid(Request $request): bool
    {
        $secret = trim((string) ($this->config_values->secret_key ?? ''));
        $hash = $request->input('hash');
        if ($secret === '' || ! is_string($hash) || $hash === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $secret.$request->input('status_id').$request->input('order_id').$request->input('transaction_id').$request->input('msg'), $secret);

        return hash_equals($expected, $hash);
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
