<?php

namespace App\Traits;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Events\AnalyticsAuctionProductFiguresRequestedEvent;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\CouponService;
use App\Services\New\OrderService;
use App\Services\New\ProductService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

trait AnalyticsPresentationTrait
{
    public const GUIDE_PLUS = '+';

    public const AUCTION_ROW_KEY_PREFIX = 'auction-';

    public const DETAIL_SORT_KEYS = ['name', 'stock', 'date'];

    public const GUIDE_MINUS = '−';

    public const GUIDE_TIMES = '×';

    public const GUIDE_DIVIDE = '÷';

    public const GUIDE_MIN_AMOUNT = 0.005;

    use ComparablePeriodTrait;

    public function reportPeriod(FilterRequest $request): array
    {
        $period = $this->resolveComparablePeriod(period: $request->period(), from: $request->validated('from'), to: $request->validated('to'));
        $period['interval'] = $this->resolveInterval(start: $period['start'], end: $period['end'], requested: $request->validated('interval'));
        $period['label'] = $this->periodLabel(start: $period['start'], end: $period['end']);

        return $period;
    }

    public function periodLabel(CarbonInterface $start, CarbonInterface $end): string
    {
        return $start->isSameDay($end) ? $start->format('d M Y') : $start->format('d M Y').' – '.$end->format('d M Y');
    }

    public function comparisonLabels(array $period): array
    {
        if (! $period['start']->isSameDay($period['end'])) {
            return ['current' => translate('Current period'), 'previous' => translate('Previous period'), 'versus' => translate('Vs previous period')];
        }

        $previous = $period['previous_start']->isYesterday() ? translate('Yesterday') : $period['previous_start']->format('d M Y');

        return [
            'current' => $period['start']->isToday() ? translate('Today') : $period['start']->format('d M Y'),
            'previous' => $previous,
            'versus' => $period['previous_start']->isYesterday() ? translate('Vs yesterday') : translate('Vs :date', ['date' => $previous]),
        ];
    }

    public function previousAmountNote(array $period, string $amount): string
    {
        return $period['start']->isSameDay($period['end'])
            ? $this->comparisonLabels(period: $period)['previous'].' '.$amount
            : translate('Previous period :amount', ['amount' => $amount]);
    }

    public function inHouseProductListUrl(?string $module): ?string
    {
        return match ($module) {
            BusinessModule::RETAIL => route('admin.retail.products.list', ['type' => 'in-house']),
            BusinessModule::WHOLESALE => Route::has('admin.wholesale.products.list') ? route('admin.wholesale.products.list') : null,
            BusinessModule::AUCTION => Route::has('admin.auction.products.list') ? route('admin.auction.products.list', ['type' => 'inhouse', 'auction_status' => 'all']) : null,
            default => null,
        };
    }

    public function vendorProductListUrl(?string $module): ?string
    {
        return match ($module) {
            BusinessModule::RETAIL => route('admin.retail.products.list', ['type' => 'vendor']),
            BusinessModule::WHOLESALE => Route::has('admin.wholesale.products.list') ? route('admin.wholesale.products.list') : null,
            BusinessModule::AUCTION => Route::has('admin.auction.products.list') ? route('admin.auction.products.list', ['type' => 'vendors', 'auction_status' => 'all']) : null,
            default => null,
        };
    }

    public function exportParameters(FilterRequest $request): array
    {
        $period = $this->reportPeriod(request: $request);
        $parameters = array_diff_key($request->validated(), array_flip(['page', 'period', 'from', 'to']));
        ksort($parameters);

        return $parameters + [
            'period' => AnalyticsPeriod::CUSTOM,
            'from' => $period['start']->format('Y-m-d'),
            'to' => $period['end']->format('Y-m-d'),
        ];
    }

    public function carriedQuery(FilterRequest $request, array $except): array
    {
        return array_filter(
            array_diff_key($request->validated(), array_flip($except)),
            fn (mixed $value): bool => is_scalar($value) && $value !== '',
        );
    }

