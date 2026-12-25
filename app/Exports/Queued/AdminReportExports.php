<?php

namespace App\Exports\Queued;

use App\Enums\BusinessModule;
use App\Exports\AdminEarningReportExport;
use App\Exports\AllProductReportExport;
use App\Exports\ExpenseTransactionReportExport;
use App\Exports\InhouseProductSaleReportExport;
use App\Exports\OrderReportExport;
use App\Exports\OrderTransactionReportExport;
use App\Exports\RefundTransactionReportExport;
use App\Exports\StockProductReportExport;
use App\Exports\VendorEarningReportExport;
use App\Exports\VendorReportExport;
use App\Exports\WishlistProductReportExport;
use App\Http\Requests\Admin\Report\RefundTransaction\FilterRequest as RefundFilterRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\CategoryService;
use App\Services\New\CustomerService;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\InhouseSaleReportService;
use App\Services\New\OrderReportService;
use App\Services\New\OrderTransactionReportService;
use App\Services\New\ProductReportService;
use App\Services\New\ProductStockReportService;
use App\Services\New\ProductWishlistReportService;
use App\Services\New\RefundRequestService;
use App\Services\New\ShopService;
use App\Services\New\TaxReportService;
use App\Services\New\VendorSaleReportService;
use App\Services\New\VendorService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\TaxModule\app\Exports\AdminTaxReportDetailsExport;
use Modules\TaxModule\app\Exports\AdminTaxReportExport;
use Modules\TaxModule\app\Exports\VendorTaxExport;
use Modules\TaxModule\app\Exports\VendorWiseTaxExport;
use Modules\TaxModule\app\Services\New\TaxService;
use RuntimeException;

class AdminReportExports
{
    public const ADMIN_EARNING = 'admin-report-admin-earning';

    public const VENDOR_SALE = 'admin-report-vendor-sale';

    public const VENDOR_EARNING = 'admin-report-vendor-earning';

    public const INHOUSE_SALE = 'admin-report-inhouse-sale';

    public const ORDER = 'admin-report-order';

    public const ORDER_TRANSACTION = 'admin-report-order-transaction';

    public const EXPENSE_TRANSACTION = 'admin-report-expense-transaction';

    public const REFUND_TRANSACTION = 'admin-report-refund-transaction';

    public const PRODUCT = 'admin-report-product';

    public const PRODUCT_STOCK = 'admin-report-product-stock';

    public const PRODUCT_WISHLIST = 'admin-report-product-wishlist';

    public const ADMIN_TAX = 'admin-report-admin-tax';

    public const ADMIN_TAX_DETAILS = 'admin-report-admin-tax-details';

    public const VENDOR_TAX = 'admin-report-vendor-tax';

    public const VENDOR_TAX_DETAILS = 'admin-report-vendor-tax-details';

    public const TAX_DETAILS_FILE_SUFFIX = ' TaxExport';

    private const OPTION_ALL = 'all';

    private const REFUND_LIST_RELATIONS = ['order.seller.shop', 'orderDetails.product'];

    private const VENDOR_TAX_LIST_RELATIONS = ['shop', 'orderTaxes'];

    private const VENDOR_TAX_DETAILS_RELATIONS = ['order', 'orderTaxes'];

    private const SHOP_RELATIONS = ['seller'];

    private const TAX_SOURCE_UNAVAILABLE = 'The tax source is not available for this report';

    private const TAX_SHOP_UNAVAILABLE = 'The shop is not available for this report';

    private const EXPORT_AUTH_TYPE = 'admin';

    private const COUNT_PROBE_LIMIT = 1;

