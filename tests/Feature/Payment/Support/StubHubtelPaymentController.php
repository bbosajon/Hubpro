<?php

namespace Tests\Feature\Payment\Support;

use App\Models\PaymentRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class StubHubtelPaymentController extends Controller
{
    public static int $calls = 0;

    public function success(Request $request): string
    {
        return $this->settle(paymentRequestId: (string) Arr::first(Arr::wrap($request['payment_id'])), transactionId: (string) $request['checkoutid']);
    }

    public function callbackByPaymentDataId(Request $request): string
    {
        return $this->settle(paymentRequestId: (string) $request['payment_data_id'], transactionId: 'chk_data');
    }

    public function callbackByPaymentId(Request $request): string
    {
        return $this->settle(paymentRequestId: (string) $request->paymentID, transactionId: 'chk_momo');
    }

    public function callbackByTransaction(Request $request): string
    {
        $paymentRequestId = (string) DB::table('payment_requests')->where('transaction_id', (string) $request['ref'])->value('id');

        return $this->settle(paymentRequestId: $paymentRequestId, transactionId: (string) $request['ref']);
    }

    public function swishCallback(Request $request): string
    {
        self::$calls++;
        $data = json_decode($request->getContent(), true);

        DB::table('payment_requests')->where('attribute_id', (string) $data['payeePaymentReference'])->update([
            'payment_method' => 'swish',
            'is_paid' => 1,
            'transaction_id' => (string) $data['id'],
        ]);

        $paymentRequest = PaymentRequest::query()->where('attribute_id', (string) $data['payeePaymentReference'])->first();
        if ($paymentRequest !== null && function_exists($paymentRequest->success_hook)) {
            call_user_func($paymentRequest->success_hook, $paymentRequest);
        }

        return 'swish-settled';
    }

    public function vivaSuccess(Request $request): string
    {
        self::$calls++;

        DB::table('payment_requests')->where('transaction_id', (string) $request->s)->update([
            'payment_method' => 'viva_wallet',
            'is_paid' => 1,
            'transaction_id' => (string) $request->t,
        ]);

        $paymentRequest = PaymentRequest::query()->where('transaction_id', (string) $request->t)->orderBy('id')->first();
        if ($paymentRequest !== null && function_exists($paymentRequest->success_hook)) {
            call_user_func($paymentRequest->success_hook, $paymentRequest);
        }

        return 'viva-settled';
    }

    private function settle(string $paymentRequestId, string $transactionId): string
    {
        self::$calls++;

        DB::table('payment_requests')->where('id', $paymentRequestId)->update([
            'payment_method' => 'hubtel',
            'is_paid' => 1,
            'transaction_id' => $transactionId,
        ]);

        $paymentRequest = PaymentRequest::query()->find($paymentRequestId);
        if ($paymentRequest !== null && function_exists($paymentRequest->success_hook)) {
            call_user_func($paymentRequest->success_hook, $paymentRequest);
        }

        return 'hubtel-settled';
    }
}
