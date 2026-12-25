<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Jobs\GenerateReportExportJob;
use App\Models\Seller;
use App\Services\New\ReportExportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Wholesale\app\Exports\Queued\VendorExports;
use Modules\Wholesale\app\Http\Controllers\Vendor\CampaignController;
use Modules\Wholesale\app\Http\Controllers\Vendor\Marketing\CouponController;
use Modules\Wholesale\app\Http\Controllers\Vendor\Orders\OrderController;
use Modules\Wholesale\app\Http\Controllers\Vendor\Products\ProductController;
use Modules\Wholesale\app\Http\Controllers\Vendor\Products\RestockController;
use Modules\Wholesale\app\Services\OrderReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\InspectsMergedCells;
use Tests\Feature\Concerns\RecordsInlineExports;
use Tests\TestCase;

class WholesaleVendorExportTest extends TestCase
{
    use DatabaseTransactions;
    use InspectsMergedCells;
    use InteractsWithApiTestEnvironment;
    use RecordsInlineExports;

    private const ABOVE_THRESHOLD = -1;

    private const REGISTERED_REPORT_COUNT = 11;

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
            'campaigns' => [VendorExports::CAMPAIGNS, CampaignController::class, 'exportList', Request::class, [], []],
            'coupons' => [VendorExports::COUPONS, CouponController::class, 'exportList', Request::class, [], []],
            'orders' => [VendorExports::ORDERS, OrderController::class, 'exportList', Request::class, [], ['all']],
            'products' => [VendorExports::PRODUCTS, ProductController::class, 'exportList', Request::class, [], ['all']],
            'restock requests' => [VendorExports::RESTOCK_REQUESTS, RestockController::class, 'exportList', Request::class, [], []],
        ];
    }

    public static function inlineFileNames(): array
    {
        return [
            'campaigns' => [VendorExports::CAMPAIGNS, CampaignController::class, Request::class, [], 'wholesale-campaign-list.xlsx'],
            'coupons' => [VendorExports::COUPONS, CouponController::class, Request::class, [], 'Wholesale-coupon-list.xlsx'],
            'orders' => [VendorExports::ORDERS, OrderController::class, Request::class, ['all'], 'Wholesale-orders.xlsx'],
            'products' => [VendorExports::PRODUCTS, ProductController::class, Request::class, ['all'], 'wholesale-product-list-all.xlsx'],
            'restock requests' => [VendorExports::RESTOCK_REQUESTS, RestockController::class, Request::class, [], 'wholesale-restock-request-list.xlsx'],
        ];
    }

    #[DataProvider('exportEndpoints')]
    public function test_export_above_the_old_queue_threshold_still_downloads_inline(string $report, string $controller, string $method, string $requestClass, array $query, array $arguments): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => self::ABOVE_THRESHOLD]);
        $seller = $this->actingSeller();

        $response = $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $query, arguments: $arguments);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report, 'owner_id' => $seller->id]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('exportEndpoints')]
    public function test_the_queued_worker_builds_the_stored_export(string $report, string $controller, string $method, string $requestClass, array $query, array $arguments): void
    {
        $seller = $this->actingSeller();
        $this->recordInlineExports();

        $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $query, arguments: $arguments);
        $export = $this->runQueuedExport(report: $report, ownerId: $seller->id);
        $expectedRowCount = (int) (new VendorExports)->reports()[$report]['count'](json_decode(json_encode($export->parameters), true));

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        $this->assertTrue(Storage::disk($export->disk)->exists($export->path));
        $this->assertSame($expectedRowCount, (int) $export->row_count);
        $this->assertSame($seller->id, (int) $export->owner_id);
    }

    #[DataProvider('exportEndpoints')]
    public function test_the_downloaded_file_has_no_overlapping_merged_cells(string $report, string $controller, string $method, string $requestClass, array $query, array $arguments): void
    {
        $this->actingSeller();

        $response = $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $query, arguments: $arguments);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame([], $this->getOverlappingMergedRanges(path: $response->getFile()->getPathname()));
    }

    #[DataProvider('inlineFileNames')]
    public function test_inline_download_keeps_the_original_file_name(string $report, string $controller, string $requestClass, array $arguments, string $fileName): void
    {
        Excel::fake();
        $seller = $this->actingSeller();

        $this->callExport(controller: $controller, method: 'exportList', requestClass: $requestClass, query: [], arguments: $arguments);

        Excel::assertDownloaded(str_replace('{shopName}', (string) $seller->shop->name, $fileName));
    }

    #[DataProvider('forgeableExports')]
    public function test_a_forged_seller_id_never_reaches_the_order_or_coupon_exports(string $report, string $controller, array $arguments): void
    {
        Queue::fake();
        $seller = $this->actingSeller();
        $this->recordInlineExports();
        $otherSellerId = $seller->id + 1000;

        $honestResponse = $this->callExport(controller: $controller, method: 'exportList', requestClass: Request::class, query: [], arguments: $arguments);
        $tamperedResponse = $this->callExport(controller: $controller, method: 'exportList', requestClass: Request::class, query: ['seller_id' => $otherSellerId], arguments: $arguments);
        [$honest, $tampered] = $this->inlineExportsOf(report: $report);

        $this->assertSame($seller->id, $tampered['parameters']['seller_id']);
        $this->assertSame($honest['parameters'], $tampered['parameters']);
        $this->assertSame($this->downloadedSheetRows(response: $honestResponse), $this->downloadedSheetRows(response: $tamperedResponse));
        $this->assertDatabaseMissing('report_exports', ['report' => $report]);
        Queue::assertNothingPushed();
    }

    public static function forgeableExports(): array
    {
        return [
            'orders' => [VendorExports::ORDERS, OrderController::class, ['all']],
            'coupons' => [VendorExports::COUPONS, CouponController::class, []],
        ];
    }

    #[DataProvider('oldShapeFileNameReports')]
    public function test_an_export_stored_before_the_file_name_change_keeps_its_stored_name(string $report): void
    {
        $seller = $this->actingSeller();
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_VENDOR,
            'owner_id' => $seller->id,
            'business_module' => BusinessModule::WHOLESALE,
            'report' => $report,
            'title' => 'Old shape report',
            'file_name' => $service->buildFileName(report: $report, extension: 'xlsx'),
            'parameters' => ['search' => null],
            'parameters_hash' => hash('sha256', $report.$seller->id.'old-shape'),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_COMPLETED])->saveQuietly();

        $this->assertSame($export->file_name, $service->downloadName(export: $export));
    }

    public static function oldShapeFileNameReports(): array
    {
        return [
            'products' => [VendorExports::PRODUCTS],
        ];
    }

    public function test_identical_requests_store_identical_parameters(): void
    {
        $first = VendorExports::periodParameters(dateType: OrderReportService::DATE_TYPE_THIS_MONTH, from: null, to: null);
        $second = VendorExports::periodParameters(dateType: OrderReportService::DATE_TYPE_THIS_MONTH, from: null, to: null);

        $this->assertSame($first, $second);
        $this->assertSame(['date_type', 'asOf', 'from', 'to'], array_keys($first));
        $this->assertNull(VendorExports::periodParameters(dateType: OrderReportService::DATE_TYPE_CUSTOM, from: '2026-02-01', to: '2026-02-10')['asOf']);
    }

    public function test_every_wholesale_vendor_export_is_registered_once_with_the_wholesale_vendor_prefix(): void
    {
        $reports = (new VendorExports)->reports();

        $this->assertCount(self::REGISTERED_REPORT_COUNT, $reports);

        $registered = app(ReportExportService::class)->registeredReports();

        foreach ($reports as $key => $definition) {
            $this->assertStringStartsWith('wholesale-vendor-', $key);
            $this->assertSame(BusinessModule::WHOLESALE, $definition['module']);
            $this->assertIsCallable($definition['count']);
            $this->assertIsCallable($definition['build']);
            $this->assertArrayHasKey($key, $registered);
        }
    }

    private function runQueuedExport(string $report, int $ownerId): Model
    {
        $reportExportService = app(ReportExportService::class);
        $export = $this->storeQueuedExport(ownerType: ReportExportService::OWNER_VENDOR, ownerId: $ownerId, report: $report, parameters: $this->lastInlineExport(report: $report)['parameters']);

        (new GenerateReportExportJob(exportId: $export->id))->handle($reportExportService);

        return $reportExportService->find(id: $export->id);
    }

    private function actingSeller(): Seller
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $this->actingAs($seller, 'seller');

        return $seller;
    }

    private function callExport(string $controller, string $method, string $requestClass, array $query, array $arguments = []): mixed
    {
        $request = $requestClass::createFrom(Request::create('/', 'GET', $query));

        if ($request instanceof FormRequest) {
            $request->setContainer(app())->setRedirector(app('redirect'));
            $request->validateResolved();
        }

        return app($controller)->{$method}($request, ...$arguments);
    }
}
