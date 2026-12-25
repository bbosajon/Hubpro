<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Events\VendorCommissionDueOfflinePaymentRequestedEvent;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Vendor\CommissionDue\PayRequest;
use App\Services\New\CurrencyService;
use App\Services\New\VendorCommissionDuePaymentService;
use Illuminate\Http\JsonResponse;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class CommissionDuePaymentController extends BaseApiController
{
    public function __construct(
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly CurrencyService $currencyService,
    ) {}

    #[ApiDoc(
        summary: 'Pay the whole commission due (retail, wholesale and auction together)',
        description: 'Always pays the full total shown as commission_due_payment.total_due in seller/wallet. payment_method=wallet pays it from the withdrawable balance and needs that balance to cover the whole total. payment_method=offline_payment with method_id and method_informations sends it for admin approval; nothing is paid until the admin approves. Any active gateway key returns redirect_link; open it in a web view and refresh seller/wallet when the app gets control back. A gateway that cannot take the store currency (payment_options.gateways[].is_supported false, for example PayFast without an active ZAR) answers 422 commission_due_gateway_currency_unsupported. Refused with 409 while an earlier offline payment waits for approval.',
        tag: 'Wallet (Vendor)',
        status: [200, 401, 403, 409, 422],
        guard: 'seller',
    )]
    public function pay(PayRequest $request): JsonResponse
    {
        $seller = $request->attributes->get('seller');

        if ($request->isOfflinePayment()) {
            return $this->submitOffline(request: $request, sellerId: (int) $seller->id);
        }

        if ($request->isBalancePayment()) {
            return $this->payFromBalance(sellerId: (int) $seller->id);
        }

        $payable = new VendorCommissionDuePayableRequestedEvent(sellerId: (int) $seller->id);
        event($payable);

        if ($payable->isPaymentInReview) {
            return $this->responseFormatter(config: config('response.commission_due_payment_in_review'));
        }

        if ($payable->totalDue() < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            return $this->responseFormatter(config: config('response.commission_due_nothing_due'));
        }

        $paymentMethod = (string) $request['payment_method'];
        $defaultCurrencyCode = $this->currencyService->find(id: getWebConfig(name: 'system_default_currency'))?->code;

        if ($this->vendorCommissionDuePaymentService->resolveGatewayCurrencyCode(paymentMethod: $paymentMethod, currentCurrencyCode: $request['current_currency_code'], defaultCurrencyCode: $defaultCurrencyCode) === null) {
            return $this->responseFormatter(config: config('response.commission_due_gateway_currency_unsupported'));
        }

        return $this->responseFormatter(
            config: config('response.commission_due_payment_link'),
            content: ['redirect_link' => $this->vendorCommissionDuePaymentService->generatePaymentLink(
                seller: $seller,
                orderAmount: $payable->orderDue,
                auctionAmount: $payable->auctionDue,
                paymentMethod: $paymentMethod,
                paymentPlatform: $request->paymentPlatform(),
                currentCurrencyCode: $request['current_currency_code'],
                defaultCurrencyCode: $defaultCurrencyCode,
            )],
        );
    }

    private function payFromBalance(int $sellerId): JsonResponse
    {
        $payment = new VendorCommissionDueBalancePaymentRequestedEvent(sellerId: $sellerId);
        event($payment);

        if ($payment->outcome !== VendorCommissionDuePaymentService::OUTCOME_OK) {
            return $this->responseFormatter(config: $this->reasonResponse(reason: (string) $payment->outcome));
        }

        return $this->responseFormatter(
            config: config('response.commission_due_paid_from_balance'),
            content: ['data' => ['amount_paid' => $payment->amountPaid]],
        );
    }

    private function submitOffline(PayRequest $request, int $sellerId): JsonResponse
    {
        $submission = new VendorCommissionDueOfflinePaymentRequestedEvent(
            sellerId: $sellerId,
            offlineMethodId: (int) $request['method_id'],
            input: $request->offlinePaymentInput(),
        );
        event($submission);

        if ($submission->outcome !== VendorCommissionDuePaymentService::OUTCOME_OK) {
            return $this->responseFormatter(config: $this->reasonResponse(reason: (string) $submission->outcome));
        }

        return $this->responseFormatter(
            config: config('response.commission_due_offline_submitted'),
            content: ['data' => ['amount' => $submission->amount]],
        );
    }

    private function reasonResponse(string $reason): array
    {
        return config('response.'.(VendorCommissionDuePaymentService::REASON_RESPONSE_KEYS[$reason] ?? VendorCommissionDuePaymentService::RESPONSE_KEY_NOT_SETTLED));
    }
}
