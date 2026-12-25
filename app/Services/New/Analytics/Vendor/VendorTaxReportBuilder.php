<?php

namespace App\Services\New\Analytics\Vendor;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderTaxAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\ShopService;
use App\Services\New\TaxReportService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;

class VendorTaxReportBuilder
{
    use AnalyticsPresentationTrait;

    public const TYPE_ADDED_AT_CHECKOUT = 'added_at_checkout';

    public const TYPE_INCLUDED_IN_PRICE = 'included_in_price';

    public const TYPE_MIXED = 'mixed';

    public const TYPE_OTHER = 'other';

    public const TYPE_AUCTION = 'auction';

    public const LIST_TAX_TYPES = [self::TYPE_ADDED_AT_CHECKOUT, self::TYPE_INCLUDED_IN_PRICE];

    public const ORDER_SORT_ID = 'id';

    public const ORDER_SORT_DATE = 'date';

    public const ORDER_SORT_MODULE = 'module';

    public const ORDER_SORT_ORDER_AMOUNT = 'order_amount';

    public const ORDER_SORT_TAXABLE_AMOUNT = 'taxable_amount';

    public const ORDER_SORT_TAX = 'tax';

    public const ORDER_SORT_TAX_TYPE = 'tax_type';

    public const ORDER_SORT_COLUMNS = [
        self::ORDER_SORT_ID,
        self::ORDER_SORT_DATE,
        self::ORDER_SORT_MODULE,
        self::ORDER_SORT_ORDER_AMOUNT,
        self::ORDER_SORT_TAXABLE_AMOUNT,
        self::ORDER_SORT_TAX,
        self::ORDER_SORT_TAX_TYPE,
    ];

    private const TOP_CATEGORY_LIMIT = 6;

    private const SIGN_MINUS = '-';

    private const MIN_REMAINDER = 0.01;

    private const TAXED_ORDER_MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    private const ORDER_ID_CHUNK = 5000;

    private const DELIVERY_REVERSAL_EVENTS = [LedgerEvent::ORDER_RETURNED, LedgerEvent::ORDER_CANCELLED_AFTER_DELIVERY];

    private const TYPE_BY_TAX_MODEL = [
        OrderDetailAnalyticsService::TAX_MODEL_EXCLUDE => self::TYPE_ADDED_AT_CHECKOUT,
        OrderDetailAnalyticsService::TAX_MODEL_INCLUDE => self::TYPE_INCLUDED_IN_PRICE,
    ];

    public function __construct(
        private readonly VendorReportFigureBuilder $figureBuilder,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderTaxAnalyticsService $orderTaxAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly CategoryAnalyticsService $categoryAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly TaxReportService $taxReportService,
        private readonly ShopService $shopService,
        private readonly LedgerReportService $ledgerReportService,
    ) {}

    public function settledTax(int $sellerId, AnalyticsModuleFiguresRequestedEvent $event, array $period, ?string $module): array
    {
        $shop = $this->shopService->findBy(params: ['seller_id' => $sellerId]);
        $wholesale = $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE]['settled_tax'] ?? ['current' => [], 'previous' => []];
        $includesRetail = $shop !== null && ($module === null || $module === BusinessModule::RETAIL);
        $hasPrevious = isset($period['previous_start']);
        $retail = match (true) {
            ! $includesRetail => ['current' => [], 'previous' => []],
            $hasPrevious => $this->retailSettledRowsForPeriods(sellerId: $sellerId, shopId: (int) $shop->id, period: $period),
            default => ['current' => $this->retailSettledRows(from: $period['start'], to: $period['end'], sellerId: $sellerId, shopId: (int) $shop->id), 'previous' => []],
        };

