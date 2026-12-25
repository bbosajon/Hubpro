<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Http\Controllers\Admin\Analytics\BusinessOverviewController;
use App\Http\Controllers\Admin\Analytics\CouponPerformanceController;
use App\Http\Controllers\Admin\Analytics\CustomerReportController;
use App\Http\Controllers\Admin\Analytics\DeliverymanReportController;
use App\Http\Controllers\Admin\Analytics\DisbursementOverviewController;
use App\Http\Controllers\Admin\Analytics\DiscountPerformanceController;
use App\Http\Controllers\Admin\Analytics\OrderOverviewController;
use App\Http\Controllers\Admin\Analytics\ProductOverviewController;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Controllers\Admin\Analytics\SalesOverviewController;
use App\Http\Controllers\Admin\Analytics\StockHealthController;
use App\Http\Controllers\Admin\Analytics\TransactionOverviewController;
use App\Http\Controllers\Admin\Analytics\UserOverviewController;
use App\Http\Controllers\Admin\Analytics\VendorReportController;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Jobs\GenerateReportExportJob;
use App\Models\Admin;
use App\Services\New\ReportExportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminAnalyticsExportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const EXPORT_ROW_LIMIT = 100000;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    public static function exportEndpoints(): array
    {
        return [
            'business overview' => [BusinessOverviewController::class, AdminAnalyticsExports::REPORT_BUSINESS_OVERVIEW],
            'sales details' => [SalesOverviewController::class, AdminAnalyticsExports::REPORT_SALES_DETAILS],
            'order details' => [OrderOverviewController::class, AdminAnalyticsExports::REPORT_ORDER_DETAILS],
            'product details' => [ProductOverviewController::class, AdminAnalyticsExports::REPORT_PRODUCT_DETAILS],
            'stock details' => [StockHealthController::class, AdminAnalyticsExports::REPORT_STOCK_DETAILS],
            'user overview' => [UserOverviewController::class, AdminAnalyticsExports::REPORT_USER_OVERVIEW],
            'vendor details' => [VendorReportController::class, AdminAnalyticsExports::REPORT_VENDOR_DETAILS],
            'deliveryman details' => [DeliverymanReportController::class, AdminAnalyticsExports::REPORT_DELIVERYMAN_DETAILS],
            'customer details' => [CustomerReportController::class, AdminAnalyticsExports::REPORT_CUSTOMER_DETAILS],
            'coupon details' => [CouponPerformanceController::class, AdminAnalyticsExports::REPORT_COUPON_DETAILS],
            'discount details' => [DiscountPerformanceController::class, AdminAnalyticsExports::REPORT_DISCOUNT_DETAILS],
            'promotional deals' => [PromotionalDealsController::class, AdminAnalyticsExports::REPORT_PROMOTIONAL_DEALS],
            'disbursement details' => [DisbursementOverviewController::class, AdminAnalyticsExports::REPORT_DISBURSEMENT_DETAILS],
            'transaction details' => [TransactionOverviewController::class, AdminAnalyticsExports::REPORT_TRANSACTION_DETAILS],
        ];
    }

    #[Test]
    #[DataProvider('exportEndpoints')]
    public function export_above_the_old_queue_threshold_still_downloads_inline(string $controller, string $report): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => -1]);

        $response = $this->callExport(controller: $controller, query: ['business_module' => BusinessModule::RETAIL]);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report]);
        Queue::assertNothingPushed();
    }

    #[Test]
    #[DataProvider('originalDownloadNames')]
    public function inline_download_keeps_the_original_file_name(string $controller, string $expectedFileName): void
    {
        Excel::fake();
        Queue::fake();

        $this->callExport(controller: $controller);

        Excel::assertDownloaded($expectedFileName);
    }

    public static function originalDownloadNames(): array
    {
        return [
            'business overview' => [BusinessOverviewController::class, 'business-overview.xlsx'],
            'sales details' => [SalesOverviewController::class, 'sales-details.xlsx'],
            'order details' => [OrderOverviewController::class, 'order-details.xlsx'],
            'product details' => [ProductOverviewController::class, 'product-details.xlsx'],
            'stock details' => [StockHealthController::class, 'stock-details.xlsx'],
            'user overview' => [UserOverviewController::class, 'user-overview.xlsx'],
            'vendor details' => [VendorReportController::class, 'vendor-details.xlsx'],
            'deliveryman details' => [DeliverymanReportController::class, 'deliveryman-details.xlsx'],
            'customer details' => [CustomerReportController::class, 'customer-details.xlsx'],
            'coupon details' => [CouponPerformanceController::class, 'coupon-details.xlsx'],
            'discount details' => [DiscountPerformanceController::class, 'discount-details.xlsx'],
            'promotional deals' => [PromotionalDealsController::class, 'promotional-deals.xlsx'],
        ];
    }

    #[Test]
    #[DataProvider('dateRangedDownloadNames')]
    public function inline_download_names_the_recipient_and_the_date_range(string $controller, array $query, string $expectedFileName): void
    {
        Excel::fake();
        Queue::fake();

        $this->callExport(controller: $controller, query: $query);

        Excel::assertDownloaded($expectedFileName);
    }

    public static function dateRangedDownloadNames(): array
    {
        $range = ['period' => 'custom_date', 'from' => '2026-01-01', 'to' => '2026-01-31'];

        return [
            'disbursement details' => [DisbursementOverviewController::class, $range, 'disbursement-details-2026-01-01-to-2026-01-31.xlsx'],
            'vendor disbursement details' => [DisbursementOverviewController::class, $range + ['recipient' => 'vendor'], 'vendor-disbursement-details-2026-01-01-to-2026-01-31.xlsx'],
            'deliveryman disbursement details' => [DisbursementOverviewController::class, $range + ['recipient' => 'delivery_man'], 'deliveryman-disbursement-details-2026-01-01-to-2026-01-31.xlsx'],
            'transaction details' => [TransactionOverviewController::class, $range, 'transaction-details-2026-01-01-to-2026-01-31.xlsx'],
        ];
    }

    #[Test]
    public function every_analytics_report_is_registered_under_the_admin_analytics_prefix(): void
    {
        $keys = array_keys((new AdminAnalyticsExports)->reports());

        $this->assertCount(15, $keys);

        foreach ($keys as $key) {
            $this->assertStringStartsWith('admin-analytics-', $key);
        }
    }

    #[Test]
    #[DataProvider('exportEndpoints')]
    public function worker_completes_every_report_and_stores_the_capped_row_count(string $controller, string $report): void
    {
        $admin = $this->actingAdmin();
        $service = app(ReportExportService::class);
        $parameters = json_decode(json_encode(app($controller)->exportParameters(request: $this->validatedRequest(controller: $controller))), true);
        $row = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => $admin->id,
            'business_module' => $service->businessModuleFor(report: $report, parameters: $parameters),
            'report' => $report,
            'title' => $report,
            'file_name' => $service->buildFileName(report: $report, extension: 'xlsx'),
            'parameters' => $parameters,
            'parameters_hash' => $service->parametersHash(parameters: $parameters, extension: 'xlsx'),
        ]);

        (new GenerateReportExportJob(exportId: $row->id))->handle($service);

        $row->refresh();
        $definition = app(ReportExportService::class)->reportDefinition(report: $report);

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $row->status);
        $this->assertTrue(Storage::disk($row->disk)->exists($row->path));
        $this->assertSame(min(self::EXPORT_ROW_LIMIT, (int) $definition['count']($row->parameters)), (int) $row->row_count);
    }

    private function actingAdmin(): Admin
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function callExport(string $controller, array $query = []): mixed
    {
        $this->actingAdmin();

        return app($controller)->exportList($this->validatedRequest(controller: $controller, query: $query));
    }

    private function validatedRequest(string $controller, array $query = []): FilterRequest
    {
        $requestClass = (new ReflectionMethod($controller, 'exportList'))->getParameters()[0]->getType()->getName();
        $request = $requestClass::create('/', 'GET', $query);
        $request->setContainer(app())->setRedirector(app(Redirector::class));
        $request->validateResolved();

        return $request;
    }
}