    public function reportFilters(FilterRequest $request, array $period, ?string $module): array
    {
        $permitted = $request->permittedModules();
        $intervals = array_intersect_key($this->intervalLabels(), array_flip($this->availableIntervals(start: $period['start'], end: $period['end'])));

        return [
            'period' => $request->period(),
            'from' => $period['start']->format('Y-m-d'),
            'to' => $period['end']->format('Y-m-d'),
            'business_module' => $module ?? AnalyticsPeriod::ALL_MODULES,
            'interval' => $period['interval'],
            'search' => $request->validated('search'),
            'sort' => $request->validated('sort'),
            'direction' => $request->sortDirection(),
            'ranking' => $request->ranking(),
            'periods' => [
                AnalyticsPeriod::TODAY => translate('Today'),
                AnalyticsPeriod::LAST_7_DAYS => translate('Last 7 days'),
                AnalyticsPeriod::LAST_30_DAYS => translate('Last 30 days'),
                AnalyticsPeriod::THIS_MONTH => translate('This month'),
                AnalyticsPeriod::THIS_YEAR => translate('This year'),
                AnalyticsPeriod::CUSTOM => translate('Custom date'),
            ],
            'modules' => array_merge(
                [AnalyticsPeriod::ALL_MODULES => translate('All modules')],
                array_intersect_key($this->moduleLabels(), array_flip($permitted)),
            ),
            'has_module_choice' => $request->hasModuleChoice(),
            'intervals' => $intervals,
            'has_interval_choice' => count($intervals) > 1,
            'current_label' => $this->comparisonLabels(period: $period)['current'],
            'previous_label' => $this->comparisonLabels(period: $period)['previous'],
            'versus_label' => $this->comparisonLabels(period: $period)['versus'],
        ];
    }

    public function intervalLabels(): array
    {
        return [
            AnalyticsPeriod::INTERVAL_HOURLY => translate('Hourly'),
            AnalyticsPeriod::INTERVAL_DAILY => translate('Daily'),
            AnalyticsPeriod::INTERVAL_WEEKLY => translate('Weekly'),
            AnalyticsPeriod::INTERVAL_MONTHLY => translate('Monthly'),
            AnalyticsPeriod::INTERVAL_YEARLY => translate('Yearly'),
        ];
    }

    public function moduleLabels(): array
    {
        return [
            BusinessModule::RETAIL => translate('Retail'),
            BusinessModule::WHOLESALE => translate('Wholesale'),
            BusinessModule::AUCTION => translate('Auction'),
        ];
    }

    public function exportFilters(array $criteria, ?string $searchValue): array
    {
        $criteria[translate('Search')] = $searchValue ?? '';

        return $criteria;
    }

    public function scopeFilter(FilterRequest $request): array
    {
        return ['value' => $request->scope(), 'options' => $this->scopeLabels()];
    }

    public function scopeLabels(): array
    {
        return [
            AnalyticsPeriod::SCOPE_ALL => translate('All'),
            AnalyticsPeriod::SCOPE_ADMIN => translate('In-house'),
            AnalyticsPeriod::SCOPE_VENDOR => translate('Vendors'),
        ];
    }

    public function scopeSellerIs(string $scope): ?string
    {
        return match ($scope) {
            AnalyticsPeriod::SCOPE_ADMIN => OrderService::SELLER_IS_ADMIN,
            AnalyticsPeriod::SCOPE_VENDOR => OrderService::SELLER_IS_SELLER,
            default => null,
        };
    }

    public function ledgerOwnerScope(string $scope, array $sources): array
    {
        return [
            'sources' => $sources,
            'accounts' => $scope === AnalyticsPeriod::SCOPE_VENDOR
                ? [LedgerAccount::AUCTION_COMMISSION_REVENUE, LedgerAccount::SUBSCRIPTION_REVENUE]
                : [LedgerAccount::INHOUSE_SALES],
        ];
    }

    public function scopeProductAddedBy(string $scope): ?string
    {
        return match ($scope) {
            AnalyticsPeriod::SCOPE_ADMIN => ProductService::ADDED_BY_ADMIN,
            AnalyticsPeriod::SCOPE_VENDOR => ProductService::ADDED_BY_SELLER,
            default => null,
        };
    }

