<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderTransactionAnalyticsService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderTransactionService;
use App\Services\New\VendorWalletService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;

class VendorReportFigureBuilder
{
    use AnalyticsPresentationTrait;

    public const SOURCE_LEDGER = 'ledger';

    public const SOURCE_LEGACY = 'legacy';

    public const STATUS_BUCKET_DELIVERED = OrderAnalyticsService::STATUS_BUCKET_COMPLETED;

    public const STATUS_BUCKET_IN_PROGRESS = OrderAnalyticsService::STATUS_BUCKET_IN_PROGRESS;

    public const STATUS_BUCKET_PENDING = OrderAnalyticsService::STATUS_BUCKET_PENDING;

    public const STATUS_BUCKET_CANCELED = OrderAnalyticsService::STATUS_BUCKET_CANCELED;

    public const STATUS_BUCKET_RETURNED = OrderAnalyticsService::STATUS_BUCKET_RETURNED;

    public const STATUS_BUCKET_FAILED = OrderAnalyticsService::STATUS_BUCKET_FAILED;

    private const SOLD_AUCTION_SORT_AMOUNT = 'amount';

    private const NON_EARNING_EVENTS = [LedgerEvent::VENDOR_COMMISSION_DUE_PAID, LedgerEvent::AUCTION_COMMISSION_PAID];

    private const EARNING_CREDIT_TAGS = [LedgerTag::GOODS, LedgerTag::SHIPPING, LedgerTag::TAX];

    private const EARNING_DEDUCTION_TAGS = [LedgerTag::COMMISSION, LedgerTag::COUPON, LedgerTag::OWNER_DISCOUNT, LedgerTag::FREE_DELIVERY, LedgerTag::FREE_DELIVERY_COUPON, LedgerTag::REFERRAL, LedgerTag::REFUND];

    public function __construct(
        private readonly LedgerReportService $ledgerReportService,
        private readonly OrderTransactionAnalyticsService $orderTransactionAnalyticsService,
        private readonly VendorWalletService $vendorWalletService,
    ) {}

    public function moduleOptions(): array
    {
        $options = [['key' => AnalyticsPeriod::ALL_MODULES, 'label' => translate('All modules')]];

        foreach (array_intersect_key($this->moduleLabels(), array_flip(businessModuleManager()->availableKeysInVendorPanel())) as $key => $label) {
            $options[] = ['key' => $key, 'label' => $label];
        }

        return $options;
    }

    public function topProductsWithSoldAuctions(array $products, array $period, int $sellerId, string $sortKey, int $limit): array
    {
        $rows = array_merge(array_values($products), $this->soldAuctionProducts(period: $period, sellerId: $sellerId, limit: $limit));
        usort($rows, fn (array $first, array $second): int => $second[$sortKey] <=> $first[$sortKey]);

        return array_slice($rows, 0, $limit);
    }

    public function isAuctionAvailable(): bool
    {
        return in_array(BusinessModule::AUCTION, businessModuleManager()->availableKeysInVendorPanel(), true);
    }

    private function soldAuctionProducts(array $period, int $sellerId, int $limit): array
    {
        if (! $this->isAuctionAvailable()) {
            return [];
        }

        $soldList = $this->requestAuctionOrderFigures(period: $period, sellerId: $sellerId, needsSoldList: true, sortBy: self::SOLD_AUCTION_SORT_AMOUNT, direction: AnalyticsPeriod::SORT_DESC, dataLimit: $limit)->soldList;

        return array_map(fn (array $auction): array => [
            'product_id' => $auction['id'],
            'name' => $auction['name'],
            'category_id' => $auction['category_id'],
            'business_module' => BusinessModule::AUCTION,
            'quantity' => 1,
            'sales' => $auction['amount'],
        ], $soldList?->items() ?? []);
    }

    public function moduleFigures(int $sellerId, array $period, ?string $module, bool $needsCampaigns = false, bool $needsTax = false): AnalyticsModuleFiguresRequestedEvent
    {
        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: false,
            needsTax: $needsTax,
            needsCampaigns: $needsCampaigns,
            sellerId: $sellerId,
        );
        event($event);