        return [
            'current' => [...$retail['current'], ...$wholesale['current']],
            'previous' => $hasPrevious ? [...$retail['previous'], ...$wholesale['previous']] : [],
        ];
    }

    public function periodFigures(int $sellerId, array $period, ?string $module): array
    {
        $event = $this->figureBuilder->moduleFigures(sellerId: $sellerId, period: $period, module: $module, needsTax: true);
        $auction = $this->figureBuilder->auctionFigures(event: $event);
        $delivered = $this->deliveredTax(sellerId: $sellerId, period: $period, module: $module);

        return [
            'delivered' => $delivered,
            'collected' => [
                'current' => $this->moduleTotals(rows: $delivered['current'], auctionTax: $auction['current']['tax'] ?? null, auctionTaxedOrders: $auction['current']['taxed_orders'] ?? 0, auctionOrders: $auction['current']['orders'] ?? 0),
                'previous' => $this->moduleTotals(rows: $delivered['previous'], auctionTax: $auction['previous']['tax'] ?? null, auctionTaxedOrders: $auction['previous']['taxed_orders'] ?? 0, auctionOrders: $auction['previous']['orders'] ?? 0),
            ],
        ];
    }

    public function deliveredTax(int $sellerId, array $period, ?string $module): array
    {
        $modules = $this->deliveredTaxModules(module: $module);

        if ($modules === []) {
            return [AnalyticsPeriod::WINDOW_CURRENT => [], AnalyticsPeriod::WINDOW_PREVIOUS => []];
        }

        $deliveredDates = $this->ledgerReportService->getPartySourceDates(
            accountCode: LedgerAccount::PAYABLE_TO_VENDORS,
            partyType: LedgerAccount::PARTY_SELLER,
            partyId: $sellerId,
            from: $period['previous_start'],
            to: Carbon::now()->max($period['end']),
            event: LedgerEvent::ORDER_DELIVERED,
            businessModule: $module,
            exceptReversedBy: self::DELIVERY_REVERSAL_EVENTS,
        );
        $chargedTax = $this->orderTaxAnalyticsService->getCollectedTaxByOrderForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], sellerId: $sellerId, businessModule: $module);
        $taxByOrder = array_replace(
            $chargedTax[AnalyticsPeriod::WINDOW_CURRENT],
            $chargedTax[AnalyticsPeriod::WINDOW_PREVIOUS],
            ...array_map(fn (array $orderIds): array => $this->orderTaxAnalyticsService->getCollectedTaxByOrderIds(orderIds: $orderIds, sellerId: $sellerId), array_chunk(array_keys($deliveredDates), self::ORDER_ID_CHUNK)),
        );
        $orders = $this->orderAnalyticsService->getVendorDeliveredOrdersForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], sellerId: $sellerId, businessModules: $modules);
        $missingIds = array_values(array_diff(array_unique([...array_keys($taxByOrder), ...array_keys($deliveredDates)]), array_keys($orders)));

        if ($missingIds !== []) {
            $orders = array_replace($orders, ...array_map(fn (array $orderIds): array => $this->orderAnalyticsService->getVendorDeliveredOrdersByIds(sellerId: $sellerId, orderIds: $orderIds), array_chunk($missingIds, self::ORDER_ID_CHUNK)));
        }

        return [
            AnalyticsPeriod::WINDOW_CURRENT => $this->deliveredRows(orders: $orders, taxByOrder: $taxByOrder, deliveredDates: $deliveredDates, from: $period['start'], to: $period['end'], modules: $modules),
            AnalyticsPeriod::WINDOW_PREVIOUS => $this->deliveredRows(orders: $orders, taxByOrder: $taxByOrder, deliveredDates: $deliveredDates, from: $period['previous_start'], to: $period['previous_end'], modules: $modules),
        ];
    }

    public function salesSplit(array $rows): array
    {
        $taxed = array_filter($rows, fn (array $row): bool => $row['tax'] > 0);

        return [
            'sales' => array_sum(array_column($rows, 'order_amount')),
            'taxable_sales' => array_sum(array_column($taxed, 'order_amount')),
            'orders' => count($rows),
            'taxed_orders' => count($taxed),
        ];
    }

    public function summaryCards(array $collected, array $delivered): array
    {
        $sales = ['current' => $this->salesSplit(rows: $delivered['current']), 'previous' => $this->salesSplit(rows: $delivered['previous'])];
        $taxable = ['current' => $sales['current']['taxable_sales'] ?? 0.0, 'previous' => $sales['previous']['taxable_sales'] ?? 0.0];
        $untaxed = [
            'current' => ($sales['current']['sales'] ?? 0.0) - $taxable['current'],
            'previous' => ($sales['previous']['sales'] ?? 0.0) - $taxable['previous'],
        ];
        $auctionTaxedOrders = ['current' => $collected['current']['auction_taxed_orders'] ?? 0, 'previous' => $collected['previous']['auction_taxed_orders'] ?? 0];
        $taxedOrders = ['current' => $sales['current']['taxed_orders'] + $auctionTaxedOrders['current'], 'previous' => $sales['previous']['taxed_orders'] + $auctionTaxedOrders['previous']];
        $deliveredOrders = $sales['current']['orders'] + ($collected['current']['auction_orders'] ?? 0);
        $deliveredSales = $sales['current']['sales'];

        return [
            [
                'key' => 'tax_collected',
                'label' => translate('Tax collected'),
                'value' => $collected['current']['total'],
                'is_money' => true,
                'previous' => $collected['previous']['total'],
                'tone' => 'good',
                'growth' => $this->growthBadge(current: $collected['current']['total'], previous: $collected['previous']['total']),
                'note' => (isSingularCount(number_format($taxedOrders['current'])) ? translate('On :count order with tax', ['count' => number_format($taxedOrders['current'])]) : translate('On :count orders with tax', ['count' => number_format($taxedOrders['current'])])),
            ],
            [
                'key' => 'taxable_sales',
                'label' => translate('Taxable sales'),
                'value' => $taxable['current'],
                'is_money' => true,
                'previous' => $taxable['previous'],
                'tone' => 'neutral',
                'growth' => $this->growthBadge(current: $taxable['current'], previous: $taxable['previous']),
                'note' => translate(':percent% of your delivered sales', ['percent' => $this->sharePercent(part: $taxable['current'], total: $deliveredSales)]),
            ],
            [
                'key' => 'non_taxed_sales',
                'label' => translate('Non-taxed sales'),
                'value' => $untaxed['current'],
                'is_money' => true,
                'previous' => $untaxed['previous'],
                'tone' => 'neutral',
                'growth' => $this->growthBadge(current: $untaxed['current'], previous: $untaxed['previous']),
                'note' => translate(':percent% of your delivered sales, sold without tax', ['percent' => $this->sharePercent(part: $untaxed['current'], total: $deliveredSales)]),
            ],
            [
                'key' => 'orders_with_tax',
                'label' => translate('Orders with tax'),
                'value' => $taxedOrders['current'],
                'is_money' => false,
                'previous' => $taxedOrders['previous'],
                'tone' => 'neutral',
                'growth' => $this->growthBadge(current: $taxedOrders['current'], previous: $taxedOrders['previous']),
                'note' => translate(':percent% of your delivered orders', ['percent' => $this->sharePercent(part: $taxedOrders['current'], total: $deliveredOrders)]),
            ],
        ];
    }

    public function taxedOrderIds(array $rows): array
    {
        return array_values(array_unique(array_column(array_filter($rows, fn (array $row): bool => $row['tax'] > 0), 'order_id')));
    }

    public function taxTypeTotals(int $sellerId, array $period, ?string $module, array $rows, array $collected = []): array
    {
        $totals = $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId, orderIds: $this->taxedOrderIds(rows: $rows))[OrderDetailAnalyticsService::TAX_GROUP_TOTAL] ?? ['tax' => 0.0, 'added_tax' => 0.0, 'included_tax' => 0.0];

        return [...$totals, 'other_tax' => $this->otherTax(rows: $rows, lineTax: $totals['tax']), 'auction_tax' => $this->auctionTax(collected: $collected['current'] ?? []), 'has_auction_tax' => $this->isAuctionCovered(collected: $collected['current'] ?? [])];
    }

    public function taxType(array $totals): array
    {
        $otherTax = $totals['other_tax'] ?? 0.0;
        $auctionTax = $totals['auction_tax'] ?? 0.0;
        $total = $totals['tax'] + $otherTax + $auctionTax;
        $rows = [
            ['key' => self::TYPE_ADDED_AT_CHECKOUT, 'label' => translate('Added at checkout'), 'tone' => 'retail', 'amount' => $totals['added_tax'], 'share' => $this->sharePercent(part: $totals['added_tax'], total: $total)],
            ['key' => self::TYPE_INCLUDED_IN_PRICE, 'label' => translate('Included in price'), 'tone' => 'violet', 'amount' => $totals['included_tax'], 'share' => $this->sharePercent(part: $totals['included_tax'], total: $total)],
        ];

        if ($otherTax > 0) {
            $rows[] = ['key' => self::TYPE_OTHER, 'label' => translate('Other tax'), 'tone' => 'neutral', 'amount' => $otherTax, 'share' => $this->sharePercent(part: $otherTax, total: $total)];
        }

        if ($auctionTax > 0 || ($totals['has_auction_tax'] ?? false)) {
            $rows[] = ['key' => self::TYPE_AUCTION, 'label' => translate('Auction claim tax'), 'tone' => 'neutral', 'amount' => $auctionTax, 'share' => $this->sharePercent(part: $auctionTax, total: $total)];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    public function categoryTax(int $sellerId, array $period, ?string $module, array $delivered, array $collected = []): array
    {
        $currentOrderIds = $this->taxedOrderIds(rows: $delivered['current']);
        $current = $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(from: $period['start'], to: $period['end'], groupBy: OrderDetailAnalyticsService::TAX_GROUP_CATEGORY, businessModule: $module, sellerId: $sellerId, orderIds: $currentOrderIds);
        $previous = $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(from: $period['previous_start'], to: $period['previous_end'], groupBy: OrderDetailAnalyticsService::TAX_GROUP_CATEGORY, businessModule: $module, sellerId: $sellerId, orderIds: $this->taxedOrderIds(rows: $delivered['previous']));
        $total = array_sum(array_column($current, 'tax'));
        uasort($current, fn (array $first, array $second): int => $second['tax'] <=> $first['tax']);
        $top = array_slice($current, 0, self::TOP_CATEGORY_LIMIT, true);
        $names = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_map('intval', array_keys($top))));
        $rates = $this->chargedRatesByCategory(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module, orderIds: $currentOrderIds);
        $rows = [];

        $otherTax = $this->otherTax(rows: $delivered['current'], lineTax: $total);
        $auctionTax = $this->auctionTax(collected: $collected['current'] ?? []);
        $total += $otherTax + $auctionTax;

        foreach ($top as $categoryId => $figures) {
            $rows[] = [
                'category_id' => (int) $categoryId,
                'name' => $names[(int) $categoryId] ?? translate('Uncategorized'),
                'rate' => $figures['tax'] > 0 ? $this->rateLabel(rates: $rates[(string) $categoryId] ?? []) : translate('Exempt'),
                'amount' => $figures['tax'],
                'share' => $this->sharePercent(part: $figures['tax'], total: $total),
                'growth' => $this->growthBadge(current: $figures['tax'], previous: $previous[$categoryId]['tax'] ?? 0.0),
            ];
        }

        if ($otherTax > 0) {
            $previousOtherTax = $this->otherTax(rows: $delivered['previous'], lineTax: array_sum(array_column($previous, 'tax')));
            $rows[] = [
                'category_id' => 0,
                'name' => translate('Other tax'),
                'rate' => null,
                'amount' => $otherTax,
                'share' => $this->sharePercent(part: $otherTax, total: $total),
                'growth' => $this->growthBadge(current: $otherTax, previous: $previousOtherTax),
            ];
        }

        if ($auctionTax > 0 || $this->isAuctionCovered(collected: $collected['current'] ?? [])) {
            $rows[] = [
                'category_id' => 0,
                'name' => translate('Auction claim tax'),
                'rate' => null,
                'amount' => $auctionTax,
                'share' => $this->sharePercent(part: $auctionTax, total: $total),
                'growth' => $this->growthBadge(current: $auctionTax, previous: $this->auctionTax(collected: $collected['previous'] ?? [])),
            ];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    public function setupTypeTax(int $sellerId, array $period, ?string $module, array $delivered, array $collected = []): array
    {
        $current = $this->itemTaxBySetupType(sellerId: $sellerId, from: $period['start'], to: $period['end'], module: $module, rows: $delivered['current']);
        $previous = $this->itemTaxBySetupType(sellerId: $sellerId, from: $period['previous_start'], to: $period['previous_end'], module: $module, rows: $delivered['previous']);
        $labels = $this->setupTypeLabels();
        $lineTax = array_sum(array_intersect_key($current, $labels));
        $previousLineTax = array_sum(array_intersect_key($previous, $labels));
        $outside = [
            self::TYPE_OTHER => [translate('Other tax'), $this->otherTax(rows: $delivered['current'], lineTax: $lineTax), $this->otherTax(rows: $delivered['previous'], lineTax: $previousLineTax)],
            self::TYPE_AUCTION => [translate('Auction claim tax'), $this->auctionTax(collected: $collected['current'] ?? []), $this->auctionTax(collected: $collected['previous'] ?? [])],
        ];
        $total = $lineTax;
        $previousTotal = $previousLineTax;
        $rows = [];

        foreach ($labels as $setupType => $label) {
            $rows[] = ['key' => $setupType, 'label' => $label, 'amount' => $current[$setupType] ?? 0.0];
        }

        foreach ($outside as $key => [$label, $amount, $previousAmount]) {
            $total += $amount;
            $previousTotal += $previousAmount;

            if ($amount > 0 || ($key === self::TYPE_AUCTION && $this->isAuctionCovered(collected: $collected['current'] ?? []))) {
                $rows[] = ['key' => $key, 'label' => $label, 'amount' => $amount];
            }
        }

        return [
            'total' => $total,
            'growth' => $this->growthBadge(current: $total, previous: $previousTotal),
            'rows' => $rows,
        ];
    }

    public function topTaxedItems(int $sellerId, array $period, ?string $module, array $delivered, int $limit): array
    {
        $products = $this->orderDetailAnalyticsService->getTopTaxedProducts(from: $period['start'], to: $period['end'], limit: $limit, businessModule: $module, sellerId: $sellerId, orderIds: $this->taxedOrderIds(rows: $delivered['current']));
        $productIds = array_column($products, 'product_id');
        $thumbnails = $this->productAnalyticsService->getThumbnailsByIds(productIds: $productIds);
        $catalog = $this->productAnalyticsService->getCatalogAttributes(productIds: $productIds);

        return array_map(fn (array $product): array => [
            'name' => $this->productDisplayName(catalog: $catalog, productId: $product['product_id'], savedName: $product['name']),
            'amount' => $product['tax'],
            'image' => $thumbnails[$product['product_id']] ?? null,
        ], $products);
    }

    public function topTaxedCategories(array $rows, int $limit): array
    {
        $taxed = array_slice(array_values(array_filter($rows, fn (array $row): bool => $row['amount'] > 0)), 0, $limit);
        $icons = $this->categoryAnalyticsService->getIconsByIds(ids: array_filter(array_column($taxed, 'category_id')));

        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'amount' => $row['amount'],
            'image' => $icons[$row['category_id']] ?? null,
        ], $taxed);
    }

    public function returns(int $sellerId, array $period, ?string $module): array
    {
        [AnalyticsPeriod::WINDOW_CURRENT => $current, AnalyticsPeriod::WINDOW_PREVIOUS => $previous] = $this->orderDetailAnalyticsService->getAcceptedRefundLineTaxForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], businessModule: $module, sellerId: $sellerId);

        return [
            'tax' => $current['tax'],
            'orders' => $current['orders'],
            'products' => $current['products'],
            'growth' => $this->growthBadge(current: $current['tax'], previous: $previous['tax'], higherIsBetter: false),
            'module' => $this->exportModuleLabel(module: $module),
        ];
    }

    public function taxedRows(array $rows, ?string $searchValue): array
    {
        $taxed = array_values(array_filter($rows, fn (array $row): bool => $row['tax'] > 0 && ($searchValue === null || $searchValue === '' || str_contains((string) $row['order_id'], $searchValue))));
        usort($taxed, fn (array $first, array $second): int => strcmp($second['counted_at'], $first['counted_at']));

        return $taxed;
    }

    public function sortTaxedRows(array $rows, ?string $sortBy, string $direction): array
    {
        $sortBy = in_array($sortBy, self::ORDER_SORT_COLUMNS, true) ? $sortBy : self::ORDER_SORT_DATE;
        $needsBasis = in_array($sortBy, [self::ORDER_SORT_TAXABLE_AMOUNT, self::ORDER_SORT_TAX_TYPE], true);
        $basis = $needsBasis ? $this->orderTaxBasis(orderIds: array_map(fn (array $row): int => (int) $row['order_id'], $rows)) : [];
        $sortValue = fn (array $row): string|int|float => match ($sortBy) {
            self::ORDER_SORT_ID => (int) $row['order_id'],
            self::ORDER_SORT_MODULE => $row['business_module'],
            self::ORDER_SORT_ORDER_AMOUNT => (float) $row['order_amount'],
            self::ORDER_SORT_TAXABLE_AMOUNT => (float) ($basis[(int) $row['order_id']]['taxable_amount'] ?? 0.0),
            self::ORDER_SORT_TAX => (float) $row['tax'],
            self::ORDER_SORT_TAX_TYPE => ($basis[(int) $row['order_id']]['setup_type'] ?? '').'|'.$this->taxTypeOf(models: $basis[(int) $row['order_id']]['tax_models'] ?? []),
            default => $row['counted_at'],
        };
        $sign = $direction === AnalyticsPeriod::SORT_ASC ? 1 : -1;
        usort($rows, fn (array $first, array $second): int => $sign * ($sortValue($first) <=> $sortValue($second)));

        return $rows;
    }

    public function orderRows(array $rows): array
    {
        $basis = $this->orderTaxBasis(orderIds: array_map(fn (array $row): int => (int) $row['order_id'], $rows));

        return array_map(fn (array $row): array => $this->orderRow(row: $row, basis: $basis), $rows);
    }

    public function taxedOrderList(array $rows, ?string $searchValue, ?string $taxType, int $dataLimit, int $page): array
    {
        $allTaxed = $this->taxedRows(rows: $rows, searchValue: null);
        $basis = $this->orderTaxBasis(orderIds: array_map(fn (array $row): int => (int) $row['order_id'], $allTaxed));
        $typeOf = fn (array $row): ?string => $this->taxTypeOf(models: $basis[(int) $row['order_id']]['tax_models'] ?? []);
        $types = array_map($typeOf, $allTaxed);
        $listed = array_values(array_filter(
            $this->taxedRows(rows: $rows, searchValue: $searchValue),
            fn (array $row): bool => $taxType === null || $typeOf($row) === $taxType,
        ));

        return [
            'typeCounts' => [
                'all' => count($allTaxed),
                self::TYPE_ADDED_AT_CHECKOUT => count(array_keys($types, self::TYPE_ADDED_AT_CHECKOUT, true)),
                self::TYPE_INCLUDED_IN_PRICE => count(array_keys($types, self::TYPE_INCLUDED_IN_PRICE, true)),
            ],
            'orders' => new Paginator(
                items: array_map(fn (array $row): array => $this->orderRow(row: $row, basis: $basis), array_slice($listed, ($page - 1) * $dataLimit, $dataLimit)),
                total: count($listed),
                perPage: $dataLimit,
                currentPage: $page,
            ),
        ];
    }

    public function taxedOrderDetails(int $sellerId, int $orderId): ?array
    {
        $order = $this->orderAnalyticsService->getVendorDeliveredOrdersByIds(sellerId: $sellerId, orderIds: [$orderId])[$orderId] ?? null;
        $tax = $order === null ? null : ($this->orderTaxAnalyticsService->getCollectedTaxByOrderIds(orderIds: [$orderId], sellerId: $sellerId)[$orderId] ?? null);

        if ($tax === null || $tax['tax'] <= 0 || ! in_array($order['business_module'], self::TAXED_ORDER_MODULES, true)) {
            return null;
        }

        $row = $this->orderRows(rows: [$this->deliveredRow(orderId: $orderId, order: $order, tax: $tax['tax'], countedAt: $tax['charged_at'])])[0];

        return [
            ...$row,
            'breakdown' => $this->taxLines(sellerId: $sellerId, orderId: $orderId, orderTax: $row['tax']),
            'breakdown_total' => ['label' => translate('Total tax'), 'amount' => $row['tax']],
        ];
    }

    private function deliveredTaxModules(?string $module): array
    {
        $permitted = array_keys(businessModuleManager()->permittedBusinessModules());

        return array_values(array_filter(self::TAXED_ORDER_MODULES, fn (string $taxedModule): bool => in_array($taxedModule, $permitted, true) && ($module === null || $module === $taxedModule)));
    }

    private function deliveredRows(array $orders, array $taxByOrder, array $deliveredDates, CarbonInterface $from, CarbonInterface $to, array $modules): array
    {
        $rows = [];

        foreach ($orders as $orderId => $order) {
            $tax = $taxByOrder[$orderId] ?? null;
            $countedAt = $deliveredDates[$orderId] ?? $tax['charged_at'] ?? $order['created_at'];

            if (! in_array($order['business_module'], $modules, true) || ! Carbon::parse($countedAt)->between($from, $to)) {
                continue;
            }

            $rows[] = $this->deliveredRow(orderId: $orderId, order: $order, tax: $tax['tax'] ?? 0.0, countedAt: $countedAt);
        }

        return $rows;
    }

    private function deliveredRow(int $orderId, array $order, float $tax, string $countedAt): array
    {
        return [
            'order_id' => $orderId,
            'business_module' => $order['business_module'],
            'counted_at' => $countedAt,
            'order_amount' => $order['order_amount'],
            'tax' => $tax,
            'is_pos' => $order['is_pos'],
        ];
    }

    private function retailSettledRowsForPeriods(int $sellerId, int $shopId, array $period): array
    {
        $transactionRows = $this->taxReportService->getVendorSettledTaxRowsForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], shopId: $shopId, sellerId: $sellerId);
        $posOrders = $this->orderAnalyticsService->getVendorPosOrdersForPeriods(from: $period['start'], to: $period['end'], previousFrom: $period['previous_start'], previousTo: $period['previous_end'], sellerId: $sellerId);
        $rowsOf = fn (string $window): array => [
            ...$transactionRows[$window],
            ...$posOrders[$window]->map(fn (Model $order): array => $this->posSettledRow(order: $order)),
        ];

        return [
            AnalyticsPeriod::WINDOW_CURRENT => $rowsOf(AnalyticsPeriod::WINDOW_CURRENT),
            AnalyticsPeriod::WINDOW_PREVIOUS => $rowsOf(AnalyticsPeriod::WINDOW_PREVIOUS),
        ];
    }

    private function retailSettledRows(CarbonInterface $from, CarbonInterface $to, int $sellerId, int $shopId): array
    {
        return [
            ...$this->taxReportService->getVendorTaxShopTransactions(from: $from, to: $to, shopId: $shopId)
                ->map(fn (Model $transaction): array => $this->settledRow(transaction: $transaction, module: BusinessModule::RETAIL)),
            ...$this->orderAnalyticsService->getVendorPosOrders(from: $from, to: $to, sellerId: $sellerId)
                ->map(fn (Model $order): array => $this->posSettledRow(order: $order)),
        ];
    }

    private function settledRow(Model $transaction, string $module): array
    {
        return [
            'order_id' => (int) $transaction->order_id,
            'business_module' => $module,
            'settled_at' => (string) $transaction->updated_at,
            'order_amount' => (float) $transaction->order_amount,
            'tax' => (float) $transaction->tax,
        ];
    }

    private function posSettledRow(Model $order): array
    {
        return [
            'order_id' => (int) $order->id,
            'business_module' => BusinessModule::RETAIL,
            'settled_at' => (string) $order->created_at,
            'order_amount' => (float) $order->order_amount,
            'tax' => (float) $order->total_tax_amount,
            'is_pos' => true,
        ];
    }

    public function hasPosSales(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['is_pos'] ?? false) {
                return true;
            }
        }

        return false;
    }

    private function auctionTax(array $collected): float
    {
        return round((float) ($collected['modules'][BusinessModule::AUCTION] ?? 0.0), 2);
    }

    private function isAuctionCovered(array $collected): bool
    {
        return array_key_exists(BusinessModule::AUCTION, $collected['modules'] ?? []);
    }

    private function otherTax(array $rows, float $lineTax): float
    {
        $remainder = round(array_sum(array_column($rows, 'tax')) - $lineTax, 2);

        return $remainder >= self::MIN_REMAINDER ? $remainder : 0.0;
    }

    private function moduleTotals(array $rows, ?float $auctionTax, int $auctionTaxedOrders, int $auctionOrders): array
    {
        $byModule = [];

        foreach ($rows as $row) {
            $byModule[$row['business_module']] = ($byModule[$row['business_module']] ?? 0.0) + $row['tax'];
        }

        if ($auctionTax !== null) {
            $byModule[BusinessModule::AUCTION] = ($byModule[BusinessModule::AUCTION] ?? 0.0) + $auctionTax;
        }

        return ['modules' => $byModule, 'total' => array_sum($byModule), 'auction_taxed_orders' => $auctionTax !== null ? $auctionTaxedOrders : 0, 'auction_orders' => $auctionTax !== null ? $auctionOrders : 0];
    }

    private function orderRow(array $row, array $basis): array
    {
        $orderId = (int) $row['order_id'];
        $countedAt = Carbon::parse($row['counted_at']);
        $taxType = $this->taxTypeOf(models: $basis[$orderId]['tax_models'] ?? []);

        return [
            'order_id' => $orderId,
            'business_module' => $row['business_module'],
            'module_label' => $this->moduleLabels()[$row['business_module']] ?? $row['business_module'],
            'settled_at' => $countedAt->toIso8601String(),
            'date' => $countedAt->format('d M Y'),
            'month' => $countedAt->format('F Y'),
            'order_amount' => (float) $row['order_amount'],
            'taxable_amount' => $basis[$orderId]['taxable_amount'] ?? 0.0,
            'tax' => (float) $row['tax'],
            'tax_type' => $taxType,
            'tax_type_label' => $this->taxTypeLabels()[$taxType] ?? '—',
            'tax_basis' => $basis[$orderId]['setup_type'] ?? null,
            'tax_basis_label' => $this->setupTypeLabels()[$basis[$orderId]['setup_type'] ?? ''] ?? null,
        ];
    }

    private function orderTaxBasis(array $orderIds): array
    {
        $basis = $this->orderDetailAnalyticsService->getTaxBasisByOrder(orderIds: $orderIds);
        $taxedDeliveryCharges = $this->orderTaxAnalyticsService->getTaxedDeliveryChargeByOrder(orderIds: $orderIds);
        $setupTypes = $this->orderTaxAnalyticsService->getSetupTypeByOrderIds(orderIds: $orderIds);

        foreach ($orderIds as $orderId) {
            $basis[$orderId]['taxable_amount'] = ($basis[$orderId]['taxable_amount'] ?? 0.0) + ($taxedDeliveryCharges[$orderId] ?? 0.0);
            $basis[$orderId]['setup_type'] = $setupTypes[$orderId] ?? null;
        }

        return $basis;
    }

    private function taxTypeOf(array $models): ?string
    {
        $models = array_values(array_unique($models));

        if (count($models) > 1) {
            return self::TYPE_MIXED;
        }

        return self::TYPE_BY_TAX_MODEL[$models[0] ?? ''] ?? null;
    }

    private function taxTypeLabels(): array
    {
        return [
            self::TYPE_ADDED_AT_CHECKOUT => translate('Added at checkout'),
            self::TYPE_INCLUDED_IN_PRICE => translate('Included in price'),
            self::TYPE_MIXED => translate('Mixed'),
        ];
    }

    private function setupTypeLabels(): array
    {
        return [
            OrderTaxAnalyticsService::SETUP_TYPE_PRODUCT_WISE => translate('Item wise tax'),
            OrderTaxAnalyticsService::SETUP_TYPE_CATEGORY_WISE => translate('Category wise tax'),
            OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE => translate('Order wise tax'),
        ];
    }

    private function itemTaxBySetupType(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module, array $rows): array
    {
        $taxedOrderIds = $this->taxedOrderIds(rows: $rows);
        $setupTypes = $this->orderTaxAnalyticsService->getSetupTypeByOrder(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, orderIds: $taxedOrderIds);
        $basis = $this->orderDetailAnalyticsService->getTaxBasisByOrder(orderIds: array_keys($setupTypes));
        $totals = [];

        foreach ($setupTypes as $orderId => $setupType) {
            $totals[$setupType] = ($totals[$setupType] ?? 0.0) + ($basis[$orderId]['tax'] ?? 0.0);
        }

        $lineTax = $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, orderIds: $taxedOrderIds)[OrderDetailAnalyticsService::TAX_GROUP_TOTAL]['tax'] ?? 0.0;
        $legacyOrderTax = round($lineTax - array_sum($totals), 2);

        if ($legacyOrderTax >= self::MIN_REMAINDER) {
            $totals[OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE] = ($totals[OrderTaxAnalyticsService::SETUP_TYPE_ORDER_WISE] ?? 0.0) + $legacyOrderTax;
        }

        return $totals;
    }

    private function taxLines(int $sellerId, int $orderId, float $orderTax): array
    {
        $today = Carbon::today();
        $categories = array_filter(
            $this->orderDetailAnalyticsService->getTaxableSalesBreakdown(from: $today, to: $today, groupBy: OrderDetailAnalyticsService::TAX_GROUP_CATEGORY, sellerId: $sellerId, orderIds: [$orderId]),
            fn (array $figures): bool => $figures['tax'] > 0,
        );
        uasort($categories, fn (array $first, array $second): int => $second['tax'] <=> $first['tax']);
        $names = $this->categoryAnalyticsService->getNamesByIds(ids: array_filter(array_map('intval', array_keys($categories))));
        $rates = $this->chargedRatesByCategory(sellerId: $sellerId, from: $today, to: $today, module: null, orderIds: [$orderId]);
        $lines = [];

        foreach ($categories as $categoryId => $figures) {
            $lines[] = [
                'name' => $names[(int) $categoryId] ?? translate('Uncategorized'),
                'rate' => $this->rateLabel(rates: $rates[(string) $categoryId] ?? []),
                'sign' => null,
                'amount' => $figures['tax'],
            ];
        }

        $remainder = $orderTax - array_sum(array_column($categories, 'tax'));

        if (abs($remainder) >= self::MIN_REMAINDER) {
            $lines[] = ['name' => translate('Other tax'), 'rate' => null, 'sign' => $remainder < 0 ? self::SIGN_MINUS : null, 'amount' => abs($remainder)];
        }

        return $lines;
    }

    private function chargedRatesByCategory(int $sellerId, CarbonInterface $from, CarbonInterface $to, ?string $module, array $orderIds): array
    {
        $ratesByOrder = $this->orderTaxAnalyticsService->getChargedRatesByOrder(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, orderIds: $orderIds);
        $rates = [];

        foreach ($this->orderDetailAnalyticsService->getTaxedOrderIdsByCategory(from: $from, to: $to, businessModule: $module, sellerId: $sellerId, orderIds: $orderIds) as $categoryId => $categoryOrderIds) {
            $categoryRates = [];
            foreach ($categoryOrderIds as $orderId) {
                array_push($categoryRates, ...($ratesByOrder[$orderId] ?? []));
            }
            $categoryRates = array_values(array_unique($categoryRates));
            sort($categoryRates);
            $rates[(string) $categoryId] = $categoryRates;
        }

        return $rates;
    }

    private function rateLabel(array $rates): ?string
    {
        if ($rates === []) {
            return null;
        }

        return implode(', ', array_map(fn (float $rate): string => rtrim(rtrim(number_format($rate, 2), '0'), '.').'%', $rates));
    }
}