    public function scopeCouponAddedBy(string $scope): ?string
    {
        return match ($scope) {
            AnalyticsPeriod::SCOPE_ADMIN => CouponService::ADDED_BY_ADMIN,
            AnalyticsPeriod::SCOPE_VENDOR => CouponService::ADDED_BY_SELLER,
            default => null,
        };
    }

    public function exportModuleLabel(?string $module): string
    {
        return $module === null ? translate('All modules') : ($this->moduleLabels()[$module] ?? $module);
    }

    public function growthBadge(float $current, float $previous, bool $higherIsBetter = true): array
    {
        $percent = $this->growthPercent(current: $current, previous: $previous);

        if ($percent === null) {
            $isRise = $current > 0;

            return ['text' => translate('New'), 'direction' => $isRise ? 'up' : 'down', 'tone' => $isRise === $higherIsBetter ? 'good' : 'bad'];
        }

        $direction = $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat');
        $isGood = $direction === 'flat' ? null : (($direction === 'up') === $higherIsBetter);

        return [
            'text' => number_format(abs($percent), 1).'%',
            'direction' => $direction,
            'tone' => $isGood === null ? 'neutral' : ($isGood ? 'good' : 'bad'),
        ];
    }

    public function growthPercentText(?float $percent): string
    {
        if ($percent === null) {
            return translate('New');
        }

        $arrow = $percent > 0 ? '↑ ' : ($percent < 0 ? '↓ ' : '');

        return $arrow.number_format(abs($percent), 1).'%';
    }

    public function moneyGrowthBadge(float $current, float $previous, bool $higherIsBetter = true): array
    {
        $badge = $this->growthBadge(current: $current, previous: $previous, higherIsBetter: $higherIsBetter);

        if ($this->growthPercent(current: $current, previous: $previous) === null) {
            $badge['text'] = ($current > 0 ? '+' : '').$this->compactMoney(usdAmount: $current);
        }

        return $badge;
    }

    public function isAuctionReport(?string $module): bool
    {
        return $module === BusinessModule::AUCTION && $this->isAuctionPermitted();
    }

    private function isAuctionPermitted(): bool
    {
        return isset(businessModuleManager()->permittedBusinessModules()[BusinessModule::AUCTION]);
    }

    public function auctionProductFigures(FilterRequest $request, array $period, ?int $sellerId, int $dataLimit, ?int $page = null, bool $isDetailsOnly = false, int $topLimit = 0, int $savedLimit = 0, ?Carbon $savedTrendFrom = null, ?string $sellerIs = null, string $savedTrendInterval = AnalyticsPeriod::INTERVAL_MONTHLY): AnalyticsAuctionProductFiguresRequestedEvent
    {
        $event = new AnalyticsAuctionProductFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            sellerId: $sellerId,
            searchValue: $request->validated('search'),
            sortBy: $request->validated('sort'),
            direction: $request->sortDirection(),
            dataLimit: $dataLimit,
            page: $page,
            isDetailsOnly: $isDetailsOnly,
            topLimit: $topLimit,
            savedLimit: $savedLimit,
            savedTrendFrom: $savedTrendFrom,
            sellerIs: $sellerIs,
            savedTrendInterval: $savedTrendInterval,
        );
        event($event);

