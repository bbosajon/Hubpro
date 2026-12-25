<?php

namespace App\Services\New\Analytics;

use App\Services\New\RefundRequestService;
use App\Traits\AnalyticsFigureCacheTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class RefundRequestAnalyticsService extends RefundRequestService
{
    use AnalyticsFigureCacheTrait;

    public function countPendingAcrossModules(?string $businessModule = null, ?int $sellerId = null, ?string $sellerIs = null): int
    {
        return $this->model->newQuery()
            ->where('status', self::STATUS_PENDING)
            ->when($businessModule !== null, fn (Builder $refund) => $refund->whereHasIn('order', fn (Builder $order) => $order->businessModule($businessModule)))
            ->when($sellerId !== null, fn (Builder $refund) => $refund->whereHasIn('order', fn (Builder $order) => $order->where('seller_is', 'seller')->where('seller_id', $sellerId)))
            ->when($sellerIs !== null, fn (Builder $refund) => $refund->whereHasIn('order', fn (Builder $order) => $order->where('seller_is', $sellerIs)))
            ->count();
    }

    public function getRefundedSummaryBetween(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $businessModule, $sellerId): array {
            $row = $this->model->newQuery()
                ->where('status', self::STATUS_REFUNDED)
                ->whereBetween('updated_at', [$from, $to])
                ->when($businessModule !== null, fn (Builder $refund) => $refund->whereHasIn('order', fn (Builder $order) => $order->businessModule($businessModule)))
                ->when($sellerId !== null, fn (Builder $refund) => $refund->whereHasIn('order', fn (Builder $order) => $order->where('seller_is', 'seller')->where('seller_id', $sellerId)))
                ->selectRaw('COUNT(*) AS refunds, COUNT(DISTINCT order_id) AS orders, COALESCE(SUM(amount), 0) AS amount')
                ->toBase()
                ->first();

            return ['refunds' => (int) $row->refunds, 'orders' => (int) $row->orders, 'amount' => (float) $row->amount];
        }, sellerId: $sellerId);
    }
}
