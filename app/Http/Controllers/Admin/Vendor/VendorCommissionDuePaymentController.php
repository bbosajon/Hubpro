<?php

namespace App\Http\Controllers\Admin\Vendor;

use App\Contracts\AuctionCommissionDueSettler;
use App\Events\VendorCommissionDuePaymentReceivedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Vendor\CommissionDuePayment\RejectRequest;
use App\Services\New\VendorCommissionDuePaymentService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class VendorCommissionDuePaymentController extends Controller
{
    public function __construct(
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly AuctionCommissionDueSettler $auctionCommissionDueSettler,
    ) {}

    public function index(Request $request): View
    {
        $status = in_array($request['status'], VendorCommissionDuePaymentService::STATUSES, true) ? $request['status'] : VendorCommissionDuePaymentService::STATUS_PENDING;
        $searchValue = $request['searchValue'];
        $auctionOfflinePayments = $this->filterAuctionOfflinePayments(searchValue: $searchValue);
        $statusCounts = $this->vendorCommissionDuePaymentService->getStatusCounts(searchValue: $searchValue);
        $statusCounts[VendorCommissionDuePaymentService::STATUS_PENDING] = ($statusCounts[VendorCommissionDuePaymentService::STATUS_PENDING] ?? 0) + count($auctionOfflinePayments);

        return view('admin-views.vendor.commission-due-payments.index', [
            'paymentRows' => $status === VendorCommissionDuePaymentService::STATUS_PENDING
                ? $this->getPendingRows(request: $request, auctionOfflinePayments: $auctionOfflinePayments)
                : $this->vendorCommissionDuePaymentService->getList(
                    searchValue: $searchValue,
                    dataLimit: getWebConfig(name: 'pagination_limit'),
                    page: $request['page'] ? (int) $request['page'] : null,
                    relations: ['seller.shop'],
                    filters: ['payment_status' => $status],
                )->through(fn (Model $payment): array => $this->commissionDuePaymentRow(payment: $payment)),
            'statusCounts' => $statusCounts,
            'statusLabels' => $this->statusLabels(),
            'activeStatus' => $status,
        ]);
    }

    public function getView(string|int $id): View|RedirectResponse
    {
        $commissionDuePayment = $this->vendorCommissionDuePaymentService->find(id: $id, relations: ['seller.shop', 'reviewer']);

        if ($commissionDuePayment === null) {
            ToastMagic::error(translate('Commission due payment not found'));

            return redirect()->route('admin.people.vendors.commission-due-payments.index');
        }

        return view('admin-views.vendor.commission-due-payments.view', [
            'commissionDuePayment' => $commissionDuePayment,
            'paymentInformation' => collect((array) $commissionDuePayment->payment_info)
                ->except(['method_id', 'method_name', 'payment_note', 'rejection_note'])
                ->filter(fn (mixed $value): bool => ! is_array($value) && filled($value))
                ->all(),
            'isPending' => $commissionDuePayment->payment_status === VendorCommissionDuePaymentService::STATUS_PENDING,
            'statusBadgeClass' => match ($commissionDuePayment->payment_status) {
                VendorCommissionDuePaymentService::STATUS_PAID => 'badge-soft-success',
                VendorCommissionDuePaymentService::STATUS_REJECTED => 'badge-soft-danger',
                default => 'badge-soft-warning',
            },
            'statusLabels' => $this->statusLabels(),
            'paymentMethodLabels' => $this->paymentMethodLabels(),
        ]);
    }

    public function approve(string|int $id): JsonResponse
    {
        $payment = $this->vendorCommissionDuePaymentService->find(id: $id);

        if ($payment === null || $payment->payment_status !== VendorCommissionDuePaymentService::STATUS_PENDING) {
            return response()->json(['error' => $this->reasonMessage(reason: VendorCommissionDuePaymentService::REASON_NOT_PENDING)]);
        }

        $approval = new VendorCommissionDuePaymentReceivedEvent(
            sellerId: (int) $payment->seller_id,
            orderAmount: (float) $payment->order_commission_amount,
            auctionAmount: (float) $payment->auction_commission_amount,
            paymentMethod: VendorCommissionDuePaymentService::METHOD_OFFLINE,
            offlinePaymentId: (int) $payment->id,
            reviewedBy: (int) auth('admin')->id(),
        );
        event($approval);

        if ($approval->outcome !== VendorCommissionDuePaymentService::OUTCOME_OK) {
            return response()->json(['error' => $this->reasonMessage(reason: (string) $approval->outcome)]);
        }

        return response()->json(['message' => translate('Commission due payment approved')]);
    }

    public function reject(RejectRequest $request, string|int $id): JsonResponse
    {
        $isRejected = $this->vendorCommissionDuePaymentService->rejectPendingOffline(
            id: $id,
            reviewedBy: (int) auth('admin')->id(),
            note: $request->validated('rejection_note'),
        );

        return $isRejected
            ? response()->json(['message' => translate('Commission due payment rejected')])
            : response()->json(['error' => $this->reasonMessage(reason: VendorCommissionDuePaymentService::REASON_NOT_PENDING)]);
    }

    public function approveAuctionPayment(string|int $id): JsonResponse
    {
        $outcome = $this->auctionCommissionDueSettler->approveOfflinePayment(paymentId: (int) $id);

        return $outcome === AuctionCommissionDueSettler::OUTCOME_OK
            ? response()->json(['message' => translate('Commission due payment approved')])
            : response()->json(['error' => $this->auctionReasonMessage(reason: $outcome)]);
    }

    public function rejectAuctionPayment(RejectRequest $request, string|int $id): JsonResponse
    {
        $outcome = $this->auctionCommissionDueSettler->rejectOfflinePayment(paymentId: (int) $id, note: $request->validated('rejection_note'));

        return $outcome === AuctionCommissionDueSettler::OUTCOME_OK
            ? response()->json(['message' => translate('Commission due payment rejected')])
            : response()->json(['error' => $this->auctionReasonMessage(reason: $outcome)]);
    }

    private function getPendingRows(Request $request, array $auctionOfflinePayments): LengthAwarePaginator
    {
        $perPage = (int) getWebConfig(name: 'pagination_limit');
        $page = max(1, (int) ($request['page'] ?? 1));
        $rows = $this->vendorCommissionDuePaymentService->getList(
            searchValue: $request['searchValue'],
            dataLimit: 'all',
            relations: ['seller.shop'],
            filters: ['payment_status' => VendorCommissionDuePaymentService::STATUS_PENDING],
        )
            ->map(fn (Model $payment): array => $this->commissionDuePaymentRow(payment: $payment))
            ->concat(array_map(fn (array $payment): array => $this->auctionOfflinePaymentRow(payment: $payment), $auctionOfflinePayments))
            ->sortByDesc(fn (array $row): int => (int) $row['created_at']?->getTimestamp())
            ->values();

        return new LengthAwarePaginator(
            items: $rows->forPage(page: $page, perPage: $perPage)->values(),
            total: $rows->count(),
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    private function filterAuctionOfflinePayments(?string $searchValue): array
    {
        $payments = $this->auctionCommissionDueSettler->getPendingOfflinePayments();

        if (blank($searchValue)) {
            return $payments;
        }

        return array_values(array_filter($payments, fn (array $payment): bool => in_array(trim((string) $searchValue), [(string) $payment['id'], (string) $payment['seller_id']], true)));
    }

    private function commissionDuePaymentRow(Model $payment): array
    {
        $isPending = $payment->payment_status === VendorCommissionDuePaymentService::STATUS_PENDING;

        return [
            'key' => 'commission-due-'.$payment->id,
            'is_auction' => false,
            'seller_id' => (int) $payment->seller_id,
            'seller_name' => $payment->seller?->shop?->name ?? $payment->seller?->f_name,
            'created_at' => $payment->created_at,
            'amount' => (float) $payment->amount,
            'payment_method' => $this->paymentMethodLabels()[$payment->payment_method] ?? str_replace('_', ' ', (string) $payment->payment_method),
            'payment_info' => (array) $payment->payment_info,
            'payment_reference' => $payment->transaction_ref ?? $payment->reference,
            'auction_product_id' => null,
            'auction_name' => null,
            'payment_status' => $payment->payment_status,
            'view_url' => route('admin.people.vendors.commission-due-payments.view', ['id' => $payment->id]),
            'approve_url' => $isPending ? route('admin.people.vendors.commission-due-payments.approve', ['id' => $payment->id]) : null,
            'reject_url' => $isPending ? route('admin.people.vendors.commission-due-payments.reject', ['id' => $payment->id]) : null,
        ];
    }

    private function auctionOfflinePaymentRow(array $payment): array
    {
        return [
            'key' => 'auction-commission-'.$payment['id'],
            'is_auction' => true,
            'seller_id' => $payment['seller_id'],
            'seller_name' => $payment['seller_name'],
            'created_at' => $payment['created_at'],
            'amount' => $payment['amount'],
            'payment_method' => translate('Offline payment'),
            'payment_info' => $payment['payment_info'],
            'payment_reference' => null,
            'auction_product_id' => $payment['auction_product_id'],
            'auction_name' => $payment['auction_name'],
            'payment_status' => VendorCommissionDuePaymentService::STATUS_PENDING,
            'view_url' => null,
            'approve_url' => route('admin.people.vendors.commission-due-payments.auction.approve', ['id' => $payment['id']]),
            'reject_url' => route('admin.people.vendors.commission-due-payments.auction.reject', ['id' => $payment['id']]),
        ];
    }

    private function statusLabels(): array
    {
        return [
            VendorCommissionDuePaymentService::STATUS_PENDING => translate('Pending'),
            VendorCommissionDuePaymentService::STATUS_PAID => translate('Paid'),
            VendorCommissionDuePaymentService::STATUS_REJECTED => translate('Rejected'),
        ];
    }

    private function paymentMethodLabels(): array
    {
        return [
            VendorCommissionDuePaymentService::METHOD_WALLET => translate('Pay by wallet'),
            VendorCommissionDuePaymentService::METHOD_OFFLINE => translate('Offline payment'),
        ];
    }

    private function reasonMessage(string $reason): string
    {
        return match ($reason) {
            VendorCommissionDuePaymentService::REASON_NOT_PENDING => translate('This payment is no longer waiting for approval'),
            VendorCommissionDuePaymentService::REASON_DUE_CHANGED => translate('The vendor commission due changed after this payment was sent. Reject it and ask the vendor to pay again'),
            VendorCommissionDuePaymentService::REASON_AUCTION_UNAVAILABLE => translate('The auction part of this payment cannot be applied while Auction is turned off'),
            default => translate('The payment could not be approved, please try again'),
        };
    }

    private function auctionReasonMessage(string $reason): string
    {
        return match ($reason) {
            AuctionCommissionDueSettler::REASON_ALREADY_PAID => translate('The commission for this auction has already been paid. Reject this offline payment instead'),
            AuctionCommissionDueSettler::REASON_WITHHELD_BY_WITHDRAW => translate('A pending withdraw request already deducts this commission. Decide the withdraw request first'),
            AuctionCommissionDueSettler::REASON_DUE_CHANGED => translate('The commission due is now lower than this offline payment. Reject it and ask the payer to send a new one'),
            AuctionCommissionDueSettler::OUTCOME_UNAVAILABLE => translate('The auction part of this payment cannot be applied while Auction is turned off'),
            default => translate('This payment is no longer waiting for approval'),
        };
    }
}