        return $event;
    }

    public function requestAuctionOrderFigures(array $period, ?int $sellerId, bool $needsSoldList = false, ?string $searchValue = null, ?string $sortBy = null, string $direction = AnalyticsPeriod::SORT_DESC, int $dataLimit = 10, ?int $page = null, ?string $sellerIs = null, bool $needsStoreSales = false): AnalyticsAuctionOrderFiguresRequestedEvent
    {
        $event = new AnalyticsAuctionOrderFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            interval: $period['interval'],
            sellerId: $sellerId,
            needsSoldList: $needsSoldList,
            searchValue: $searchValue,
            sortBy: $sortBy,
            direction: $direction,
            dataLimit: $dataLimit,
            page: $page,
            sellerIs: $sellerIs,
            needsStoreSales: $needsStoreSales,
        );
        event($event);

        return $event;
    }

    public function productDisplayName(array $catalog, int|string|null $productId, ?string $savedName): string
    {
        return ($catalog[$productId]['name'] ?? null) ?: ($savedName ?: translate('Deleted product'));
    }

    public function coversAuctionOrders(?string $module): bool
    {
        return $module === null || $this->isAuctionReport(module: $module);
    }

    public function auctionStoreKey(array $auction): string
    {
        return match (true) {
            $auction['is_customer'] => AnalyticsAuctionOrderFiguresRequestedEvent::STORE_KEY_CUSTOMER,
            $auction['is_inhouse'] => AnalyticsAuctionOrderFiguresRequestedEvent::STORE_KEY_ADMIN,
            default => $auction['store_key'],
        };
    }

    public function auctionOrderStatus(string $status): array
    {
        return $status === AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_DELIVERED
            ? ['key' => OrderService::STATUS_DELIVERED, 'label' => translate('Delivered')]
            : ['key' => OrderService::STATUS_PROCESSING, 'label' => translate('Ready to delivery')];
    }

    public function auctionStatusBuckets(array $statusCounts): array
    {
        $labels = [
            AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_READY_TO_CLAIM => [translate('Ready to claim'), 'pending'],
            AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_READY_TO_DELIVERY => [translate('Ready to delivery'), 'in_progress'],
            AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_CANCELED => [translate('Canceled'), 'cancelled'],
            AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_UNSOLD => [translate('Unsold'), 'failed'],
            AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_DELIVERED => [translate('Delivered'), 'completed'],
        ];
        $total = array_sum($statusCounts);
        $buckets = [];

        foreach ($labels as $key => [$label, $tone]) {
            $count = (int) ($statusCounts[$key] ?? 0);
            $buckets[$key] = [
                'key' => $key,
                'tone' => $tone,
                'label' => $label,
                'count' => $count,
                'value' => $this->compactNumber(value: $count),
                'share' => $this->sharePercent(part: $count, total: $total),
                'of_total' => translate(':percent% of :total', ['percent' => number_format($this->sharePercent(part: $count, total: $total), 1), 'total' => $this->compactNumber(value: $total)]),
            ];
        }

        return ['total' => $total, 'buckets' => $buckets];
    }

    public function auctionStatusWithoutCanceled(array $statusCounts): array
    {
        $auctionStatus = $this->auctionStatusBuckets(statusCounts: $this->auctionCountsWithoutCanceled(statusCounts: $statusCounts));
        unset($auctionStatus['buckets'][AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_CANCELED]);

        return $auctionStatus;
    }

    public function auctionCountsWithoutCanceled(array $statusCounts): array
    {
        unset($statusCounts[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_CANCELED]);

        return $statusCounts;
    }

    public function auctionOrderRates(array $statusCounts): array
    {
        $allOrders = array_sum($statusCounts);
        $canceled = (int) ($statusCounts[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_CANCELED] ?? 0);
        $unsold = (int) ($statusCounts[AnalyticsAuctionOrderFiguresRequestedEvent::STATUS_UNSOLD] ?? 0);

        return [
            'all_orders' => $allOrders,
            'cancellation' => ['rate' => $this->sharePercent(part: $canceled, total: $allOrders), 'orders' => $canceled],
            'unsold' => ['rate' => $this->sharePercent(part: $unsold, total: $allOrders), 'orders' => $unsold],
        ];
    }

    public function auctionRateTiles(array $statusCounts): array
    {
        $rates = $this->auctionOrderRates(statusCounts: $statusCounts);

        return [
            ['label' => translate('Auction cancellation rate'), 'value' => number_format($rates['cancellation']['rate'], 1).'%', 'title' => translate('Canceled auctions: :count', ['count' => number_format($rates['cancellation']['orders'])]), 'alert' => $rates['cancellation']['orders'] > 0],
            ['label' => translate('Auction unsold rate'), 'value' => number_format($rates['unsold']['rate'], 1).'%', 'title' => translate('Unsold auctions: :count', ['count' => number_format($rates['unsold']['orders'])]), 'alert' => $rates['unsold']['orders'] > 0],
        ];
    }

    public function salesTrendWithAuctions(array $salesTrend, array $auctionTrend): array
    {
        foreach ($auctionTrend as $bucket => $sales) {
            $salesTrend[$bucket]['sales'] = ($salesTrend[$bucket]['sales'] ?? 0) + $sales;
        }

        return $salesTrend;
    }

    public function orderTrendWithAuctions(array $orderTrend, array $soldTrend): array
    {
        foreach ($soldTrend as $bucket => $sold) {
            $orderTrend[$bucket] = ($orderTrend[$bucket] ?? 0) + $sold;
        }

        return $orderTrend;
    }

    public function mergeProductInterest(array $wishlistTop, array $wishlistCatalog, array $savedTop, array $savedCatalog, int $limit): array
    {
        $top = $wishlistTop;
        $catalog = $wishlistCatalog;

        foreach ($savedTop as $auctionId => $count) {
            $top['auction-'.$auctionId] = $count;
            $catalog['auction-'.$auctionId] = $savedCatalog[$auctionId] ?? [];
        }

        arsort($top);

        return ['top' => array_slice($top, 0, $limit, true), 'catalog' => $catalog];
    }

    public function includesAuctionProducts(?string $module): bool
    {
        return $module === null && $this->isAuctionReport(module: BusinessModule::AUCTION);
    }

    public function figuresWithAuctions(array $figures, array $auctionFigures, array $keys): array
    {
        foreach ($keys as $key) {
            $figures[$key] = ($figures[$key] ?? 0) + ($auctionFigures[$key] ?? 0);
        }

        return $figures;
    }

    public function auctionKeyedRows(array $rows): array
    {
        $keyed = [];

        foreach ($rows as $id => $row) {
            $key = self::AUCTION_ROW_KEY_PREFIX.($row['product_id'] ?? $id);
            $keyed[$key] = ['product_id' => $key] + $row;
        }

        return $keyed;
    }

    public function auctionKeyedCatalog(array $catalog): array
    {
        $keyed = [];

        foreach ($catalog as $id => $attributes) {
            $keyed[self::AUCTION_ROW_KEY_PREFIX.$id] = $attributes;
        }

        return $keyed;
    }

    public function topRowsWithAuctions(array $rows, array $auctionRows, string $sortKey, int $limit): array
    {
        $merged = [...array_values($rows), ...array_values($this->auctionKeyedRows(rows: $auctionRows))];
        usort($merged, fn (array $first, array $second): int => $second[$sortKey] <=> $first[$sortKey]);

        return array_column(array_slice($merged, 0, $limit), null, 'product_id');
    }

    public function detailSortValues(string $name, ?int $stock, mixed $createdAt): array
    {
        return ['name' => mb_strtolower($name), 'stock' => $stock, 'date' => $createdAt === null ? 0 : strtotime((string) $createdAt)];
    }

    public function detailRowsPage(array $rows, ?string $sortBy, string $direction, int $page, int $dataLimit): array
    {
        $sortKey = in_array($sortBy, self::DETAIL_SORT_KEYS, true) ? $sortBy : 'date';
        $sign = $direction === AnalyticsPeriod::SORT_ASC ? 1 : -1;
        usort($rows, fn (array $first, array $second): int => $sign * ($first['sort'][$sortKey] <=> $second['sort'][$sortKey]));

        return array_slice($rows, (max($page, 1) - 1) * $dataLimit, $dataLimit);
    }

    public function hasCombinedInterest(?string $module): bool
    {
        return $module === null && $this->isAuctionReport(module: BusinessModule::AUCTION);
    }

    public function interestWithSavedAuctions(array $interest, FilterRequest $request, array $period, ?int $sellerId, int $limit, CarbonInterface $trendStart, ?string $sellerIs = null, string $trendInterval = AnalyticsPeriod::INTERVAL_MONTHLY): array
    {
        $figures = $this->auctionProductFigures(request: $request, period: $period, sellerId: $sellerId, dataLimit: 1, savedLimit: $limit, savedTrendFrom: Carbon::parse($trendStart), sellerIs: $sellerIs, savedTrendInterval: $trendInterval)->figures;
        $saved = $figures['saved'] ?? null;

        if ($saved === null) {
            return $interest;
        }

        $counts = $interest['counts'];

        foreach ($saved['trend'] as $bucket => $count) {
            $counts[$bucket] = ($counts[$bucket] ?? 0) + $count;
        }

        return [
            'current' => $interest['current'] + $saved['current'],
            'previous' => $interest['previous'] + $saved['previous'],
            'counts' => $counts,
        ] + $this->mergeProductInterest(wishlistTop: $interest['top'], wishlistCatalog: $interest['catalog'], savedTop: $saved['top'], savedCatalog: $figures['catalog'], limit: $limit);
    }

    public function auctionStatusBadge(string $status): array
    {
        return match ($status) {
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_PENDING => ['key' => 'pending', 'label' => translate('In review')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_DENIED => ['key' => 'cancelled', 'label' => translate('Denied')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_CANCELED => ['key' => 'cancelled', 'label' => translate('Canceled')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_INACTIVE => ['key' => 'failed', 'label' => translate('Inactive')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_LIVE => ['key' => 'completed', 'label' => translate('Live')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_READY_TO_CLAIM => ['key' => 'pending', 'label' => translate('Ready to claim')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_SOLD => ['key' => 'completed', 'label' => translate('Sold')],
            AnalyticsAuctionProductFiguresRequestedEvent::STATUS_UNSOLD => ['key' => 'failed', 'label' => translate('Unsold')],
            default => ['key' => 'pending', 'label' => translate('Upcoming')],
        };
    }

    public function productOwnerLabel(bool $isInhouse, bool $isCustomer = false): string
    {
        return match (true) {
            $isInhouse => translate('In-house'),
            $isCustomer => translate('Customer'),
            default => translate('Vendor'),
        };
    }

    public function productInterestPanel(int $current, int $previous, array $counts, array $top, array $catalog, array $categoryNames, Carbon $trendStart, Carbon $end, string $currentLabel, ?string $interval = null): array
    {
        $buckets = $this->intervalBuckets(start: $trendStart, end: $end, interval: $interval ?? AnalyticsPeriod::INTERVAL_MONTHLY);
        $listedTotal = array_sum($top);

        return [
            'total' => number_format($current),
            'growth' => $this->growthBadge(current: $current, previous: $previous),
            'range' => $interval === null ? $trendStart->format('M Y').' – '.$end->format('M Y') : null,
            'follows_dates' => $interval !== null,
            'chart' => [
                'type' => 'area',
                'tab' => 'wishlist',
                'color' => '#8b5cf6',
                'height' => 240,
                'labels' => array_values($buckets),
                'series' => ['wishlist' => ['current' => array_map(fn (string $bucket): int => $counts[$bucket] ?? 0, array_keys($buckets)), 'previous' => null]],
                'money' => ['wishlist' => false],
                'currency' => '',
                'currentLabel' => $currentLabel,
            ],
            'top' => array_map(fn (int|string $productId, int $count): array => [
                'name' => $catalog[$productId]['name'] ?? translate('Deleted product'),
                'category' => $categoryNames[$catalog[$productId]['category_id'] ?? 0] ?? '—',
                'value' => number_format($count),
                'share' => $this->sharePercent(part: $count, total: $listedTotal),
            ], array_keys($top), $top),
        ];
    }

    public function sharePercent(float $part, float $total): float
    {
        return $total > 0 ? round($part / $total * 100, 1) : 0.0;
    }

    public function fullMoney(float|int $usdAmount): string
    {
        return setCurrencySymbol(amount: usdToDefaultCurrency(amount: $usdAmount), currencyCode: getCurrencyCode());
    }

    public function compactMoney(float|int $usdAmount): string
    {
        return $this->compactDisplayMoney(amount: usdToDefaultCurrency(amount: $usdAmount));
    }

    public function kpiMoney(float|int $usdAmount): string
    {
        $amount = usdToDefaultCurrency(amount: $usdAmount);

        return abs($amount) < 1_000_000
            ? $this->fullMoney(usdAmount: $usdAmount)
            : $this->compactDisplayMoney(amount: $amount, precision: 2, thousandSuffix: 'K');
    }

    public function cardMoney(float|int $usdAmount): string
    {
        return $this->compactDisplayMoney(amount: usdToDefaultCurrency(amount: $usdAmount), precision: 2, thousandSuffix: 'K');
    }

    public function compactDisplayMoney(float|int $amount, int $precision = 1, string $thousandSuffix = 'k'): string
    {
        $absolute = abs($amount);
        $number = match (true) {
            $absolute >= 1_000_000_000 => number_format($absolute / 1_000_000_000, $precision).'B',
            $absolute >= 1_000_000 => number_format($absolute / 1_000_000, $precision).'M',
            $absolute >= 1_000 => number_format($absolute / 1_000, $precision).$thousandSuffix,
            default => number_format(roundMoney(value: $absolute, decimals: getMoneyDecimals()), getMoneyDecimals()),
        };
        $symbol = getCurrencySymbol(currencyCode: getCurrencyCode());
        $formatted = getWebConfig('currency_symbol_position') === 'right' ? $number.$symbol : $symbol.$number;

        return ($amount < 0 ? '-' : '').$formatted;
    }

    public function compactNumber(float|int $value): string
    {
        $absolute = abs($value);

        $formatted = match (true) {
            $absolute >= 1_000_000 => number_format($absolute / 1_000_000, 1).'M',
            $absolute >= 10_000 => number_format($absolute / 1_000, 1).'k',
            default => number_format($absolute),
        };

        return ($value < 0 ? '-' : '').$formatted;
    }

    public function chartMoney(float|int $usdAmount): float
    {
        return (float) usdToDefaultCurrency(amount: $usdAmount);
    }

    public function compareSeries(array $period, array $current, array $previous, callable $value): array
    {
        $currentBuckets = $this->intervalBuckets(start: $period['start'], end: $period['end'], interval: $period['interval']);
        $previousBuckets = $this->intervalBuckets(start: $period['previous_start'], end: $period['previous_end'], interval: $period['interval']);
        $previousKeys = array_keys($previousBuckets);
        $series = ['labels' => array_values($currentBuckets), 'previous_labels' => [], 'current' => [], 'previous' => []];

        foreach (array_keys($currentBuckets) as $index => $bucket) {
            $series['current'][] = $value($current[$bucket] ?? null);
            $previousBucket = $previousKeys[$index] ?? null;
            $series['previous'][] = $previousBucket === null ? null : $value($previous[$previousBucket] ?? null);
            $series['previous_labels'][] = $previousBucket === null ? null : $previousBuckets[$previousBucket];
        }

        return $series;
    }

    public function guideBasics(): array
    {
        return [
            translate('Every number on this page covers the dates you picked at the top. For example, choosing This month shows only this month\'s activity.'),
            translate('The previous period is the same number of days just before your dates. If you pick 1 to 10 March, it is compared with 20 to 29 February.'),
            translate('This month and This year are compared with the same dates one month or one year earlier. On 16 November, This year (1 January to 16 November) is compared with 1 January to 16 November of last year.'),
            translate('The percentage next to a number shows how much it went up or down against the previous period. New means there was nothing to compare with last time.'),
            translate('Sales count orders placed in your dates. Canceled, failed and returned orders are left out, so they never make sales look bigger than they are.'),
            translate('A refund lowers sales once it is approved. A refund that is still pending or was rejected changes nothing.'),
            translate('Earnings, expenses and profit come from the accounting records when they exist for your dates, otherwise from the older reports. The label under the page title tells you which one is used.'),
            translate('Short amounts such as $8.4K mean about 8,400. Point at any amount to see the exact figure.'),
            translate('All amounts are shown in your store\'s default currency.'),
        ];
    }

    public function guideRow(string $figure, string $formula, ?string $note = null, array $modules = [], bool $isModuleComparison = false, array $noteModules = []): array
    {
        return [
            'figure' => $figure,
            'formula' => $formula,
            'note' => $note,
            'modules' => $modules,
            'is_module_comparison' => $isModuleComparison,
            'note_modules' => $noteModules,
        ];
    }

    public function guidePanel(array $rows, array $breakdowns = []): array
    {
        $permitted = array_keys(businessModuleManager()->permittedBusinessModules());
        $isModuleShown = fn (array $modules): bool => $modules === [] || array_intersect($modules, $permitted) !== [];
        $isComparisonShown = fn (bool $isModuleComparison): bool => ! $isModuleComparison || count($permitted) > 1;

        $rows = array_filter($rows, fn (array $row): bool => $isModuleShown($row['modules']) && $isComparisonShown($row['is_module_comparison']));
        $rows = array_map(fn (array $row): array => $isModuleShown($row['note_modules']) ? $row : [...$row, 'note' => null], $rows);
        $breakdowns = array_filter($breakdowns, fn (?array $breakdown): bool => $breakdown !== null && $isComparisonShown($breakdown['is_module_comparison']));

        return ['basics' => $this->guideBasics(), 'rows' => array_values($rows), 'breakdowns' => array_values($breakdowns)];
    }

    public function guideBreakdown(string $title, array $lines, string $totalLabel, float $total, bool $isMoney = true, ?string $caption = null, bool $isFormula = false, bool $isModuleComparison = false): array
    {
        $lines = array_values(array_filter($lines));
        $sum = 0.0;

        if ($lines !== [] && $lines[0]['operator'] === self::GUIDE_PLUS) {
            $lines[0]['operator'] = '';
            $lines[0]['amount'] = ltrim(substr($lines[0]['amount'], strlen(self::GUIDE_PLUS)));
        }

        foreach ($lines as $line) {
            if (! $line['is_subtotal']) {
                $sum += $line['operator'] === self::GUIDE_MINUS ? -$line['value'] : $line['value'];
            }
        }

        return [
            'title' => $title,
            'caption' => $caption,
            'lines' => $lines,
            'total_label' => $totalLabel,
            'total' => $isFormula && ! $isMoney ? number_format($total, 2) : $this->guideAmount(value: $total, isMoney: $isMoney),
            'check' => ['is_formula' => $isFormula, 'sum' => $sum, 'total' => $total],
            'is_module_comparison' => $isModuleComparison,
        ];
    }

    public function guideLine(string $label, float $value, string $operator = self::GUIDE_PLUS, bool $isMoney = true, bool $isOptional = false, bool $isSubtotal = false): ?array
    {
        if ($isOptional && abs($value) < self::GUIDE_MIN_AMOUNT) {
            return null;
        }

        if ($value < 0 && in_array($operator, [self::GUIDE_PLUS, self::GUIDE_MINUS], true)) {
            $operator = $operator === self::GUIDE_PLUS ? self::GUIDE_MINUS : self::GUIDE_PLUS;
            $value = -$value;
        }

        return [
            'label' => $label,
            'operator' => $operator,
            'value' => $value,
            'amount' => ($operator === '' ? '' : $operator.' ').$this->guideAmount(value: $value, isMoney: $isMoney),
            'is_subtotal' => $isSubtotal,
        ];
    }

    public function guideRemainder(string $label, float $total, float $sumOfParts, bool $isMoney = true): ?array
    {
        return $this->guideLine(label: $label, value: $total - $sumOfParts, isMoney: $isMoney, isOptional: true);
    }

    public function guideAmount(float $value, bool $isMoney = true): string
    {
        return $isMoney ? $this->fullMoney(usdAmount: $value) : number_format($value, floor($value) == $value ? 0 : 2);
    }
}
