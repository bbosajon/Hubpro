<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Enums\BusinessModule;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Http\Requests\Vendor\Analytics\ExpenseListRequest;
use App\Http\Requests\Vendor\Analytics\StockHealthRequest;
use App\Http\Requests\Vendor\Analytics\StockUpdateRequest;
use App\Http\Requests\Vendor\Analytics\TaxedOrderListRequest;
use App\Http\Requests\Vendor\Analytics\WithdrawalListRequest;
use App\Http\Resources\V6\Vendor\EarningsReportResource;
use App\Http\Resources\V6\Vendor\ExpenseReportResource;
use App\Http\Resources\V6\Vendor\ExpenseResource;
use App\Http\Resources\V6\Vendor\ExpensesResource;
use App\Http\Resources\V6\Vendor\ReportsLandingResource;
use App\Http\Resources\V6\Vendor\SalesOrdersReportResource;
use App\Http\Resources\V6\Vendor\StockHealthReportResource;
use App\Http\Resources\V6\Vendor\StoreOverviewReportResource;
use App\Http\Resources\V6\Vendor\TaxedOrderResource;
use App\Http\Resources\V6\Vendor\TaxedOrdersResource;
use App\Http\Resources\V6\Vendor\TaxReportResource;
use App\Http\Resources\V6\Vendor\WithdrawalHistoryResource;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorEarningsReportBuilder;
use App\Services\New\Analytics\Vendor\VendorExpenseReportBuilder;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use App\Services\New\Analytics\Vendor\VendorSalesReportBuilder;
use App\Services\New\Analytics\Vendor\VendorStockHealthBuilder;
use App\Services\New\Analytics\Vendor\VendorStoreOverviewBuilder;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use App\Services\New\Analytics\Vendor\VendorWithdrawalReportBuilder;
use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ReportController extends BaseApiController
{
    use AnalyticsPresentationTrait;

    private const UNUSED_FILTERS = ['search', 'sort', 'direction', 'page', 'scope', 'status', 'type', 'category'];

    private const FIRST_PAGE = 1;

    private const RECENT_WITHDRAWAL_LIMIT = 5;

    private const RECENT_TAXED_ORDER_LIMIT = 5;

    private const RECENT_EXPENSE_LIMIT = 5;

    private const PERIOD_QUERY = [
        'period' => 'nullable|string|in:today,last_7_days,last_30_days,this_month,this_year,custom_date|default:last_30_days',
        'from' => 'nullable|date_format:Y-m-d',
        'to' => 'nullable|date_format:Y-m-d',
    ];

    private const LIST_QUERY = [
        'limit' => 'nullable|integer|min:1|max:100|default:10',
        'offset' => 'nullable|integer|min:1|default:1',
    ];

    private const LIST_HINTS = [
        'limit' => 'Rows per page, 10 by default and 100 at most.',
        'offset' => 'The page number, starting at 1.',
    ];

    private const PERIOD_HINTS = [
        'period' => 'today, last_7_days, last_30_days (the default), this_month, this_year or custom_date. The previous period of the same length is used for growth.',
        'from' => 'Start date, required when period is custom_date.',
        'to' => 'End date, required when period is custom_date, on or after from.',
    ];

    private const MODULE_HINTS = [
        'business_module' => 'all (the default), retail, wholesale or auction.',
    ];

    private const FILTER_HINTS = self::PERIOD_HINTS + self::MODULE_HINTS + [
        'interval' => 'Chart buckets: hourly, daily, weekly, monthly or yearly. A value the date range does not allow falls back to the first one in period.intervals.',
    ];

    public function __construct(
        private readonly VendorReportFigureBuilder $figureBuilder,
        private readonly VendorStoreOverviewBuilder $storeOverviewBuilder,
        private readonly VendorSalesReportBuilder $salesReportBuilder,
        private readonly VendorEarningsReportBuilder $earningsReportBuilder,
        private readonly VendorWithdrawalReportBuilder $withdrawalReportBuilder,
        private readonly VendorStockHealthBuilder $stockHealthBuilder,
        private readonly VendorTaxReportBuilder $taxReportBuilder,
        private readonly VendorExpenseReportBuilder $expenseReportBuilder,
        private readonly ProductAnalyticsService $productAnalyticsService,
    ) {}

    #[ApiDoc(
        summary: 'Reports landing page of the authenticated seller',
        description: 'The Stock Health badge, which is the low and out-of-stock product count across modules, and the module list for the report filters, the same list as the vendor panel.',
        tag: 'Reports (Seller)',
        status: [401],
        guard: 'seller',
    )]
    public function getLanding(Request $request): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new ReportsLandingResource([
                'stockAttentionCount' => $this->stockHealthBuilder->attentionCount(sellerId: (int) $request->attributes->get('seller')->id),
                'modules' => $this->figureBuilder->moduleOptions(),
            ])],
        );
    }

    #[ApiDoc(
        summary: 'Store overview report of the authenticated seller',
        description: 'The same figures as Store overview in the vendor panel: KPI cards, needs attention, sales, orders and earnings trend, and top products. With business_module=auction, needs attention holds only products_in_review (auctions waiting for approval) and top products lists only sold auctions, ranked by winning bid; with all modules, sold auctions mix into top products. Each top product carries its business_module, and an auction has no thumbnail. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY,
        hints: self::FILTER_HINTS + ['ranking' => 'Top products order: sales (the default) or quantity.'],
        ignoreQuery: self::UNUSED_FILTERS,
        status: [401, 422],
        guard: 'seller',
    )]
    public function getOverview(FilterRequest $request): JsonResponse
    {
        $period = $this->reportPeriod(request: $request);
        $figures = $this->storeOverviewBuilder->build(
            sellerId: (int) $request->attributes->get('seller')->id,
            period: $period,
            module: $request->businessModule(),
            ranking: $request->ranking(),
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new StoreOverviewReportResource([
                'period' => $period,
                'figures' => $figures,
                'thumbnails' => $this->productAnalyticsService->getThumbnailUrls(productIds: array_column(array_filter($figures['topProducts'], fn (array $product): bool => $product['business_module'] !== BusinessModule::AUCTION), 'product_id')),
            ])],
        );
    }

    #[ApiDoc(
        summary: 'Sales and orders report of the authenticated seller',
        description: 'The same figures as Sales overview and Order overview in the vendor panel: KPI cards, sales trend, order status and order rates. Order status groups are completed, in_progress, pending, cancelled (canceled orders only), returned and failed (failed to deliver), the same as the admin Order overview. With business_module=auction, the trend is winning bids of sold auctions, order status is ready_to_claim, ready_to_delivery, unsold and delivered (canceled auctions are left out, as in the vendor panel), and the only rate is unsold. The trend carries previous_labels (the previous-period slot lined up with each label) and the current_label and previous_label legend of the panel chart. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY,
        hints: self::FILTER_HINTS,
        ignoreQuery: [...self::UNUSED_FILTERS, 'ranking'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getSalesOrders(FilterRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $sales = $this->salesReportBuilder->salesFigures(sellerId: $sellerId, period: $period, module: $module);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new SalesOrdersReportResource([
                'period' => $period,
                'module' => $module,
                'sales' => $sales,
                ...($module === BusinessModule::AUCTION
                    ? $this->salesReportBuilder->auctionOrderFigures(sellerId: $sellerId, period: $period)
                    : $this->orderFigures(sellerId: $sellerId, period: $period, module: $module, refunds: $sales['refunds'])),
            ])],
        );
    }

    private function orderFigures(int $sellerId, array $period, ?string $module, array $refunds): array
    {
        $orderStatus = $this->salesReportBuilder->orderStatusFigures(sellerId: $sellerId, period: $period, module: $module);

        return [
            'trend' => $this->salesReportBuilder->salesTrend(sellerId: $sellerId, period: $period, module: $module),
            'orderStatus' => $orderStatus,
            'rates' => $this->salesReportBuilder->orderRates(statusCounts: $orderStatus['currentCounts'], refunds: $refunds),
            'previousRates' => $this->salesReportBuilder->orderRates(statusCounts: $orderStatus['previousCounts'], refunds: $this->salesReportBuilder->previousRefunds(sellerId: $sellerId, period: $period, module: $module)),
        ];
    }

    #[ApiDoc(
        summary: 'Earnings report of the authenticated seller',
        description: 'The same figures as My earnings and My withdrawals in the vendor panel: withdrawable balance, KPI cards, the earnings calculation, the settlement status (settled and on hold, each with its amount and order count) and the latest withdrawal requests of the period. The module filter applies to the earnings figures only. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency. Signs come in the separate sign field.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY,
        hints: self::PERIOD_HINTS + self::MODULE_HINTS,
        ignoreQuery: [...self::UNUSED_FILTERS, 'ranking', 'interval'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getEarnings(FilterRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $period = $this->reportPeriod(request: $request);
        $module = $request->businessModule();
        ['earnings' => $earnings, 'orderSales' => $orderSales] = $this->earningsReportBuilder->periodFigures(sellerId: $sellerId, period: $period, module: $module);
        $deliveredOrderIds = $this->earningsReportBuilder->deliveredOrderIds(sellerId: $sellerId, earnings: $earnings['current'], period: $period, module: $module);
        $recentRequests = $this->withdrawalReportBuilder->requestList(sellerId: $sellerId, period: $period, searchValue: null, dataLimit: self::RECENT_WITHDRAWAL_LIMIT, page: self::FIRST_PAGE);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new EarningsReportResource([
                'period' => $period,
                'summaryCards' => $this->earningsReportBuilder->summaryCards(earnings: $earnings, orderSales: $orderSales),
                'walletCards' => $this->withdrawalReportBuilder->walletCards(figures: $this->withdrawalReportBuilder->walletFigures(sellerId: $sellerId, period: $period)),
                'calculation' => $this->earningsReportBuilder->calculation(figures: $earnings['current'], orderSales: $orderSales['current']),
                'settlement' => $this->earningsReportBuilder->settlement(sellerId: $sellerId, period: $period, module: $module, earnings: $earnings['current'], deliveredOrderIds: $deliveredOrderIds),
                'recentWithdrawals' => $this->withdrawalReportBuilder->listRows(requests: $recentRequests->items()),
            ])],
        );
    }

    #[ApiDoc(
        summary: 'Withdrawal history of the authenticated seller',
        description: 'The requests table of My withdrawals in the vendor panel, following the selected period, with a count per status. A row holds everything the details sheet shows. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY + self::LIST_QUERY,
        hints: self::PERIOD_HINTS + self::LIST_HINTS + [
            'status' => 'pending, approved or denied. Leave it out for All.',
            'search' => 'The whole request number, as 123 or WR-123.',
        ],
        ignoreQuery: ['sort', 'direction', 'page', 'scope', 'type', 'category', 'ranking', 'interval', 'business_module'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getWithdrawals(WithdrawalListRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $period = $this->reportPeriod(request: $request);
        $listArgs = $this->listArgs(request: $request);
        $requests = $this->withdrawalReportBuilder->requestList(
            sellerId: $sellerId,
            period: $period,
            searchValue: $request->validated('search'),
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
            status: $request->validated('status'),
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => new WithdrawalHistoryResource([
                    'statusCounts' => $this->withdrawalReportBuilder->statusCounts(sellerId: $sellerId, period: $period),
                    'requests' => $this->withdrawalReportBuilder->listRows(requests: $requests->items()),
                ]),
                'params' => $this->paramsFormatter([
                    'period' => $request->validated('period'),
                    'from' => $request->validated('from'),
                    'to' => $request->validated('to'),
                    'status' => $request->validated('status'),
                    'search' => $request->validated('search'),
                    'limit' => $listArgs['limit'],
                    'offset' => $listArgs['offset'],
                ]),
                'pagination' => $this->paginateFormatter($requests),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Stock health report of the authenticated seller',
        description: 'The same figures as Stock health in the vendor panel: low and out-of-stock counts and the physical products, lowest stock first. With band=low or band=out only that group is listed, fewest units first, as in the Products requiring attention list of the panel. Stock is live, so no date range applies. A row holds what the update sheet needs. To save stock, use the retail or wholesale quantity endpoint named by business_module.',
        tag: 'Reports (Seller)',
        query: self::LIST_QUERY,
        hints: self::LIST_HINTS + [
            'business_module' => 'all (the default), retail or wholesale.',
            'band' => 'low or out, each listed lowest stock first. Leave it out to list every physical product, lowest stock first. The summary counts ignore it.',
            'search' => 'Part of the product name.',
        ],
        ignoreQuery: ['period', 'from', 'to', 'interval', 'sort', 'direction', 'ranking', 'page', 'scope', 'status', 'type', 'category'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getStockHealth(StockHealthRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $module = $request->businessModule();
        $stockLimit = $this->stockHealthBuilder->stockLimit(sellerId: $sellerId, module: $module);
        $listArgs = $this->listArgs(request: $request);
        $products = $this->stockHealthBuilder->productList(
            sellerId: $sellerId,
            module: $module,
            searchValue: $request->validated('search'),
            band: $request->validated('band'),
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => new StockHealthReportResource([
                    'summary' => $this->stockHealthBuilder->summary(sellerId: $sellerId, stockLimit: $stockLimit, module: $module),
                    'products' => $this->stockHealthBuilder->listRows(products: $products->items()),
                ]),
                'params' => $this->paramsFormatter([
                    'business_module' => $request->validated('business_module'),
                    'band' => $request->validated('band'),
                    'search' => $request->validated('search'),
                    'limit' => $listArgs['limit'],
                    'offset' => $listArgs['offset'],
                ]),
                'pagination' => $this->paginateFormatter($products),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Save the stock of a retail product from the Stock Health report',
        description: 'For a product with variations, send variation as a list of type and qty: the server adds up the total, and variations left out keep their quantity, price and SKU. For a product without variations, send current_stock. Customers waiting on a restock are notified when stock returns.',
        tag: 'Reports (Seller)',
        status: [401, 404, 422],
        guard: 'seller',
    )]
    public function updateStockHealth(StockUpdateRequest $request, int $id): JsonResponse
    {
        ['reason' => $reason, 'stock' => $stock] = $this->stockHealthBuilder->updateRetailStock(
            sellerId: (int) $request->attributes->get('seller')->id,
            productId: $id,
            currentStock: $request->currentStock(),
            variantQuantities: $request->variantQuantities(),
        );

        if ($reason !== null) {
            return $this->responseFormatter(config: config('response.'.$reason));
        }

        return $this->responseFormatter(
            config: config('response.product_quantity_updated'),
            content: ['data' => $stock],
        );
    }

    #[ApiDoc(
        summary: 'Tax report of the authenticated seller',
        description: 'The same figures as Tax report in the vendor panel, based on delivered orders counted on the day the tax was charged (the admin Tax overview rule): KPI cards, tax type, top 6 categories, tax on returns and the latest taxed orders. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY,
        hints: self::PERIOD_HINTS + self::MODULE_HINTS,
        ignoreQuery: [...self::UNUSED_FILTERS, 'ranking', 'interval'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getTax(FilterRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        ['delivered' => $delivered, 'collected' => $collected] = $this->taxReportBuilder->periodFigures(sellerId: $sellerId, period: $period, module: $module);
        $recentRows = array_slice($this->taxReportBuilder->taxedRows(rows: $delivered['current'], searchValue: null), 0, self::RECENT_TAXED_ORDER_LIMIT);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new TaxReportResource([
                'period' => $period,
                'summaryCards' => $this->taxReportBuilder->summaryCards(collected: $collected, delivered: $delivered),
                'taxType' => $this->taxReportBuilder->taxType(totals: $this->taxReportBuilder->taxTypeTotals(sellerId: $sellerId, period: $period, module: $module, rows: $delivered['current'], collected: $collected)),
                'categoryTax' => $this->taxReportBuilder->categoryTax(sellerId: $sellerId, period: $period, module: $module, delivered: $delivered, collected: $collected),
                'returns' => $this->taxReportBuilder->returns(sellerId: $sellerId, period: $period, module: $module),
                'recentOrders' => $this->taxReportBuilder->orderRows(rows: $recentRows),
            ])],
        );
    }

    #[ApiDoc(
        summary: 'Taxed orders of the authenticated seller',
        description: 'The taxed orders table of Tax report in the vendor panel, latest first, with a tax type filter from the app design. A mixed order appears under All only.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY + self::LIST_QUERY,
        hints: self::PERIOD_HINTS + self::MODULE_HINTS + self::LIST_HINTS + [
            'tax_type' => 'added_at_checkout or included_in_price. Leave it out for All.',
            'search' => 'Part of the order number.',
        ],
        ignoreQuery: ['sort', 'direction', 'page', 'scope', 'status', 'type', 'category', 'ranking', 'interval'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getTaxedOrders(TaxedOrderListRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $period = $this->reportPeriod(request: $request);
        $listArgs = $this->listArgs(request: $request);
        $delivered = $this->taxReportBuilder->periodFigures(sellerId: $sellerId, period: $period, module: $request->businessModule())['delivered'];
        ['typeCounts' => $typeCounts, 'orders' => $orders] = $this->taxReportBuilder->taxedOrderList(
            rows: $delivered['current'],
            searchValue: $request->validated('search'),
            taxType: $request->validated('tax_type'),
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => new TaxedOrdersResource(['typeCounts' => $typeCounts, 'orders' => $orders->items()]),
                'params' => $this->paramsFormatter([
                    'period' => $request->validated('period'),
                    'from' => $request->validated('from'),
                    'to' => $request->validated('to'),
                    'business_module' => $request->validated('business_module'),
                    'tax_type' => $request->validated('tax_type'),
                    'search' => $request->validated('search'),
                    'limit' => $listArgs['limit'],
                    'offset' => $listArgs['offset'],
                ]),
                'pagination' => $this->paginateFormatter($orders),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Tax details of one delivered order of the authenticated seller',
        description: 'The taxed order row plus its tax by category. Any tax the items do not explain, such as tax on delivery, comes as an Other tax line, so the lines always add up to the total. Answers 404 when the order is not this seller\'s, is not delivered or has no tax.',
        tag: 'Reports (Seller)',
        status: [401, 404],
        guard: 'seller',
    )]
    public function getTaxedOrderDetails(Request $request, int $orderId): JsonResponse
    {
        $order = $this->taxReportBuilder->taxedOrderDetails(sellerId: (int) $request->attributes->get('seller')->id, orderId: $orderId);

        if ($order === null) {
            return $this->responseFormatter(config: config('response.order_not_found'));
        }

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new TaxedOrderResource($order)],
        );
    }

    #[ApiDoc(
        summary: 'Expense report of the authenticated seller',
        description: 'The Discount you funded figure of My promotions in the vendor panel: the total, its three categories, the top 5 coupons by orders and the latest expenses. Money is the plain stored amount, as in the other v6 APIs: the app adds the currency and the minus sign.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY,
        hints: self::PERIOD_HINTS + self::MODULE_HINTS,
        ignoreQuery: [...self::UNUSED_FILTERS, 'ranking', 'interval'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getExpenses(FilterRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $totals = $this->expenseReportBuilder->totalFigures(sellerId: $sellerId, period: $period, module: $module);
        $expenseOrders = $this->expenseReportBuilder->expenseOrders(sellerId: $sellerId, period: $period, module: $module);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new ExpenseReportResource([
                'period' => $period,
                'totals' => $totals,
                'categories' => $this->expenseReportBuilder->categories(expenseOrders: $expenseOrders, funded: $totals['current']),
                'topCoupons' => $this->expenseReportBuilder->topCoupons(sellerId: $sellerId, period: $period, module: $module),
                'recent' => $this->expenseReportBuilder->expenseRows(expenseOrders: array_slice($expenseOrders, 0, self::RECENT_EXPENSE_LIMIT)),
            ])],
        );
    }

    #[ApiDoc(
        summary: 'Per-order expenses of the authenticated seller',
        description: 'Every order with a discount the seller funded, latest first, using the same rules as Discount you funded, so the rows add up to the total. An order can have more than one type. type_counts ignores type and search.',
        tag: 'Reports (Seller)',
        query: self::PERIOD_QUERY + self::LIST_QUERY,
        hints: self::PERIOD_HINTS + self::MODULE_HINTS + self::LIST_HINTS + [
            'type' => 'coupon, extra or free_delivery. Leave it out for All.',
            'search' => 'Part of the order number.',
        ],
        ignoreQuery: ['sort', 'direction', 'page', 'scope', 'status', 'category', 'ranking', 'interval'],
        status: [401, 422],
        guard: 'seller',
    )]
    public function getExpenseList(ExpenseListRequest $request): JsonResponse
    {
        $sellerId = (int) $request->attributes->get('seller')->id;
        $period = $this->reportPeriod(request: $request);
        $listArgs = $this->listArgs(request: $request);
        ['typeCounts' => $typeCounts, 'expenses' => $expenses] = $this->expenseReportBuilder->expenseList(
            expenseOrders: $this->expenseReportBuilder->expenseOrders(sellerId: $sellerId, period: $period, module: $request->businessModule()),
            searchValue: $request->validated('search'),
            type: $request->validated('type'),
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => new ExpensesResource(['typeCounts' => $typeCounts, 'expenses' => $expenses->items()]),
                'params' => $this->paramsFormatter([
                    'period' => $request->validated('period'),
                    'from' => $request->validated('from'),
                    'to' => $request->validated('to'),
                    'business_module' => $request->validated('business_module'),
                    'type' => $request->validated('type'),
                    'search' => $request->validated('search'),
                    'limit' => $listArgs['limit'],
                    'offset' => $listArgs['offset'],
                ]),
                'pagination' => $this->paginateFormatter($expenses),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Expense details of one order of the authenticated seller',
        description: 'The expense row plus the order amount and its breakdown across the four categories. Works for any period. Answers 404 when the order is not this seller\'s, is canceled, failed or returned, or has no funded discount.',
        tag: 'Reports (Seller)',
        status: [401, 404],
        guard: 'seller',
    )]
    public function getExpenseDetails(Request $request, int $orderId): JsonResponse
    {
        $expense = $this->expenseReportBuilder->expenseDetails(sellerId: (int) $request->attributes->get('seller')->id, orderId: $orderId);

        if ($expense === null) {
            return $this->responseFormatter(config: config('response.order_not_found'));
        }

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new ExpenseResource($expense)],
        );
    }
}
