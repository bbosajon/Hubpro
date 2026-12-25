<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderTransactionAnalyticsService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderTransactionService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

class VendorEarningsReportBuilder
{
    use AnalyticsPresentationTrait;

    public const SIGN_PLUS = '+';

    public const SIGN_MINUS = '-';

    public const CARD_EARNINGS = 'earnings';

    public const CARD_ORDER_SALES = 'order_sales';

    public const CARD_COMMISSION = 'commission';

    public const SETTLEMENT_SETTLED = 'settled';

    public const SETTLEMENT_ON_HOLD = 'on_hold';

    private const DELIVERY_REVERSAL_EVENTS = [LedgerEvent::ORDER_RETURNED, LedgerEvent::ORDER_CANCELLED_AFTER_DELIVERY];

    public function __construct(
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly VendorReportFigureBuilder $figureBuilder,
        private readonly OrderTransactionAnalyticsService $orderTransactionAnalyticsService,
        private readonly LedgerReportService $ledgerReportService,
    ) {}

    public function deliveredOrderIds(int $sellerId, array $earnings, array $period, ?string $module): ?array
    {
        if ($earnings['source'] !== VendorReportFigureBuilder::SOURCE_LEDGER) {
            return null;
        }

        return $this->ledgerReportService->getPartySourceIds(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $sellerId,
            from: $period['start'],
            to: $period['end'],
            event: LedgerEvent::ORDER_DELIVERED,
            businessModule: $module,
            exceptReversedBy: self::DELIVERY_REVERSAL_EVENTS,
        );
    }

    public function deliveredOrderIdQuery(int $sellerId, array $period, ?string $module): QueryBuilder
    {
        return $this->ledgerReportService->getPartySourceIdQuery(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $sellerId,
            from: $period['start'],
            to: $period['end'],
            event: LedgerEvent::ORDER_DELIVERED,
            businessModule: $module,
            exceptReversedBy: self::DELIVERY_REVERSAL_EVENTS,
        );
    }

    public function detailEntries(int $sellerId, array $period, ?string $module, ?string $settlement, ?string $searchValue, int $dataLimit, int $page): array
    {
        $page = max(1, $page);
        $window = $page * $dataLimit;
        $orders = $this->orderAnalyticsService->getVendorSettledAndHeldOrders(
            from: $period['start'],
            to: $period['end'],
            settledOrderIds: $this->deliveredOrderIdQuery(sellerId: $sellerId, period: $period, module: $module),
            sellerId: $sellerId,
            businessModule: $module,
            includesSettled: $settlement !== OrderTransactionService::STATUS_HOLD,
            includesHeld: $settlement !== OrderTransactionService::STATUS_DISBURSE,
            searchValue: $searchValue,
            dataLimit: $window,
            page: 1,
        );
        $auctions = $settlement !== OrderTransactionService::STATUS_HOLD && $this->figureBuilder->coversAuctionEarnings(module: $module)
            ? $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId, needsSoldList: true, searchValue: $searchValue, dataLimit: $window, page: 1)->soldList
            : null;
        $entries = [
            ...array_map(fn (Model $order): array => ['order' => $order, 'auction' => null, 'date' => strtotime((string) $order->earning_date) ?: 0, 'id' => (int) $order->id], $orders->items()),
            ...array_map(fn (array $auction): array => ['order' => null, 'auction' => $auction, 'date' => strtotime($auction['sold_at']) ?: 0, 'id' => $auction['id']], $auctions?->items() ?? []),
        ];
        usort($entries, fn (array $first, array $second): int => [$second['date'], $second['id']] <=> [$first['date'], $first['id']]);

