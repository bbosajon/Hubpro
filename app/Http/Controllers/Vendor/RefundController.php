<?php

namespace App\Http\Controllers\Vendor;

use App\Enums\ExportFileNames\Admin\RefundRequest as RefundRequestExportFile;
use App\Events\RefundEvent;
use App\Exports\RefundRequestExport;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Vendor\Order\RefundStatusUpdateRequest;
use App\Services\New\CustomerService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderDetailsRewardsService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\RefundStatusService;
use App\Services\New\VendorService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RefundController extends BaseController
{
    public function __construct(
        private readonly RefundRequestService $refundRequestService,
        private readonly CustomerService $customerService,
        private readonly OrderDetailService $orderDetailService,
        private readonly RefundStatusService $refundStatusService,
        private readonly OrderService $orderService,
        private readonly VendorService $vendorService,
        private readonly OrderDetailsRewardsService $orderDetailsRewardsService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $refundList = $this->refundRequestService->getList(
            searchValue: $request['search'],
            dataLimit: getWebConfig(name: 'pagination_limit'),
            relations: ['customer', 'product', 'orderDetails'],
            filters: $this->getListFilters(request: $request, status: $type, vendorId: auth('seller')->id()),
            sortBy: RefundRequestService::SORT_NEWEST_ID,
        );

        return view('vendor-views.refund.index', [
            'refundList' => $refundList,
            'status' => $type,
            'searchValue' => $request['search'],
            'orderedProductNames' => $this->refundRequestService->getOrderedProductNames(refunds: $refundList->items()),
        ]);
    }

    public function getDetailsView(string|int $id): View|RedirectResponse
    {
        $refund = $this->findVendorRefund(
            id: $id,
            vendorId: auth('seller')->id(),
            relations: ['order.deliveryMan', 'product', 'orderDetails', 'refundStatus'],
        );

        if ($refund === null || $refund->orderDetails === null || $refund->order === null) {
            ToastMagic::error(translate('Not found'));

            return back();
        }

        $order = $refund->order;
        $refundDetails = $this->orderDetailService->getRefundDetails(orderDetail: $refund->orderDetails, order: $order);
        $productSource = $refund->product ?? ($this->refundRequestService->getOrderedProductDetails(refund: $refund) ?? []);

        return view('vendor-views.refund.details', [
            'refund' => $refund,
            'order' => $order,
            'subtotal' => $refundDetails['sub_total'],
            'couponDiscount' => $refundDetails['coupon_discount'],
            'referralDiscount' => $refundDetails['referral_discount'],
            'refundAmount' => $refund->amount,
            'isProductUnavailable' => $refund->product === null,
            'productName' => $productSource['name'] ?? null,
            'productThumbnail' => checkImageStatus(path: $productSource['thumbnail'] ?? null, storagePath: $productSource['thumbnail_storage_type'] ?? 'public'),
            'digitalFileDownloadPath' => $this->refundRequestService->getDigitalFileDownloadPath(refund: $refund),
            'statusChangeLimit' => RefundRequestService::STATUS_CHANGE_LIMIT,
            'remainingStatusChanges' => $this->refundRequestService->getRemainingStatusChanges(refund: $refund),
        ]);
    }

    public function updateStatus(RefundStatusUpdateRequest $request): JsonResponse
    {
        $vendorId = auth('seller')->id();
        $refund = $this->findVendorRefund(id: $request['id'], vendorId: $vendorId);

        if ($refund === null) {
            return response()->json(['error' => translate('Not found')]);
        }

        $status = $request['refund_status'];
        $blocker = $this->refundRequestService->getCountedSellerStatusChangeBlocker(refund: $refund, status: $status);

        if ($blocker !== null) {
            return $this->getStatusChangeBlockedResponse(reason: $blocker, refund: $refund, status: $status);
        }

        $customer = $this->customerService->find(id: $refund->customer_id);

        if ($customer === null) {
            return response()->json(['error' => translate('This account has been deleted').','.translate('You cannot modify the status').'!!']);
        }

        if ($this->isRefundBlockedByClosedOrder(orderId: $refund->order_id, status: $status)) {
            return $this->getStatusChangeBlockedResponse(reason: OrderService::REASON_ORDER_CLOSED, refund: $refund, status: $status);
        }

        $loyaltyPoint = $this->orderDetailsRewardsService->getLoyaltyPointForOrderDetail(orderDetailId: $refund->order_details_id);

        if ($this->refundRequestService->hasInsufficientLoyaltyPoint(customerLoyaltyPoint: $customer->loyalty_point, refundLoyaltyPoint: $loyaltyPoint, status: $status)) {
            return response()->json(['error' => translate('Customer does not have sufficient loyalty points to take a refund for this order')]);
        }

        $note = $status === RefundRequestService::STATUS_APPROVED ? $request['approved_note'] : $request['rejected_note'];

        $outcome = DB::transaction(function () use ($refund, $status, $note, $vendorId): array {
            if ($this->isRefundBlockedByClosedOrder(orderId: $refund->order_id, status: $status)) {
                return ['refund' => $refund, 'blocker' => OrderService::REASON_ORDER_CLOSED, 'order_detail' => null];
            }

            $lockedRefund = $this->refundRequestService->lockForStatusChange(id: $refund->id);

            if ($lockedRefund === null) {
                return ['refund' => null, 'blocker' => null, 'order_detail' => null];
            }

            $blocker = $this->refundRequestService->getCountedSellerStatusChangeBlocker(refund: $lockedRefund, status: $status);

            if ($blocker !== null) {
                return ['refund' => $lockedRefund, 'blocker' => $blocker, 'order_detail' => null];
            }

            $orderDetail = $this->orderDetailService->update(
                id: $lockedRefund->order_details_id,
                data: ['refund_request' => $this->refundRequestService->getOrderDetailRefundFlag(status: $status)],
            );

            $this->refundStatusService->createBySeller(refundRequestId: $lockedRefund->id, sellerId: $vendorId, status: $status, note: $note);

            $updatedRefund = $this->refundRequestService->updateCountedStatusBySeller(refund: $lockedRefund, status: $status, note: $note);

            return ['refund' => $updatedRefund ?? $lockedRefund, 'blocker' => null, 'order_detail' => $orderDetail];
        });

        if ($outcome['refund'] === null) {
            return response()->json(['error' => translate('Not found')]);
        }

        if ($outcome['blocker'] !== null) {
            return $this->getStatusChangeBlockedResponse(reason: $outcome['blocker'], refund: $outcome['refund'], status: $status);
        }

        $order = $this->orderService->findForSeller(id: $refund->order_id, sellerId: $vendorId);

        if ($order !== null) {
            event(new RefundEvent(status: $status, order: $order, refund: $outcome['refund'], orderDetails: $outcome['order_detail']));
        }

        return response()->json(['message' => translate('Refund status updated').'!!']);
    }

    public function exportList(Request $request, string $status): BinaryFileResponse
    {
        $vendorId = auth('seller')->id();
        $refundList = $this->refundRequestService->getList(
            searchValue: $request['search'],
            dataLimit: 'all',
            relations: ['order.deliveryMan', 'product', 'orderDetails', 'customer'],
            filters: $this->getListFilters(request: $request, status: $status, vendorId: $vendorId),
            sortBy: RefundRequestService::SORT_NEWEST_ID,
        );

        return Excel::download(new RefundRequestExport([
            'data-from' => 'vendor',
            'vendor' => $this->vendorService->findBy(params: ['id' => $vendorId]),
            'refundList' => $refundList,
            'rows' => $this->refundRequestService->getExportRows(refunds: $refundList),
            'search' => $request['search'],
            'status' => $status,
            'from' => $request['from_date'],
            'to' => $request['to_date'],
            'filter_By' => $request->get('type', 'all'),
        ]), RefundRequestExportFile::EXPORT_XLSX);
    }

    private function getStatusChangeBlockedResponse(string $reason, Model $refund, string $status): JsonResponse
    {
        return match ($reason) {
            RefundRequestService::REASON_STATUS_CHANGE_LIMIT_REACHED => response()->json(['error' => $status == RefundRequestService::STATUS_APPROVED
                ? translate('You have already approved this refund :count times.', ['count' => RefundRequestService::STATUS_CHANGE_LIMIT])
                : translate('You have already rejected this refund :count times.', ['count' => RefundRequestService::STATUS_CHANGE_LIMIT])]),
            RefundRequestService::REASON_CHANGED_BY_ADMIN => response()->json(['error' => translate('Refunded status cannot be changed').'!! '.translate('Admin already changed the status').': '.$refund->status.'!!']),
            OrderService::REASON_ORDER_CLOSED => response()->json(['error' => translate('This order was returned or closed, so it cannot be refunded')]),
            default => response()->json(['message' => translate('Refunded status cannot be changed').'!!']),
        };
    }

    private function isRefundBlockedByClosedOrder(int|string $orderId, string $status): bool
    {
        if ($status === RefundRequestService::STATUS_REJECTED) {
            return false;
        }

        $order = $this->orderService->lockForStatusChange(id: $orderId);

        return $order !== null && $this->orderService->isClosedWithoutDelivery(order: $order);
    }

    private function getListFilters(Request $request, ?string $status, int $vendorId): array
    {
        return array_filter([
            'status' => $status,
            RefundRequestService::FILTER_DATE_FROM => $request['from_date'],
            RefundRequestService::FILTER_DATE_TO => $request['to_date'],
            RefundRequestService::FILTER_ORDER_SELLER_IS => RefundRequestService::SELLER_IS_SELLER,
            RefundRequestService::FILTER_ORDER_SELLER_ID => $vendorId,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    private function findVendorRefund(mixed $id, int $vendorId, array $relations = []): ?Model
    {
        return $this->refundRequestService->findBy(
            params: [
                'id' => $id,
                RefundRequestService::FILTER_ORDER_SELLER_IS => RefundRequestService::SELLER_IS_SELLER,
                RefundRequestService::FILTER_ORDER_SELLER_ID => $vendorId,
            ],
            relations: $relations,
        );
    }
}
