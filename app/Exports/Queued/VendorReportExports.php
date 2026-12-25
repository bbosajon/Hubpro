<?php

namespace App\Exports\Queued;

use App\Enums\BusinessModule;
use App\Exports\AllProductReportExport;
use App\Exports\ExpenseTransactionReportExport;
use App\Exports\OrderReportExport;
use App\Exports\OrderTransactionReportExport;
use App\Exports\StockProductReportExport;
use App\Services\New\CategoryService;
use App\Services\New\CustomerService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\OrderReportService;
use App\Services\New\OrderTransactionReportService;
use App\Services\New\ProductReportService;
use App\Services\New\ProductStockReportService;
use App\Services\New\ShopService;
use App\Services\New\VatReportService;
use App\Services\New\VendorService;
use Carbon\Carbon;
use Modules\TaxModule\app\Exports\VendorTaxExport;
use RuntimeException;

class VendorReportExports
{
    public const ORDER = 'vendor-report-order';

    public const ORDER_TRANSACTION = 'vendor-report-order-transaction';

    public const EXPENSE_TRANSACTION = 'vendor-report-expense-transaction';

    public const PRODUCT = 'vendor-report-product';

    public const PRODUCT_STOCK = 'vendor-report-product-stock';

    public const VAT = 'vendor-report-vat';

    public const VAT_FILE_SUFFIX = ' TaxExport';

    private const OPTION_ALL = 'all';

    private const COUNT_PROBE_LIMIT = 1;

    private const VAT_ROW_RELATIONS = ['order', 'orderTaxes'];

    private const SHOP_UNAVAILABLE = 'The shop is not available for this report';

    private const EXPORT_AUTH_TYPE = 'vendor';

    /** @return array<string, array{title: string, module: string, file_name: string|callable(array): string, count: callable(array): int, build: callable(array): object, threshold?: int}> */
    public function reports(): array
    {
        return [
            self::ORDER => $this->definition(
                fileName: 'Order-Report-List',
                title: translate('Order report'),
                count: fn (array $parameters): int => $this->orderList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): OrderReportExport => new OrderReportExport([
                    'orders' => $this->orderList(parameters: $parameters, dataLimit: 'all'),
                    'search' => $parameters['search'],
                    'vendor' => $this->vendor(sellerId: $parameters['sellerId']),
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
                count: fn (array $parameters): int => app(ExpenseTransactionReportService::class)->countVendorExpenseExport(
                    sellerId: $parameters['sellerId'],
                    dateType: $parameters['dateType'],
                    from: $parameters['from'],
                    to: $parameters['to'],
                    searchValue: $parameters['search'],
                    asOf: $parameters['asOf'] ?? null,
                ),
                build: fn (array $parameters): ExpenseTransactionReportExport => new ExpenseTransactionReportExport([
                    'data-from' => self::EXPORT_AUTH_TYPE,
                    'vendor' => $this->vendor(sellerId: $parameters['sellerId']),
                    'search' => $parameters['search'],
                    'from' => $parameters['from'],
                    'to' => $parameters['to'],
                    'dateType' => $parameters['dateType'],
                    'transactions' => app(ExpenseTransactionReportService::class)->getVendorExpenseExportList(
                        sellerId: $parameters['sellerId'],
                        dateType: $parameters['dateType'],
                        from: $parameters['from'],
                        to: $parameters['to'],
                        searchValue: $parameters['search'],
                        asOf: $parameters['asOf'] ?? null,
                    ),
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
                    'storeName' => $this->vendor(sellerId: $parameters['sellerId'])?->shop?->name,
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
                    'storeName' => $this->vendor(sellerId: $parameters['sellerId'])?->shop?->name,
                    'categoryName' => $this->categoryName(categoryId: $parameters['categoryId']),
                    'products' => $this->productStockList(parameters: $parameters, dataLimit: 'all'),
                ]),
            ),
            self::VAT => $this->definition(
                fileName: fn (array $parameters): string => isset($parameters['shopName']) ? $parameters['shopName'].self::VAT_FILE_SUFFIX : '',
                title: translate('VAT report'),
                count: fn (array $parameters): int => $this->vatTransactionList(parameters: $parameters, dataLimit: self::COUNT_PROBE_LIMIT)->total(),
                build: fn (array $parameters): VendorTaxExport => $this->vatExport(parameters: $parameters),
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

    private function vendor(int $sellerId): mixed
    {
        return app(VendorService::class)->find(id: $sellerId, relations: ['shop']);
    }

    private function categoryName(?int $categoryId): ?string
    {
        return $categoryId === null ? null : app(CategoryService::class)->find(id: $categoryId, relations: [])?->name;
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
        $transactions = app(OrderTransactionReportService::class)->getVendorTransactionExportList(
            dateType: $parameters['dateType'],
            from: $parameters['from'],
            to: $parameters['to'],
            filters: $filters,
            searchValue: $parameters['search'],
            asOf: $parameters['asOf'] ?? null,
        );

        return new OrderTransactionReportExport([
            'data-from' => self::EXPORT_AUTH_TYPE,
            'search' => $parameters['search'],
            'status' => $filters[OrderTransactionReportService::FILTER_STATUS] ?? null,
            'from' => $parameters['from'],
            'to' => $parameters['to'],
            'dateType' => $parameters['dateType'],
            'vendor' => $this->vendor(sellerId: $filters[OrderTransactionReportService::FILTER_SELLER_ID]),
            'customer' => $customerId === null
                ? self::OPTION_ALL
                : (app(CustomerService::class)->find(id: $customerId) ?? self::OPTION_ALL),
            'transactions' => $transactions->values()->keyBy(fn (array $row, int $index): int => $index + 1),
        ]);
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
            stockLimit: $parameters['stockLimit'],
            sellerId: $parameters['sellerId'],
            categoryId: $parameters['categoryId'],
            searchValue: $parameters['search'],
            sortBy: $parameters['sort'],
            dataLimit: $dataLimit,
        );
    }

    private function vatTransactionList(array $parameters, int|string $dataLimit, array $relations = []): mixed
    {
        return app(VatReportService::class)->getTransactionList(
            startDate: Carbon::parse($parameters['from'])->startOfDay(),
            endDate: Carbon::parse($parameters['to'])->endOfDay(),
            filters: [VatReportService::FILTER_SHOP_ID => $parameters['shopId']],
            searchValue: $parameters['search'],
            dataLimit: $dataLimit,
            relations: $relations,
        );
    }

    private function vatExport(array $parameters): VendorTaxExport
    {
        $shop = app(ShopService::class)->find(id: $parameters['shopId'], relations: []);

        if ($shop === null) {
            throw new RuntimeException(self::SHOP_UNAVAILABLE);
        }

        $startDate = Carbon::parse($parameters['from'])->startOfDay();
        $endDate = Carbon::parse($parameters['to'])->endOfDay();
        $summary = app(VatReportService::class)->getSummary(
            startDate: $startDate,
            endDate: $endDate,
            filters: [VatReportService::FILTER_SHOP_ID => $shop->id],
            searchValue: $parameters['search'],
        );

        return new VendorTaxExport([
            'startDate' => $startDate,
            'endDate' => $endDate,
            'shop' => $shop,
            'totalTax' => $summary['total_tax'],
            'totalOrders' => $summary['total_orders'],
            'totalOrderAmount' => $summary['total_order_amount'],
            'orderTransactions' => $this->vatTransactionList(parameters: $parameters, dataLimit: 'all', relations: self::VAT_ROW_RELATIONS),
            'search' => $parameters['search'],
        ]);
    }
}
