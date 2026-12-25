<?php

namespace App\Exports\Queued;

use App\Enums\AnalyticsPeriod;
use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\CouponPerformanceController;
use App\Http\Controllers\Admin\Analytics\CustomerReportController;
use App\Http\Controllers\Admin\Analytics\DeliverymanReportController;
use App\Http\Controllers\Admin\Analytics\DisbursementOverviewController;
use App\Http\Controllers\Admin\Analytics\DiscountPerformanceController;
use App\Http\Controllers\Admin\Analytics\MarketingOverviewController;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\ProductOverviewController;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Controllers\Admin\Analytics\SalesOverviewController;
use App\Http\Controllers\Admin\Analytics\StockHealthController;
use App\Http\Controllers\Admin\Analytics\TransactionOverviewController;
use App\Http\Controllers\Admin\Analytics\UserOverviewController;
use App\Http\Controllers\Admin\Analytics\VendorReportController;
use App\Http\Requests\Admin\Analytics\DeliverymanFilterRequest;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use Illuminate\Routing\Redirector;

class AdminAnalyticsExports
{
    public const REPORT_BUSINESS_OVERVIEW = 'admin-analytics-business-overview';

    public const REPORT_SALES_DETAILS = 'admin-analytics-sales-details';

    public const REPORT_ORDER_DETAILS = 'admin-analytics-order-details';

    public const REPORT_PRODUCT_DETAILS = 'admin-analytics-product-details';

    public const REPORT_STOCK_DETAILS = 'admin-analytics-stock-details';

    public const REPORT_USER_OVERVIEW = 'admin-analytics-user-overview';

    public const REPORT_VENDOR_DETAILS = 'admin-analytics-vendor-details';

    public const REPORT_DELIVERYMAN_DETAILS = 'admin-analytics-deliveryman-details';

    public const REPORT_CUSTOMER_DETAILS = 'admin-analytics-customer-details';

    public const REPORT_COUPON_DETAILS = 'admin-analytics-coupon-details';

    public const REPORT_DISCOUNT_DETAILS = 'admin-analytics-discount-details';

    public const REPORT_MARKETING_OVERVIEW = 'admin-analytics-marketing-overview';

    public const REPORT_PROMOTIONAL_DEALS = 'admin-analytics-promotional-deals';

    public const REPORT_DISBURSEMENT_DETAILS = 'admin-analytics-disbursement-details';

    public const REPORT_TRANSACTION_DETAILS = 'admin-analytics-transaction-details';

    private const FILE_NAME_BUSINESS_OVERVIEW = 'business-overview';

    private const FILE_NAME_SALES_DETAILS = 'sales-details';

    private const FILE_NAME_ORDER_DETAILS = 'order-details';

    private const FILE_NAME_PRODUCT_DETAILS = 'product-details';

    private const FILE_NAME_STOCK_DETAILS = 'stock-details';

    private const FILE_NAME_USER_OVERVIEW = 'user-overview';

    private const FILE_NAME_VENDOR_DETAILS = 'vendor-details';

    private const FILE_NAME_DELIVERYMAN_DETAILS = 'deliveryman-details';

    private const FILE_NAME_CUSTOMER_DETAILS = 'customer-details';

    private const FILE_NAME_COUPON_DETAILS = 'coupon-details';

    private const FILE_NAME_DISCOUNT_DETAILS = 'discount-details';

    private const FILE_NAME_MARKETING_OVERVIEW = 'marketing-overview';

    private const FILE_NAME_PROMOTIONAL_DEALS = 'promotional-deals';

    private const FILE_NAME_TRANSACTION_DETAILS = 'transaction-details';

