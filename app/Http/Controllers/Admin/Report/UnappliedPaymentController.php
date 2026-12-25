<?php

namespace App\Http\Controllers\Admin\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Report\UnappliedPayment\FilterRequest;
use App\Http\Requests\Admin\Report\UnappliedPayment\MarkRefundedRequest;
use App\Services\New\PaymentRequestService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class UnappliedPaymentController extends Controller
{
    public function __construct(private readonly PaymentRequestService $paymentRequestService) {}

    public function index(FilterRequest $request): View
    {
        $refundStatus = $request->refundStatus();

        return view('admin-views.transaction.unapplied-payments', [
            'unappliedPayments' => $this->paymentRequestService->getList(
                searchValue: $request->validated('searchValue'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
                page: $request->validated('page') ? (int) $request->validated('page') : null,
                relations: ['unappliedRefundedBy:id,name'],
                filters: [PaymentRequestService::FILTER_REFUND_STATUS => $refundStatus],
            ),
            'refundStatus' => $refundStatus,
            'isAwaitingRefund' => $refundStatus === PaymentRequestService::REFUND_STATUS_AWAITING,
            'amountDecimals' => (int) (getWebConfig(name: 'decimal_point_settings') ?: 2),
            'refundStatusCounts' => $this->paymentRequestService->getUnappliedRefundStatusCounts(),
            'searchValue' => $request->validated('searchValue'),
            'refundStatusLabels' => $this->refundStatusLabels(),
            'paymentPurposeLabels' => $this->paymentPurposeLabels(),
            'unappliedReasonLabels' => $this->unappliedReasonLabels(),
        ]);
    }

    public function markRefunded(MarkRefundedRequest $request): RedirectResponse
    {
        $isRefunded = $this->paymentRequestService->markUnappliedRefunded(
            id: $request->validated('id'),
            refundedBy: (int) auth('admin')->id(),
            refundReference: $request->validated('refund_reference'),
        );

        if (! $isRefunded) {
            ToastMagic::error(translate('This payment is no longer waiting for a refund'));

            return back();
        }

        ToastMagic::success(translate('Payment marked as refunded'));

        return back();
    }

    private function refundStatusLabels(): array
    {
        return [
            PaymentRequestService::REFUND_STATUS_AWAITING => translate('Awaiting refund'),
            PaymentRequestService::REFUND_STATUS_REFUNDED => translate('Refunded'),
        ];
    }

    private function paymentPurposeLabels(): array
    {
        return [
            PaymentRequestService::HOOK_AUCTION_ENTRY_FEE => translate('Entry fee'),
            PaymentRequestService::HOOK_AUCTION_CLAIM => translate('Claim payment'),
            PaymentRequestService::HOOK_AUCTION_COD_COMMISSION => translate('Admin commission'),
            PaymentRequestService::HOOK_AUCTION_COMMISSION => translate('Admin commission'),
            PaymentRequestService::HOOK_AUCTION_COMMISSION_DUE => translate('Admin commission due'),
            PaymentRequestService::HOOK_WHOLESALE_PAYMENT => translate('Wholesale order'),
            PaymentRequestService::HOOK_RETAIL_ORDER_EDIT_DUE => translate('Due payment for order'),
            PaymentRequestService::HOOK_VENDOR_COMMISSION_DUE => translate('Vendor commission due'),
        ];
    }

    private function unappliedReasonLabels(): array
    {
        return [
            PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED => translate('Auction addon was not published'),
            PaymentRequestService::UNAPPLIED_MISSING_REFERENCE => translate('Auction or payer reference missing'),
            PaymentRequestService::UNAPPLIED_DUPLICATE_CAPTURE => translate('Second payment captured for an already paid request'),
            PaymentRequestService::UNAPPLIED_SETTLEMENT_UNVERIFIED => translate('Gateway payment could not be verified'),
            PaymentRequestService::UNAPPLIED_AMOUNT_MISMATCH => translate('Paid amount differs from the payment request'),
            PaymentRequestService::UNAPPLIED_CURRENCY_MISMATCH => translate('Paid currency differs from the payment request'),
            PaymentRequestService::UNAPPLIED_REFERENCE_MISMATCH => translate('Payment could not be matched to its order'),
            PaymentRequestService::UNAPPLIED_NOTHING_DUE => translate('Nothing was due when the payment arrived'),
            PaymentRequestService::UNAPPLIED_SETTLEMENT_FAILED => translate('Payment was received but could not be applied'),
            PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE => translate('Payment received while its module was turned off'),
            PaymentRequestService::UNAPPLIED_TRANSACTION_RISKY => translate('Gateway flagged the payment as risky'),
        ];
    }
}
