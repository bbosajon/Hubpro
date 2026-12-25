<?php

namespace App\Services\New\Analytics;

use App\Services\New\OrderTransactionService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class OrderTransactionAnalyticsService extends OrderTransactionService
{
    use ComparablePeriodTrait;

    public function getPeriodSummary(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null, ?string $status = null): array
    {
        $rows = $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->selectRaw('status, COUNT(*) AS transactions, COALESCE(SUM(order_amount), 0) AS amount, COALESCE(SUM(seller_amount), 0) AS seller_amount, COALESCE(SUM(admin_commission), 0) AS admin_commission, COALESCE(SUM(delivery_charge), 0) AS delivery_charge, COALESCE(SUM(tax), 0) AS tax')
            ->groupBy('status')
            ->toBase()
            ->get();

        $summary = ['transactions' => 0, 'amount' => 0.0, 'statuses' => [], 'components' => ['seller_amount' => 0.0, 'admin_commission' => 0.0, 'delivery_charge' => 0.0, 'tax' => 0.0]];

        foreach ($rows as $row) {
            $summary['transactions'] += (int) $row->transactions;
            $summary['amount'] += (float) $row->amount;
            $summary['statuses'][(string) $row->status] = (int) $row->transactions;

            foreach (array_keys($summary['components']) as $component) {
                $summary['components'][$component] += (float) $row->{$component};
            }
        }

        return $summary;
    }

    public function getPeriodTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

        return $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw("{$bucket} AS bucket, COUNT(*) AS transactions, COALESCE(SUM(order_amount), 0) AS amount")
            ->groupBy('bucket')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->bucket => ['transactions' => (int) $row->transactions, 'amount' => (float) $row->amount]])
            ->all();
    }

    public function getPeriodList(
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $businessModule = null,
        ?string $status = null,
        ?string $searchValue = null,
        int $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        ?int $sellerId = null,
    ): LengthAwarePaginator {
        return $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->with(['order:id,business_module,order_status,shipping_responsibility'])
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($searchValue, fn (Builder $query) => $query->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('order_id', 'like', "%{$searchValue}%")
                    ->orWhere('transaction_id', 'like', "%{$searchValue}%");
            }))
            ->latest('created_at')
            ->latest('id')
            ->paginate(perPage: $dataLimit, page: $page);
    }

    private function periodQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null): Builder
    {
        return $this->model->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->when($businessModule !== null, fn (Builder $query) => $query->whereHasIn('order', fn (Builder $order) => $order->businessModule($businessModule)))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('seller_is', 'seller')->where('seller_id', $sellerId));
    }

    public function getSellerAmountsByStatus(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        return $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw('status, COUNT(*) AS transactions, COUNT(DISTINCT order_id) AS orders, COALESCE(SUM(seller_amount), 0) AS seller_amount')
            ->groupBy('status')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->status => ['transactions' => (int) $row->transactions, 'orders' => (int) $row->orders, 'seller_amount' => (float) $row->seller_amount]])
            ->all();
    }

    public function getEarningAndCommissionTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null, ?int $sellerId = null, ?string $status = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

        return $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->selectRaw("{$bucket} AS bucket, COALESCE(SUM(seller_amount), 0) AS seller_amount, COALESCE(SUM(admin_commission), 0) AS admin_commission")
            ->groupBy('bucket')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->bucket => ['seller_amount' => (float) $row->seller_amount, 'admin_commission' => (float) $row->admin_commission]])
            ->all();
    }

    public function getSettledVendorEarningTotals(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?int $sellerId = null): array
    {
        $byOrder = $this->settledVendorQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->selectRaw('order_id, COALESCE(SUM(seller_amount), 0) AS seller_amount')
            ->groupBy('order_id')
            ->toBase()
            ->pluck('seller_amount', 'order_id')
            ->map(fn (mixed $amount): float => (float) $amount)
            ->all();

        return ['total' => array_sum($byOrder), 'by_order' => $byOrder];
    }

    public function getSettledVendorEarningTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $businessModule = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

        return $this->settledVendorQuery(from: $from, to: $to, businessModule: $businessModule)
            ->selectRaw("{$bucket} AS bucket, COALESCE(SUM(seller_amount), 0) AS seller_amount")
            ->groupBy('bucket')
            ->toBase()
            ->pluck('seller_amount', 'bucket')
            ->map(fn (mixed $amount): float => (float) $amount)
            ->all();
    }

    private function settledVendorQuery(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?int $sellerId = null): Builder
    {
        return $this->periodQuery(from: $from, to: $to, businessModule: $businessModule, sellerId: $sellerId)
            ->where('seller_is', self::SELLER_IS_SELLER)
            ->where('status', self::STATUS_DISBURSE);
    }
}