    /** @return array<string, array{title: string, module: string, file_name: string|callable(array): string, count: callable(array): int, build: callable(array): object, threshold?: int}> */
    public function reports(): array
    {
        return [
            self::ADMIN_EARNING => $this->definition(
                fileName: 'admin-earning-report',
                title: translate('Admin earning report'),
                count: fn (array $parameters): int => count($this->adminEarningRows(parameters: $parameters)),
                build: fn (array $parameters): AdminEarningReportExport => new AdminEarningReportExport([
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'inhouseEarn' => $this->adminEarningRows(parameters: $parameters),
                ]),
            ),
            self::VENDOR_SALE => $this->definition(
                fileName: 'vendor-report',
                title: translate('Vendor report'),
                count: fn (array $parameters): int => $this->vendorSaleList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): VendorReportExport => new VendorReportExport([
                    'search' => $parameters['search'],
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'shopName' => $this->vendorShopName(sellerId: $parameters['sellerId']),
                    'vendorSaleRows' => $this->vendorSaleList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::VENDOR_EARNING => $this->definition(
                fileName: 'vendor-earning-report',
                title: translate('Vendor earning report'),
                count: fn (array $parameters): int => count($this->vendorEarningRows(parameters: $parameters)),
                build: fn (array $parameters): VendorEarningReportExport => new VendorEarningReportExport([
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'vendorEarnTable' => $this->vendorEarningRows(parameters: $parameters),
                ]),
            ),
            self::INHOUSE_SALE => $this->definition(
                fileName: 'inhouse-product-sale-report',
                title: translate('In-house product sale report'),
                count: fn (array $parameters): int => $this->inhouseSaleList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): InhouseProductSaleReportExport => new InhouseProductSaleReportExport([
                    'categoryName' => $this->categoryName(categoryId: $parameters['categoryId']),
                    'products' => $this->inhouseSaleList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::ORDER => $this->definition(
                fileName: 'Order-Report-List',
                title: translate('Order report'),
                count: fn (array $parameters): int => $this->orderList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): OrderReportExport => new OrderReportExport([
                    'orders' => $this->orderList(parameters: $parameters, dataLimit: 'all'),
                    'search' => $parameters['search'],
                    'vendor' => $this->vendorOption(
                        sellerId: $parameters['sellerId'],
                        inHouseId: OrderReportService::SELLER_IN_HOUSE,
                        allValue: OrderReportService::SELLER_ALL,
                    ),
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                ]),
            ),
            self::ORDER_TRANSACTION => $this->definition(
                fileName: 'Order-Transaction-Report-List',
                title: translate('Order transaction report'),
                count: fn (array $parameters): int => $this->orderTransactionList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): OrderTransactionReportExport => $this->orderTransactionExport(parameters: $parameters),
            ),
            self::EXPENSE_TRANSACTION => $this->definition(
                fileName: 'Expense-Transaction-Report-List',
                title: translate('Expense transaction report list'),
                count: fn (array $parameters): int => $this->expenseTransactionList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): ExpenseTransactionReportExport => new ExpenseTransactionReportExport([
                    'search' => $parameters['search'],
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'transactions' => $this->expenseTransactionList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::REFUND_TRANSACTION => $this->definition(
                fileName: 'Refund-Transaction-Report-List',
                title: translate('Refund transaction report list'),
                count: fn (array $parameters): int => $this->refundTransactionList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT, relations: [])->total(),
                build: fn (array $parameters): RefundTransactionReportExport => new RefundTransactionReportExport([
                    'searchValue' => $parameters['searchValue'],
                    'paymentMethod' => $parameters['paymentMethod'],
                    'transactions' => $this->refundTransactionList(parameters: $parameters, dataLimit: 'all', relations: self::REFUND_LIST_RELATIONS),
                ]),
            ),
            self::PRODUCT => $this->definition(
                fileName: 'Product-Report-List',
                title: translate('Product report'),
                count: fn (array $parameters): int => $this->productSaleList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): AllProductReportExport => new AllProductReportExport([
                    'search' => $parameters['search'],
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'storeName' => $this->storeName(sellerId: $parameters['sellerId'], inHouseId: ProductReportService::SELLER_IN_HOUSE),
                    'products' => $this->productSaleList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::PRODUCT_STOCK => $this->definition(
                fileName: 'Product-stock-report',
                title: translate('Product stock report'),
                count: fn (array $parameters): int => $this->productStockList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): StockProductReportExport => new StockProductReportExport([
                    'search' => $parameters['search'],
                    'sort' => $parameters['sort'],
                    'storeName' => $this->storeName(sellerId: $parameters['sellerId'], inHouseId: ProductStockReportService::SELLER_IN_HOUSE),
                    'categoryName' => $this->categoryName(categoryId: $parameters['categoryId']),
                    'products' => $this->productStockList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::PRODUCT_WISHLIST => $this->definition(
                fileName: 'Product-wishlisted-report',
                title: translate('Product wishlist report'),
                count: fn (array $parameters): int => $this->productWishlistList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): WishlistProductReportExport => new WishlistProductReportExport([
                    'search' => $parameters['search'],
                    'sort' => $parameters['sort'],
                    'storeName' => $this->storeName(sellerId: $parameters['sellerId'], inHouseId: ProductWishlistReportService::SELLER_IN_HOUSE),
                    'products' => $this->productWishlistList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::ADMIN_TAX => $this->definition(
                fileName: 'AdminTaxExport',
                title: translate('Admin tax report'),
                count: fn (array $parameters): int => count($this->adminTaxSummary(parameters: $parameters)),
                build: function (array $parameters): AdminTaxReportExport {
                    $reportList = $this->adminTaxSummary(parameters: $parameters);

                    return new AdminTaxReportExport([
                        'taxData' => $reportList,
                        'search' => $parameters['search'],
                        'from' => $parameters['from'],
                        'to' => $parameters['to'],
                        'total_tax_amount' => collect($reportList)->sum('total_tax_amount'),
                        'total_amount' => collect($reportList)->sum('amount'),
                    ]);
                },
            ),
            self::ADMIN_TAX_DETAILS => $this->definition(
                fileName: fn (array $parameters): string => isset($parameters['source']) ? $parameters['source'].self::TAX_DETAILS_FILE_SUFFIX : '',
                title: translate('Admin tax details'),
                count: fn (array $parameters): int => $this->adminTaxTransactions(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): AdminTaxReportDetailsExport => new AdminTaxReportDetailsExport([
                    ...$this->adminTaxDetailsSummary(parameters: $parameters),
                    'transactions' => $this->adminTaxTransactions(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::VENDOR_TAX => $this->definition(
                fileName: 'VendorWiseTaxExport',
                title: translate('Vendor tax report'),
                count: fn (array $parameters): int => $this->vendorTaxSummary(parameters: $parameters)['total_orders'],
                build: fn (array $parameters): VendorWiseTaxExport => $this->vendorTaxExport(parameters: $parameters),
            ),
            self::VENDOR_TAX_DETAILS => $this->definition(
                fileName: fn (array $parameters): string => isset($parameters['shopName']) ? $parameters['shopName'].self::TAX_DETAILS_FILE_SUFFIX : '',
                title: translate('Vendor tax details'),
                count: fn (array $parameters): int => $this->vendorTaxOrders(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): VendorTaxExport => new VendorTaxExport([
                    ...$this->vendorTaxDetailsSummary(parameters: $parameters),
                    'orderTransactions' => $this->vendorTaxOrders(parameters: $parameters, dataLimit: 'all', relations: self::VENDOR_TAX_DETAILS_RELATIONS),
                ]),
            ),
        ];
    }

    private function definition(string|callable $fileName, string $title, callable $count, callable $build): array
    {
        return [
            'title' => $title,
            'file_name' => $fileName,
            'module' => BusinessModule::RETAIL,
            'count' => $count,
            'build' => $build,
        ];
    }

    private function adminEarningRows(array $parameters): array
    {
        return app(EarningReportService::class)->getAdminEarningReport(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            asOf: $parameters['asOf'] ?? null,
        )['rows'];
    }

    private function vendorEarningRows(array $parameters): array
    {
        return app(EarningReportService::class)->getVendorEarningList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            asOf: $parameters['asOf'] ?? null,
        )['rows'];
    }

    private function vendorSaleList(array $parameters, int|string $dataLimit): mixed
    {
        return app(VendorSaleReportService::class)->getVendorSaleList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            sellerId: $parameters['sellerId'],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            asOf: $parameters['asOf'] ?? null,
        );
    }

    private function inhouseSaleList(array $parameters, int|string $dataLimit): mixed
    {
        return app(InhouseSaleReportService::class)->getList(
            dataLimit: $dataLimit,
            filters: [InhouseSaleReportService::FILTER_CATEGORY_ID => $parameters['categoryId']],
        );
    }

    private function orderList(array $parameters, int|string $dataLimit): mixed
    {
        return app(OrderReportService::class)->getOrderList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            sellerId: $parameters['sellerId'],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            asOf: $parameters['asOf'] ?? null,
        );
    }

    private function orderTransactionList(array $parameters, int|string $dataLimit): mixed
    {
        return app(OrderTransactionReportService::class)->getTransactionList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            filters: $parameters['filters'],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            asOf: $parameters['asOf'] ?? null,
        );
    }

    private function orderTransactionExport(array $parameters): OrderTransactionReportExport
    {
        $filters = $parameters['filters'];
        $customerId = $filters[OrderTransactionReportService::FILTER_CUSTOMER_ID] ?? null;

        return new OrderTransactionReportExport([
            'data-from' => self::EXPORT_AUTH_TYPE,
            'search' => $parameters['search'],
            'status' => $filters[OrderTransactionReportService::FILTER_STATUS] ?? null,
            'from' => $parameters['from'],
            'to' => $parameters['to'],
            'dateType' => $parameters['dateType'],
            'vendor' => $this->vendorOption(
                sellerId: $filters[OrderTransactionReportService::FILTER_SELLER_ID] ?? null,
                inHouseId: OrderTransactionReportService::SELLER_IN_HOUSE,
                allValue: self::OPTION_ALL,
            ),
            'customer' => $customerId === null
                ? self::OPTION_ALL
                : (app(CustomerService::class)->find(id: $customerId) ?? self::OPTION_ALL),
            'transactions' => $this->orderTransactionList(parameters: $parameters, dataLimit: 'all')
                ->values()
                ->keyBy(fn (array $row, int $index): int => $index + 1),
        ]);
    }

    private function expenseTransactionList(array $parameters, int|string $dataLimit): mixed
    {
        return app(ExpenseTransactionReportService::class)->getExpenseTransactionList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            asOf: $parameters['asOf'] ?? null,
        );
    }

    private function refundTransactionList(array $parameters, int|string $dataLimit, array $relations): mixed
    {
        $paymentMethod = $parameters['paymentMethod'] === RefundFilterRequest::PAYMENT_METHOD_ALL ? null : $parameters['paymentMethod'];

        return app(RefundRequestService::class)->getList(
            searchValue: $parameters['searchValue'],
            dataLimit: $dataLimit,
            relations: $relations,
            filters: array_filter([
                'status' => RefundRequestService::STATUS_REFUNDED,
                'payment_method' => $paymentMethod,
            ]),
            sortBy: RefundRequestService::SORT_NEWEST_ID,
        );
    }

    private function productSaleList(array $parameters, int|string $dataLimit): mixed
    {
        return app(ProductReportService::class)->getProductSaleList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            sellerId: $parameters['sellerId'],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            asOf: $parameters['asOf'] ?? null,
        );
    }

    private function productStockList(array $parameters, int|string $dataLimit): mixed
    {
        return app(ProductStockReportService::class)->getProductStockList(
            stockLimit: (int) app(BusinessSettingService::class)->getValueByType(type: 'stock_limit', default: 0),
            sellerId: $parameters['sellerId'],
            categoryId: $parameters['categoryId'],
            searchValue: $parameters['search'],
            sortBy: $parameters['sort'],
            dataLimit: $dataLimit,
        );
    }

    private function productWishlistList(array $parameters, int|string $dataLimit): mixed
    {
        return app(ProductWishlistReportService::class)->getProductWishlistList(
            sellerId: $parameters['sellerId'],
            searchValue: $parameters['search'],
            sortBy: $parameters['sort'],
            dataLimit: $dataLimit,
        );
    }

    private function adminTaxSummary(array $parameters): array
    {
        return app(TaxReportService::class)->getAdminTaxReport(
            canGenerateReport: $parameters['canGenerateReport'],
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            taxes: $this->retailTaxes(parameters: $parameters),
            calculateTaxOn: $parameters['calculateTaxOn'],
            taxRateIds: $parameters['taxRateIds'],
            orderCommissionTaxIds: $parameters['orderCommissionTaxIds'],
            deliveryChargeTaxIds: $parameters['deliveryChargeTaxIds'],
            searchValue: $parameters['search'],
        );
    }

    private function adminTaxDetailsSummary(array $parameters): array
    {
        $details = app(TaxReportService::class)->getAdminTaxSourceDetails(
            source: $parameters['source'],
            canGenerateReport: $parameters['canGenerateReport'],
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            taxes: $this->retailTaxes(parameters: $parameters),
            calculateTaxOn: $parameters['calculateTaxOn'],
            taxRateIds: $parameters['taxRateIds'],
            orderCommissionTaxIds: $parameters['orderCommissionTaxIds'],
            deliveryChargeTaxIds: $parameters['deliveryChargeTaxIds'],
            searchValue: $parameters['search'],
        );

        if ($details === null) {
            throw new RuntimeException(self::TAX_SOURCE_UNAVAILABLE);
        }

        return $details;
    }

    private function vendorTaxDetailsSummary(array $parameters): array
    {
        $shop = app(ShopService::class)->find(id: $parameters['shopId'], relations: self::SHOP_RELATIONS);

        if ($shop === null) {
            throw new RuntimeException(self::TAX_SHOP_UNAVAILABLE);
        }

        return app(TaxReportService::class)->getVendorTaxDetails(
            shop: $shop,
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            searchValue: $parameters['search'],
        );
    }

    private function retailTaxes(array $parameters): EloquentCollection
    {
        return app(TaxService::class)->getList(
            dataLimit: 'all',
            filters: app(TaxReportService::class)->getTaxFilters(
                taxRateIds: $parameters['taxRateIds'],
                orderCommissionTaxIds: $parameters['orderCommissionTaxIds'],
                deliveryChargeTaxIds: $parameters['deliveryChargeTaxIds'],
            ),
            sortBy: TaxService::SORT_OLDEST_ID,
        );
    }

    private function adminTaxTransactions(array $parameters, int|string $dataLimit): mixed
    {
        return app(TaxReportService::class)->getAdminTaxSourceTransactions(
            source: $parameters['source'],
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
        );
    }

    private function vendorTaxSummary(array $parameters): array
    {
        return app(TaxReportService::class)->getVendorTaxSummary(
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            shopId: $parameters['shopId'],
            searchValue: $parameters['search'],
        );
    }

    private function vendorTaxExport(array $parameters): VendorWiseTaxExport
    {
        $summary = $this->vendorTaxSummary(parameters: $parameters);
        $orderTransactions = app(TaxReportService::class)->getVendorTaxShopTransactions(
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            shopId: $parameters['shopId'],
            searchValue: $parameters['search'],
            relations: self::VENDOR_TAX_LIST_RELATIONS,
        );

        return new VendorWiseTaxExport([
            'startDate' => Carbon::parse($parameters['from']),
            'endDate' => Carbon::parse($parameters['to']),
            'shops' => $this->approvedShopsWithInHouse(),
            'shopTaxList' => $orderTransactions->groupBy('shop_id'),
            'totalTax' => $summary['total_tax'],
            'totalOrders' => $summary['total_orders'],
            'totalOrderAmount' => $summary['total_order_amount'],
            'orderTransactions' => $orderTransactions,
            'auth_type' => self::EXPORT_AUTH_TYPE,
        ]);
    }

    private function vendorTaxOrders(array $parameters, int|string $dataLimit, array $relations = []): mixed
    {
        return app(TaxReportService::class)->getVendorTaxOrderList(
            shopId: $parameters['shopId'],
            from: Carbon::parse($parameters['from']),
            to: Carbon::parse($parameters['to']),
            searchValue: $parameters['search'],
            relations: $relations,
            dataLimit: $dataLimit,
        );
    }

    private function approvedShopsWithInHouse(): Collection
    {
        return app(ShopService::class)->getList(
            dataLimit: 'all',
            filters: [ShopService::FILTER_SELLER_APPROVED => true],
            sortBy: ShopService::SORT_OLDEST,
        )->prepend(getInHouseShopConfig());
    }

    private function vendorShopName(?int $sellerId): ?string
    {
        return $sellerId === null ? null : app(VendorService::class)->find(id: $sellerId, relations: ['shop'])?->shop?->name;
    }

    private function categoryName(?int $categoryId): ?string
    {
        return $categoryId === null ? null : app(CategoryService::class)->find(id: $categoryId, relations: [])?->name;
    }

    private function storeName(int|string|null $sellerId, string $inHouseId): ?string
    {
        return match (true) {
            $sellerId === null => null,
            $sellerId === $inHouseId => translate('In-house'),
            default => $this->vendorShopName(sellerId: $sellerId),
        };
    }

    private function vendorOption(int|string|null $sellerId, string $inHouseId, string $allValue): mixed
    {
        return match (true) {
            $sellerId === null => $allValue,
            $sellerId === $inHouseId => $inHouseId,
            default => app(VendorService::class)->find(id: $sellerId, relations: ['shop']) ?? $allValue,
        };
    }
}