        return $event;
    }

    public function auctionFigures(AnalyticsModuleFiguresRequestedEvent $event): ?array
    {
        return $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_AUCTION] ?? null;
    }

    public function statusBuckets(array $statusCounts): array
    {
        $labels = [
            self::STATUS_BUCKET_DELIVERED => translate('Delivered'),
            self::STATUS_BUCKET_IN_PROGRESS => translate('In Progress'),
            self::STATUS_BUCKET_PENDING => translate('Pending'),
            self::STATUS_BUCKET_CANCELED => translate('Canceled'),
            self::STATUS_BUCKET_RETURNED => translate('Returned'),
            self::STATUS_BUCKET_FAILED => translate('Failed to deliver'),
        ];
        $total = array_sum($statusCounts);
        $buckets = [];

        foreach (OrderAnalyticsService::STATUS_BUCKETS as $key => $statuses) {
            $count = array_sum(array_map(fn (string $status): int => (int) ($statusCounts[$status] ?? 0), $statuses));
            $buckets[$key] = [
                'key' => $key,
                'label' => $labels[$key],
                'count' => $count,
                'value' => $this->compactNumber(value: $count),
                'share' => $this->sharePercent(part: $count, total: $total),
                'of_total' => translate(':percent% of :total', ['percent' => number_format($this->sharePercent(part: $count, total: $total), 1), 'total' => $this->compactNumber(value: $total)]),
            ];
        }

        return ['total' => $total, 'buckets' => $buckets];
    }

    public function earningFigures(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        $lines = $this->ledgerReportService->getPartyLinesByTag(accountCode: LedgerAccount::PAYABLE_TO_VENDORS, partyType: LedgerAccount::PARTY_SELLER, partyId: $sellerId, from: $from, to: $to, businessModule: $module, excludedEvents: self::NON_EARNING_EVENTS);

        if ($lines !== []) {
            $credit = fn (string $tag): float => ($lines[$tag]['credit'] ?? 0) - ($lines[$tag]['debit'] ?? 0);
            $debit = fn (string $tag): float => ($lines[$tag]['debit'] ?? 0) - ($lines[$tag]['credit'] ?? 0);
            $components = [
                'goods' => $credit(LedgerTag::GOODS),
                'shipping' => $credit(LedgerTag::SHIPPING),
                'tax' => $credit(LedgerTag::TAX),
                'commission' => $debit(LedgerTag::COMMISSION),
                'discounts' => $debit(LedgerTag::COUPON) + $debit(LedgerTag::OWNER_DISCOUNT) + $debit(LedgerTag::FREE_DELIVERY) + $debit(LedgerTag::FREE_DELIVERY_COUPON) + $debit(LedgerTag::REFERRAL),
                'refunds' => $debit(LedgerTag::REFUND),
                'coupon' => $debit(LedgerTag::COUPON),
                'owner_discount' => $debit(LedgerTag::OWNER_DISCOUNT),
                'free_delivery' => $debit(LedgerTag::FREE_DELIVERY) + $debit(LedgerTag::FREE_DELIVERY_COUPON),
                'referral' => $debit(LedgerTag::REFERRAL),
            ];

            return [
                'source' => self::SOURCE_LEDGER,
                'earnings' => array_sum(array_map($credit, self::EARNING_CREDIT_TAGS)) - array_sum(array_map($debit, self::EARNING_DEDUCTION_TAGS)),
                'components' => $components,
            ];
        }

        $summary = $this->orderTransactionAnalyticsService->getPeriodSummary(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, status: OrderTransactionService::STATUS_DISBURSE);

        return [
            'source' => self::SOURCE_LEGACY,
            'earnings' => $summary['components']['seller_amount'],
            'components' => [
                'goods' => $summary['components']['seller_amount'] + $summary['components']['admin_commission'] - $summary['components']['tax'],
                'shipping' => 0.0,
                'tax' => $summary['components']['tax'],
                'commission' => $summary['components']['admin_commission'],
                'discounts' => 0.0,
                'refunds' => 0.0,
                'coupon' => 0.0,
                'owner_discount' => 0.0,
                'free_delivery' => 0.0,
                'referral' => 0.0,
            ],
        ];
    }

    public function coversAuctionEarnings(?string $module): bool
    {
        return $this->isAuctionAvailable() && ($module === null || $module === BusinessModule::AUCTION);
    }

    public function withAuctionEarnings(array $figures, ?array $auction): array
    {
        $sales = (float) ($auction['sales'] ?? 0);
        $commission = (float) ($auction['commission'] ?? 0);

        return [
            ...$figures,
            'earnings' => $figures['earnings'] + $sales - $commission,
            'order_earnings' => $figures['earnings'],
            'has_auction' => $auction !== null,
            'auction_orders' => (int) ($auction['orders'] ?? 0),
            'components' => [...$figures['components'], 'auction_sales' => $sales, 'auction_commission' => $commission],
        ];
    }

    public function totalCommission(array $figures): float
    {
        return $figures['components']['commission'] + ($figures['components']['auction_commission'] ?? 0.0);
    }

    public function commissionSplit(int $sellerId, array $figures, CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        $total = $this->totalCommission(figures: $figures);
        $owed = 0.0;

        if ($figures['source'] === self::SOURCE_LEDGER) {
            $keptCashCommission = $this->ledgerReportService->getPartyTagDebitOnCashHeldOrders(
                accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
                partyType: LedgerAccount::PARTY_SELLER,
                partyId: $sellerId,
                tag: LedgerTag::COMMISSION,
                cashAccountCode: LedgerAccount::CASH_HELD_BY_VENDORS,
                from: $from,
                to: $to,
                businessModule: $module,
            );
            $commissionDue = (float) ($this->vendorWalletService->findBy(params: ['seller_id' => $sellerId])?->commission_due ?? 0);
            $owed = min(max($keptCashCommission, 0.0), max($commissionDue, 0.0), max($total, 0.0));
        }

        return ['total' => $total, 'paid' => $total - $owed, 'owed' => $owed];
    }

    public function earningTrend(int $sellerId, CarbonInterface $from, CarbonInterface $to, string $interval, ?string $module): array
    {
        return $this->ledgerReportService->getPartyNetTrend(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $sellerId,
            from: $from,
            to: $to,
            interval: $interval,
            excludedTags: [LedgerTag::PAYOUT, LedgerTag::OPENING],
            businessModule: $module,
            excludedEvents: [LedgerEvent::VENDOR_COMMISSION_DUE_PAID],
        );
    }
}
