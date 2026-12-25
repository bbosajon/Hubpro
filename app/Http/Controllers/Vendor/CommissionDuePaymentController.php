<?php

namespace App\Http\Controllers\Vendor;

use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Events\VendorCommissionDueOfflinePaymentRequestedEvent;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\CommissionDue\PayRequest;
use App\Services\New\CurrencyService;
use App\Services\New\VendorCommissionDuePaymentService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\RedirectResponse;

class CommissionDuePaymentController extends Controller
{
    public function __construct(
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly CurrencyService $currencyService,
    ) {}

    public function pay(PayRequest $request): RedirectResponse
    {
        $seller = auth('seller')->user();

        if ($request->isOfflinePayment()) {
            return $this->submitOffline(request: $request, sellerId: (int) $seller->id);
        }

        if ($request->isBalancePayment()) {
            return $this->payFromBalance(sellerId: (int) $seller->id);
        }

        $payable = new VendorCommissionDuePayableRequestedEvent(sellerId: (int) $seller->id);
        event($payable);

        $blockingReason = match (true) {
            $payable->isPaymentInReview => VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW,
            $payable->totalDue() < VendorCommissionDuePaymentService::AMOUNT_EPSILON => VendorCommissionDuePaymentService::REASON_NOTHING_DUE,
            default => null,
        };

        if ($blockingReason !== null) {
            ToastMagic::error($this->reasonMessage(reason: $blockingReason));

            return back();
        }

        $paymentMethod = (string) $request['payment_method'];
        $currentCurrencyCode = $request['current_currency_code'] ?? session('currency_code');
        $defaultCurrencyCode = $this->currencyService->find(id: getWebConfig(name: 'system_default_currency'))?->code;

        if ($this->vendorCommissionDuePaymentService->resolveGatewayCurrencyCode(paymentMethod: $paymentMethod, currentCurrencyCode: $currentCurrencyCode, defaultCurrencyCode: $defaultCurrencyCode) === null) {
            ToastMagic::warning($this->unsupportedCurrencyMessage(paymentMethod: $paymentMethod));

            return back();
        }

        $paymentLink = $this->vendorCommissionDuePaymentService->generatePaymentLink(
            seller: $seller,
            orderAmount: $payable->orderDue,
            auctionAmount: $payable->auctionDue,
            paymentMethod: $paymentMethod,
            paymentPlatform: $request->paymentPlatform(),
            currentCurrencyCode: $currentCurrencyCode,
            defaultCurrencyCode: $defaultCurrencyCode,
            externalRedirectLink: route('vendor.business-settings.withdraw.index'),
        );
        $paymentRequestId = $this->vendorCommissionDuePaymentService->getPaymentRequestIdFromLink(paymentLink: $paymentLink);

        if ($paymentRequestId === null) {
            ToastMagic::error(translate('The payment page could not be opened. Please try again or choose another payment method'));

            return back();
        }

        session()->put(VendorCommissionDuePaymentService::SESSION_PENDING_GATEWAY_PAYMENT, $paymentRequestId);

        return redirect($paymentLink);
    }

    private function unsupportedCurrencyMessage(string $paymentMethod): string
    {
        $supportedCodes = $this->vendorCommissionDuePaymentService->getGatewaySupportedCurrencyCodes(paymentMethod: $paymentMethod);

        return translate(':gateway only accepts payments in :currencies. Choose another payment method', [
            'gateway' => ucwords(str_replace('_', ' ', $paymentMethod)),
            'currencies' => implode(', ', array_slice($supportedCodes, 0, 5)).(count($supportedCodes) > 5 ? ' …' : ''),
        ]);
    }

    private function payFromBalance(int $sellerId): RedirectResponse
    {
        $payment = new VendorCommissionDueBalancePaymentRequestedEvent(sellerId: $sellerId);
        event($payment);

        if ($payment->outcome !== VendorCommissionDuePaymentService::OUTCOME_OK) {
            ToastMagic::error($this->reasonMessage(reason: (string) $payment->outcome));

            return back();
        }

        ToastMagic::success(translate(':amount commission due was paid from your withdrawable balance', [
            'amount' => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $payment->amountPaid), currencyCode: getCurrencyCode(type: 'default')),
        ]));

        return back();
    }

    private function submitOffline(PayRequest $request, int $sellerId): RedirectResponse
    {
        $submission = new VendorCommissionDueOfflinePaymentRequestedEvent(
            sellerId: $sellerId,
            offlineMethodId: (int) $request['method_id'],
            input: $request->offlinePaymentInput(),
        );
        event($submission);

        if ($submission->outcome !== VendorCommissionDuePaymentService::OUTCOME_OK) {
            ToastMagic::error($this->reasonMessage(reason: (string) $submission->outcome));

            return back();
        }

        ToastMagic::success(translate('Offline commission payment submitted and waiting for admin approval'));

        return back();
    }

    private function reasonMessage(string $reason): string
    {
        return match ($reason) {
            VendorCommissionDuePaymentService::REASON_NOTHING_DUE => translate('No commission is due'),
            VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW => translate('An offline commission payment is waiting for admin approval'),
            VendorCommissionDuePaymentService::REASON_INSUFFICIENT_BALANCE => translate('Your withdrawable balance does not cover the total commission due'),
            VendorCommissionDuePaymentService::REASON_OFFLINE_METHOD_INVALID => translate('Please select an active offline payment method'),
            VendorCommissionDuePaymentService::REASON_OFFLINE_FIELDS_MISSING => translate('Fill in every required field of the offline payment method you chose'),
            default => translate('The commission due could not be paid, please try again'),
        };
    }
}