    public function reports(): array
    {
        return [
            self::REPORT_BUSINESS_OVERVIEW => $this->definition(fileName: self::FILE_NAME_BUSINESS_OVERVIEW, title: translate('Business overview'), controller: BusinessOverviewController::class),
            self::REPORT_SALES_DETAILS => $this->definition(fileName: self::FILE_NAME_SALES_DETAILS, title: translate('Sales details'), controller: SalesOverviewController::class),
            self::REPORT_ORDER_DETAILS => $this->definition(fileName: self::FILE_NAME_ORDER_DETAILS, title: translate('Order details'), controller: OrderOverviewController::class),
            self::REPORT_PRODUCT_DETAILS => $this->definition(fileName: self::FILE_NAME_PRODUCT_DETAILS, title: translate('Product details'), controller: ProductOverviewController::class),
            self::REPORT_STOCK_DETAILS => $this->definition(fileName: self::FILE_NAME_STOCK_DETAILS, title: translate('Stock details'), controller: StockHealthController::class),
            self::REPORT_USER_OVERVIEW => $this->definition(fileName: self::FILE_NAME_USER_OVERVIEW, title: translate('User overview'), controller: UserOverviewController::class),
            self::REPORT_VENDOR_DETAILS => $this->definition(fileName: self::FILE_NAME_VENDOR_DETAILS, title: translate('Vendor details'), controller: VendorReportController::class),
            self::REPORT_DELIVERYMAN_DETAILS => $this->definition(fileName: self::FILE_NAME_DELIVERYMAN_DETAILS, title: translate('Deliveryman details'), controller: DeliverymanReportController::class, request: DeliverymanFilterRequest::class),
            self::REPORT_CUSTOMER_DETAILS => $this->definition(fileName: self::FILE_NAME_CUSTOMER_DETAILS, title: translate('Customer details'), controller: CustomerReportController::class),
            self::REPORT_COUPON_DETAILS => $this->definition(fileName: self::FILE_NAME_COUPON_DETAILS, title: translate('Coupon details'), controller: CouponPerformanceController::class, request: MarketingFilterRequest::class),
            self::REPORT_DISCOUNT_DETAILS => $this->definition(fileName: self::FILE_NAME_DISCOUNT_DETAILS, title: translate('Discount details'), controller: DiscountPerformanceController::class, request: MarketingFilterRequest::class),
            self::REPORT_MARKETING_OVERVIEW => $this->definition(fileName: self::FILE_NAME_MARKETING_OVERVIEW, title: translate('Marketing overview'), controller: MarketingOverviewController::class, request: MarketingFilterRequest::class),
            self::REPORT_PROMOTIONAL_DEALS => $this->definition(fileName: self::FILE_NAME_PROMOTIONAL_DEALS, title: translate('Promotional deals'), controller: PromotionalDealsController::class, request: MarketingFilterRequest::class),
            self::REPORT_DISBURSEMENT_DETAILS => $this->definition(fileName: fn (array $parameters): string => app(DisbursementOverviewController::class)->exportFileName(parameters: $parameters), title: translate('Disbursement details'), controller: DisbursementOverviewController::class),
            self::REPORT_TRANSACTION_DETAILS => $this->definition(fileName: fn (array $parameters): string => self::FILE_NAME_TRANSACTION_DETAILS.'-'.$parameters['from'].'-to-'.$parameters['to'], title: translate('Transaction details'), controller: TransactionOverviewController::class),
        ];
    }

    private function definition(string|callable $fileName, string $title, string $controller, string $request = FilterRequest::class): array
    {
        return [
            'title' => $title,
            'file_name' => $fileName,
            'module' => fn (array $parameters): string => (string) ($parameters['business_module'] ?? AnalyticsPeriod::ALL_MODULES),
            'count' => fn (array $parameters): int => app($controller)->exportRowCount(request: $this->filterRequest(parameters: $parameters, request: $request)),
            'build' => fn (array $parameters): object => app($controller)->exportDetails(request: $this->filterRequest(parameters: $parameters, request: $request)),
        ];
    }

    private function filterRequest(array $parameters, string $request): FilterRequest
    {
        $filterRequest = $request::create('/', 'GET', $parameters);
        $filterRequest->setContainer(app())->setRedirector(app(Redirector::class));
        $filterRequest->validateResolved();

        return $filterRequest;
    }
}