        return [
            'entries' => array_slice($entries, ($page - 1) * $dataLimit, $dataLimit),
            'total' => $orders->total() + ($auctions?->total() ?? 0),
            'perPage' => $dataLimit,
            'page' => $page,
        ];
    }

    public function settlement(int $sellerId, array $period, ?string $module, array $earnings, ?array $deliveredOrderIds): array
    {
        $onHold = $this->orderTransactionAnalyticsService->getSellerAmountsByStatus(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId)[OrderTransactionService::STATUS_HOLD] ?? ['orders' => 0, 'seller_amount' => 0.0];

        if ($deliveredOrderIds === null) {
            $settledTotals = $this->orderTransactionAnalyticsService->getSettledVendorEarningTotals(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
            $settled = ['amount' => $settledTotals['total'], 'orders' => count($settledTotals['by_order'])];
        } else {
            $settled = ['amount' => max($earnings['earnings'], 0.0), 'orders' => $this->settledEntryCount(sellerId: $sellerId, period: $period, module: $module)];
        }

        $items = [
            self::SETTLEMENT_SETTLED => ['label' => translate('Settled'), ...$settled],
            self::SETTLEMENT_ON_HOLD => ['label' => translate('On hold'), 'amount' => $onHold['seller_amount'], 'orders' => $onHold['orders']],
        ];
        $total = $settled['amount'] + $onHold['seller_amount'];

        return [
            'total' => $total,
            'items' => array_map(fn (array $item): array => [...$item, 'share' => $this->sharePercent(part: $item['amount'], total: $total)], $items),
        ];
    }

    private function settledEntryCount(int $sellerId, array $period, ?string $module): int
    {
        return $this->detailEntries(sellerId: $sellerId, period: $period, module: $module, settlement: OrderTransactionService::STATUS_DISBURSE, searchValue: null, dataLimit: 1, page: 1)['total'];
    }

    public function periodFigures(int $sellerId, array $period, ?string $module): array
    {
        $auction = $this->figureBuilder->coversAuctionEarnings(module: $module)
            ? $this->figureBuilder->auctionFigures(event: $this->figureBuilder->moduleFigures(sellerId: $sellerId, period: $period, module: $module))
            : null;
        $current = $this->figureBuilder->withAuctionEarnings(
            figures: $this->figureBuilder->earningFigures(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module),
            auction: $auction === null ? null : ($auction['current'] ?? []),
        );
        $previous = $this->figureBuilder->withAuctionEarnings(
            figures: $this->figureBuilder->earningFigures(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module),
            auction: $auction === null ? null : ($auction['previous'] ?? []),
        );
        $current['commission_split'] = $this->figureBuilder->commissionSplit(sellerId: $sellerId, figures: $current, from: $period['start'], to: $period['end'], module: $module);

        return [
            'earnings' => ['current' => $current, 'previous' => $previous],
            'orderSales' => [
                'current' => $this->orderSales(sellerId: $sellerId, figures: $current, from: $period['start'], to: $period['end'], module: $module),
                'previous' => $this->orderSales(sellerId: $sellerId, figures: $previous, from: $period['previous_start'], to: $period['previous_end'], module: $module),
            ],
        ];
    }

    public function summaryCards(array $earnings, array $orderSales): array
    {
        $current = $earnings['current'];
        $previous = $earnings['previous'];
        $earningShare = $this->sharePercent(part: $current['earnings'], total: $orderSales['current']);
        $commission = $this->figureBuilder->totalCommission(figures: $current);
        $previousCommission = $this->figureBuilder->totalCommission(figures: $previous);
        $split = $current['commission_split'] ?? ['paid' => $commission, 'owed' => 0.0];
        $commissionShare = $this->sharePercent(part: $commission, total: $orderSales['current']);

        return [
            [
                'key' => self::CARD_EARNINGS,
                'label' => translate('Total earnings'),
                'tone' => 'good',
                'amount' => $current['earnings'],
                'previous' => $previous['earnings'],
                'growth' => $this->growthBadge(current: $current['earnings'], previous: $previous['earnings']),
                'bar' => min(max($earningShare, 0), 100),
                'note' => translate(':percent% of order sales', ['percent' => number_format($earningShare, 1)]),
            ],
            [
                'key' => self::CARD_ORDER_SALES,
                'label' => translate('Order sales'),
                'tone' => 'navy',
                'amount' => $orderSales['current'],
                'previous' => $orderSales['previous'],
                'growth' => $this->growthBadge(current: $orderSales['current'], previous: $orderSales['previous']),
                'bar' => $orderSales['current'] > 0 ? 100 : 0,
                'note' => $current['source'] === VendorReportFigureBuilder::SOURCE_LEDGER ? translate('Orders delivered this period: item sales after discounts, plus delivery and tax') : translate('Order totals from your settled order transactions'),
            ],
            [
                'key' => self::CARD_COMMISSION,
                'label' => translate('Admin commission'),
                'tone' => 'amber',
                'amount' => $commission,
                'previous' => $previousCommission,
                'growth' => $this->growthBadge(current: $commission, previous: $previousCommission, higherIsBetter: false),
                'bar' => min(max($commissionShare, 0), 100),
                'note' => translate(':percent% of order sales', ['percent' => number_format($commissionShare, 1)]),
                'split' => ['paid' => $split['paid'], 'owed' => $split['owed']],
            ],
        ];
    }

    public function calculation(array $figures, float $orderSales): array
    {
        $components = $figures['components'];
        $beforeTax = $figures['earnings'] - $components['tax'];
        $base = max($orderSales, 0.0);
        $line = fn (string $key, string $label, float $amount, ?string $sign, string $tone): array => [
            'key' => $key,
            'label' => $label,
            'sign' => $sign,
            'amount' => abs($amount),
            'share' => $this->sharePercent(part: abs($amount), total: $base),
            'tone' => $tone,
        ];

        $signedLine = fn (string $key, string $label, float $amount, string $sign, string $tone): array => $amount < 0
            ? $line($key, $label, $amount, $sign === self::SIGN_PLUS ? self::SIGN_MINUS : self::SIGN_PLUS, $sign === self::SIGN_PLUS ? 'bad' : 'good')
            : $line($key, $label, $amount, $sign, $tone);

        $hasAuctionMoney = ($figures['has_auction'] ?? false) && (abs($components['auction_sales']) > 0.000001 || abs($components['auction_commission']) > 0.000001);
        $auctionRows = $hasAuctionMoney ? [
            $signedLine('auction_sales', translate('Auction sales'), $components['auction_sales'], self::SIGN_PLUS, 'navy'),
            $signedLine('auction_commission', translate('Auction commission'), $components['auction_commission'], self::SIGN_MINUS, 'bad'),
        ] : [];

        return [
            'rows' => [
                $signedLine('item_sales', translate('Item sales'), $components['goods'], self::SIGN_PLUS, 'navy'),
                $signedLine('discounts', translate('Discounts you funded'), $components['discounts'], self::SIGN_MINUS, 'bad'),
                $signedLine('commission', translate('Commission'), $components['commission'], self::SIGN_MINUS, 'bad'),
                $signedLine('shipping', translate('Delivery charges earned'), $components['shipping'], self::SIGN_PLUS, 'good'),
                $signedLine('refunds', translate('Refunds'), $components['refunds'], self::SIGN_MINUS, 'bad'),
                ...$auctionRows,
            ],
            'before_tax' => $line('before_tax', translate('Earnings before tax'), $beforeTax, $beforeTax < 0 ? self::SIGN_MINUS : null, 'good'),
            'tax' => $signedLine('tax', translate('Tax collected on your sales'), $components['tax'], self::SIGN_PLUS, 'neutral'),
            'total' => $line('total', translate('My earnings'), $figures['earnings'], $figures['earnings'] < 0 ? self::SIGN_MINUS : null, 'good'),
            'is_netted' => $figures['source'] === VendorReportFigureBuilder::SOURCE_LEGACY,
            'keep_rate' => $base > 0 ? round($beforeTax / $base * 100, 1) : 0.0,
        ];
    }

    private function orderSales(int $sellerId, array $figures, CarbonInterface $from, CarbonInterface $to, ?string $module): float
    {
        $auctionSales = (float) ($figures['components']['auction_sales'] ?? 0);

        if ($figures['source'] === VendorReportFigureBuilder::SOURCE_LEDGER) {
            $components = $figures['components'];

            return $components['goods'] - $components['discounts'] + $components['shipping'] + $components['tax'] + $auctionSales;
        }

        return $this->orderTransactionAnalyticsService->getPeriodSummary(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, status: OrderTransactionService::STATUS_DISBURSE)['amount'] + $auctionSales;
    }
}
