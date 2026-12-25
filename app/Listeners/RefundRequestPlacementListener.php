<?php

namespace App\Listeners;

use App\Events\RefundRequestPlacementRequestedEvent;
use App\Services\New\OrderDetailService;
use App\Services\New\RefundRequestService;
use App\Services\New\RefundStatusService;
use Illuminate\Support\Facades\DB;

class RefundRequestPlacementListener
{
    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly RefundRequestService $refundRequestService,
        private readonly RefundStatusService $refundStatusService,
    ) {}

    public function handle(RefundRequestPlacementRequestedEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $orderDetail = $this->orderDetailService->lockForRefundRequest(id: $event->orderDetailId);

            if ($orderDetail === null) {
                $event->failureReason = OrderDetailService::REASON_REFUND_ITEM_NOT_FOUND;

                return;
            }

            $event->failureReason = $this->orderDetailService->getRefundRequestBlocker(orderDetail: $orderDetail, refundDayLimit: $event->refundDayLimit, orderStatus: $orderDetail->order?->order_status);

            if ($event->failureReason !== null) {
                return;
            }

            $event->refundRequest = $this->refundRequestService->create(data: [
                'order_details_id' => $orderDetail->id,
                'customer_id' => $event->customerId,
                'status' => RefundRequestService::STATUS_PENDING,
                'amount' => $this->orderDetailService->getRefundDetails(orderDetail: $orderDetail, order: $orderDetail->order)['total_refundable_amount'],
                'product_id' => $orderDetail->product_id,
                'order_id' => $orderDetail->order_id,
                'refund_reason' => $event->refundReason,
                'images' => $event->images,
            ]);
            $this->refundStatusService->createForStatusChange(
                refundRequestId: $event->refundRequest->id,
                changedBy: RefundRequestService::CHANGED_BY_CUSTOMER,
                changedById: $event->customerId,
                status: RefundRequestService::STATUS_PENDING,
                message: null,
            );
            $event->orderDetail = $this->orderDetailService->update(id: $orderDetail->id, data: ['refund_request' => OrderDetailService::REFUND_REQUEST_PENDING]);
        });
    }
}
