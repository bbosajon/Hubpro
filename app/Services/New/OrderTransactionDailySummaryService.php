<?php

namespace App\Services\New;

use App\Models\OrderTransactionDailySummary;
use App\Services\BaseService;
use App\Traits\DailySummaryTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderTransactionDailySummaryService extends BaseService
{
    use DailySummaryTrait;

    public const SOURCE_COLUMNS = ['seller_is', 'seller_id', 'status', 'seller_amount', 'admin_commission', 'order_id', 'created_at'];

    public const BUSINESS_MODULE_UNLINKED = 'none';

    private const FILTER_COLUMNS = ['seller_is', 'seller_id', 'status'];

    private const SELLER_STATUS_DATE_INDEX = 'order_transaction_daily_summaries_seller_status_date_index';

    private const AMOUNT_COLUMNS = [OrderTransactionService::AMOUNT_COLUMN_SELLER_AMOUNT, OrderTransactionService::AMOUNT_COLUMN_ADMIN_COMMISSION];

    private const WEEK_DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function __construct(OrderTransactionDailySummary $orderTransactionDailySummary)
    {
        parent::__construct($orderTransactionDailySummary);
    }

    public function sumAmounts(string $amountColumn, string|CarbonInterface $from, string|CarbonInterface $until, string $bucket, array $filters, ?string $businessModule = null): Collection
    {
        if (! in_array($amountColumn, self::AMOUNT_COLUMNS, true)) {
            return collect();
        }

        $filters = array_intersect_key($filters, array_flip(self::FILTER_COLUMNS));

        return $this->sumPeriodAmounts(
            summaryQuery: $this->query()->toBase()
                ->where($filters)
                ->when($businessModule !== null, fn (QueryBuilder $query) => $query->where('business_module', $businessModule))
                ->when($this->isEverySellerOfTypeRead(filters: $filters, businessModule: $businessModule), fn (QueryBuilder $query) => $query->forceIndex(self::SELLER_STATUS_DATE_INDEX)),
            summaryAmountColumn: $amountColumn,
            sourceQuery: $this->sourceQuery(filters: $filters, businessModule: $businessModule),
            sourceAmountColumn: 'order_transactions.'.$amountColumn,
            sourceCreatedAtColumn: 'order_transactions.created_at',
            from: $from,
            until: $until,
            bucket: $bucket,
        );
    }

    /** @return array<int, mixed> */
    public function getSellerDisbursedStatistics(int $sellerId, string $amountColumn, ?string $statisticsType = null): array
    {
        $period = $this->getStatisticsPeriod(statisticsType: $statisticsType);

        if ($period === null || ! in_array($amountColumn, self::AMOUNT_COLUMNS, true)) {
            return [];
        }

        $sums = $this->sumAmounts(
            amountColumn: $amountColumn,
            from: $period['from'],
            until: $period['until'],
            bucket: $period['group_by'],
            filters: $this->disbursedSellerFilters(sellerId: $sellerId),
        );

        $amounts = [];
        foreach ($period['range'] as $periodValue) {
            $amounts[$periodValue] = $sums->firstWhere($period['group_by'], $periodValue)['sums'] ?? 0;
        }

        return array_values($amounts);
    }

    /** @return array<int, mixed> */
    public function getSellerMonthlyDisbursedTotals(int $sellerId, string $amountColumn): array
    {
        if (! in_array($amountColumn, self::AMOUNT_COLUMNS, true)) {
            return [];
        }

        $sums = $this->sumAmounts(
            amountColumn: $amountColumn,
            from: Carbon::now()->startOfYear(),
            until: Carbon::now()->startOfYear()->addYear(),
            bucket: self::BUCKET_MONTH,
            filters: $this->disbursedSellerFilters(sellerId: $sellerId),
        );

        $totals = [];
        for ($month = 1; $month <= 12; $month++) {
            $totals[] = $sums->firstWhere(self::BUCKET_MONTH, $month)['sums'] ?? 0;
        }

        return $totals;
    }

    public function getFirstSourceDay(): ?string
    {
        $firstCreatedAt = DB::table('order_transactions')->where('created_at', '>=', self::EARLIEST_SUMMARY_DAY)->min('created_at');

        return $firstCreatedAt === null ? null : substr((string) $firstCreatedAt, 0, 10);
    }

    protected function getSourceRowsBetween(string $fromDay, string $untilDay): array
    {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT DATE(order_transactions.created_at) AS summary_date, COALESCE(orders.business_module, '".self::BUSINESS_MODULE_UNLINKED."') AS business_module,
                COALESCE(order_transactions.seller_is, '') AS seller_is, order_transactions.seller_id AS seller_id,
                COALESCE(order_transactions.status, '') AS status, COUNT(*) AS transaction_count,
                SUM(order_transactions.seller_amount) AS seller_amount, SUM(order_transactions.admin_commission) AS admin_commission
             FROM order_transactions
             LEFT JOIN orders ON orders.id = order_transactions.order_id
             WHERE order_transactions.created_at >= ? AND order_transactions.created_at < ?
             GROUP BY DATE(order_transactions.created_at), COALESCE(orders.business_module, '".self::BUSINESS_MODULE_UNLINKED."'), COALESCE(order_transactions.seller_is, ''),
                order_transactions.seller_id, COALESCE(order_transactions.status, '')",
            [$fromDay, $untilDay],
        ));
    }

    protected function dayMarkerRow(): array
    {
        return ['seller_id' => 0, 'status' => '', 'transaction_count' => 0, 'seller_amount' => 0, 'admin_commission' => 0];
    }

    private function sourceQuery(array $filters, ?string $businessModule): QueryBuilder
    {
        $sourceQuery = DB::table('order_transactions');

        foreach ($filters as $column => $value) {
            $sourceQuery->where('order_transactions.'.$column, $value);
        }

        return $sourceQuery->when(
            $businessModule !== null,
            fn (QueryBuilder $query) => $query->whereIn('order_transactions.order_id', DB::table('orders')->select('id')->where('business_module', $businessModule)),
        );
    }

    private function isEverySellerOfTypeRead(array $filters, ?string $businessModule): bool
    {
        return $businessModule === null && isset($filters['seller_is'], $filters['status']) && ! isset($filters['seller_id']);
    }

    private function disbursedSellerFilters(int $sellerId): array
    {
        return ['seller_is' => OrderTransactionService::SELLER_IS_SELLER, 'seller_id' => $sellerId, 'status' => OrderTransactionService::STATUS_DISBURSE];
    }

    /** @return array{from: Carbon, until: Carbon, range: array<int, int|string>, group_by: string}|null */
    private function getStatisticsPeriod(?string $statisticsType): ?array
    {
        return match ($statisticsType ?: OrderTransactionService::STATISTICS_YEAR) {
            OrderTransactionService::STATISTICS_YEAR => [
                'from' => Carbon::now()->startOfYear(),
                'until' => Carbon::now()->startOfYear()->addYear(),
                'range' => range(1, 12),
                'group_by' => self::BUCKET_MONTH,
            ],
            OrderTransactionService::STATISTICS_MONTH => [
                'from' => Carbon::now()->startOfMonth(),
                'until' => Carbon::now()->startOfMonth()->addMonth(),
                'range' => range(1, Carbon::now()->daysInMonth),
                'group_by' => self::BUCKET_DAY,
            ],
            OrderTransactionService::STATISTICS_WEEK => [
                'from' => Carbon::now()->startOfWeek(Carbon::SUNDAY),
                'until' => Carbon::now()->startOfWeek(Carbon::SUNDAY)->addWeek(),
                'range' => self::WEEK_DAYS,
                'group_by' => self::BUCKET_DAY_OF_WEEK,
            ],
            default => null,
        };
    }
}
