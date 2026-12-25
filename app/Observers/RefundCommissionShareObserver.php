<?php

namespace App\Observers;

use App\Models\RefundRequest;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use Illuminate\Database\Eloquent\Model;

class RefundCommissionShareObserver
{
    public function __construct(
        private readonly RefundRequestService $refundRequestService,
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
    ) {}

    public function updating(RefundRequest $refund): void
    {
        if (! $this->refundRequestService->needsAdminCommissionShare(refund: $refund)) {
            return;
        }

        $order = $this->orderService->findInAnyBusinessModule(id: $refund->order_id, relations: ['details', 'orderTransaction']);

        if ($order === null || $order->seller_is !== RefundRequestService::SELLER_IS_SELLER) {
            $refund->admin_commission_share = 0;
            $refund->platform_coupon_share = 0;

            return;
        }

        $base = $this->orderService->getRefundCommissionBase(order: $order, orderDetailId: (int) $refund->order_details_id);

        $refund->admin_commission_share = $this->refundRequestService->calculateAdminCommissionShare(
            orderCommission: $base['commission'],
            lineGoodsAmount: $base['line_goods_amount'],
            orderGoodsAmount: $base['order_goods_amount'],
            refundAmount: (float) $refund->amount,
        );
        $refund->platform_coupon_share = $this->platformCouponShare(refund: $refund, order: $order);
    }

    private function platformCouponShare(RefundRequest $refund, Model $order): float
    {
        $orderDetail = $order->details->firstWhere('id', (int) $refund->order_details_id);

        if ($orderDetail === null || ! $this->orderService->hasPlatformPaidCoupon(order: $order)) {
            return 0.0;
        }

        $refundDetails = $this->orderDetailService->getRefundDetails(orderDetail: $orderDetail, order: $order);

        return $this->refundRequestService->calculatePlatformCouponShare(
            lineCouponShare: (float) $refundDetails['coupon_discount'],
            refundableAmount: (float) $refundDetails['total_refundable_amount'],
            refundAmount: (float) $refund->amount,
        );
    }
}
