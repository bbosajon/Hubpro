<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Exports\Queued\AdminReportExports;
use App\Http\Controllers\Admin\Report\AdminTaxController;
use App\Http\Controllers\Admin\Report\VendorTaxController;
use App\Http\Requests\Admin\Report\Tax\DetailsRequest as AdminTaxDetailsRequest;
use App\Http\Requests\Admin\Report\Tax\FilterRequest as AdminTaxFilterRequest;
use App\Http\Requests\Admin\Report\VendorTax\DetailsRequest as VendorTaxDetailsRequest;
use App\Http\Requests\Admin\Report\VendorTax\FilterRequest as VendorTaxFilterRequest;
use App\Jobs\GenerateReportExportJob;
use App\Models\Admin;
use App\Models\ReportExport;
use App\Services\New\OrderReportService;
use App\Services\New\ReportExportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\RecordsInlineExports;
use Tests\TestCase;

class AdminReportExportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RecordsInlineExports;

    private const ABOVE_THRESHOLD = -1;

    private const TAX_QUERY = ['date_range_type' => 'this_fiscal_year', 'calculate_tax_on' => 'all_source'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    #[DataProvider('exportEndpoints')]
    public function test_export_above_the_old_queue_threshold_still_downloads_inline(string $report, string $controller, string $method, string $requestClass, array $query): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => self::ABOVE_THRESHOLD]);
        $admin = $this->actingAdmin();

        $response = $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $this->resolveQuery(query: $query));

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report, 'owner_id' => $admin->id]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('downloadFileNames')]
    public function test_inline_download_keeps_the_original_file_name(string $report, string $controller, string $method, string $requestClass, array $query, string $fileName): void
    {
        Excel::fake();
        Queue::fake();
        $this->actingAdmin();

        $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $this->resolveQuery(query: $query));

        Excel::assertDownloaded(str_replace('{inHouseShopName}', (string) getInHouseShopConfig()->name, $fileName).'.xlsx');
    }

    #[DataProvider('exportEndpoints')]
    public function test_the_worker_builds_the_same_file_as_the_inline_path(string $report, string $controller, string $method, string $requestClass, array $query): void
    {
        $this->recordInlineExports();
        $admin = $this->actingAdmin();
        $this->callExport(controller: $controller, method: $method, requestClass: $requestClass, query: $this->resolveQuery(query: $query));
        $export = $this->storeQueuedExport(ownerType: ReportExportService::OWNER_ADMIN, ownerId: $admin->id, report: $report, parameters: $this->lastInlineExport(report: $report)['parameters']);

        (new GenerateReportExportJob(exportId: $export->id))->handle(app(ReportExportService::class));

        $export->refresh();
        $definition = app(ReportExportService::class)->reportDefinition(report: $report);
        $inlinePath = 'inline/'.$export->file_name;
        Excel::store($definition['build']($export->parameters), $inlinePath, $export->disk);

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        Storage::disk($export->disk)->assertExists($export->path);
        $this->assertSame((int) $definition['count']($export->parameters), $export->row_count);
        $this->assertSame($this->sheetRowCount(path: $inlinePath, disk: $export->disk), $this->sheetRowCount(path: $export->path, disk: $export->disk));
    }

    public function test_a_custom_period_has_no_anchor(): void
    {
        $this->assertNull(app(OrderReportService::class)->periodAnchor(dateType: 'custom_date'));
        $this->assertNotNull(app(OrderReportService::class)->periodAnchor(dateType: 'this_year'));
    }

    public function test_tax_details_for_a_missing_source_or_shop_is_not_found(): void
    {
        Queue::fake();
        $this->actingAdmin();

        try {
            $this->callExport(controller: VendorTaxController::class, method: 'exportDetails', requestClass: VendorTaxDetailsRequest::class, query: ['shop_id' => 2147483647]);
            $this->fail('A missing shop must answer not found');
        } catch (NotFoundHttpException) {
            Queue::assertNothingPushed();
        }

        $this->expectException(NotFoundHttpException::class);
        $this->callExport(controller: AdminTaxController::class, method: 'exportDetails', requestClass: AdminTaxDetailsRequest::class, query: ['source' => 'admin_commission']);
    }

    public function test_every_admin_report_is_registered_once_with_the_admin_prefix(): void
    {
        $reports = (new AdminReportExports)->reports();

        $this->assertCount(15, $reports);

        foreach ($reports as $key => $definition) {
            $this->assertStringStartsWith('admin-report-', $key);
            $this->assertSame(BusinessModule::RETAIL, $definition['module']);
            $this->assertIsCallable($definition['count']);
            $this->assertIsCallable($definition['build']);
        }
    }

    #[DataProvider('oldShapeFileNameReports')]
    public function test_an_export_stored_before_the_file_name_change_keeps_its_stored_name(string $report): void
    {
        $admin = $this->actingAdmin();
        $export = $this->storeOldShapeExport(report: $report, ownerId: $admin->id);

        $this->assertSame($export->file_name, app(ReportExportService::class)->downloadName(export: $export));
    }

    public static function exportEndpoints(): array
    {
        return [
            'admin tax' => [AdminReportExports::ADMIN_TAX, AdminTaxController::class, 'exportList', AdminTaxFilterRequest::class, self::TAX_QUERY],
            'admin tax details' => [AdminReportExports::ADMIN_TAX_DETAILS, AdminTaxController::class, 'exportDetails', AdminTaxDetailsRequest::class, self::TAX_QUERY + ['source' => 'admin_commission']],
            'vendor tax' => [AdminReportExports::VENDOR_TAX, VendorTaxController::class, 'exportList', VendorTaxFilterRequest::class, []],
            'vendor tax details' => [AdminReportExports::VENDOR_TAX_DETAILS, VendorTaxController::class, 'exportDetails', VendorTaxDetailsRequest::class, ['shop_id' => '{inHouseShopId}']],
        ];
    }

    public static function downloadFileNames(): array
    {
        $fileNames = [
            AdminReportExports::ADMIN_EARNING => 'admin-earning-report',
            AdminReportExports::VENDOR_SALE => 'vendor-report',
            AdminReportExports::VENDOR_EARNING => 'vendor-earning-report',
            AdminReportExports::INHOUSE_SALE => 'inhouse-product-sale-report',
            AdminReportExports::ORDER => 'Order-Report-List',
            AdminReportExports::ORDER_TRANSACTION => 'Order-Transaction-Report-List',
            AdminReportExports::EXPENSE_TRANSACTION => 'Expense-Transaction-Report-List',
            AdminReportExports::REFUND_TRANSACTION => 'Refund-Transaction-Report-List',
            AdminReportExports::PRODUCT => 'Product-Report-List',
            AdminReportExports::PRODUCT_STOCK => 'Product-stock-report',
            AdminReportExports::PRODUCT_WISHLIST => 'Product-wishlisted-report',
            AdminReportExports::ADMIN_TAX => 'AdminTaxExport',
            AdminReportExports::ADMIN_TAX_DETAILS => 'admin_commission TaxExport',
            AdminReportExports::VENDOR_TAX => 'VendorWiseTaxExport',
            AdminReportExports::VENDOR_TAX_DETAILS => '{inHouseShopName} TaxExport',
        ];

        $cases = [];

        foreach (self::exportEndpoints() as $name => $endpoint) {
            $cases[$name] = [...$endpoint, $fileNames[$endpoint[0]]];
        }

        return $cases;
    }

    private function sheetRowCount(string $path, string $disk): int
    {
        return count(Excel::toArray(new class {}, $path, $disk)[0] ?? []);
    }

    private function resolveQuery(array $query): array
    {
        return array_map(
            fn (mixed $value): mixed => $value === '{inHouseShopId}' ? (int) getInHouseShopConfig()->id : $value,
            $query,
        );
    }

    private function actingAdmin(): Admin
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function callExport(string $controller, string $method, string $requestClass, array $query): mixed
    {
        $request = $requestClass::createFrom(Request::create('/', 'GET', $query));
        $request->setContainer(app())->setRedirector(app('redirect'));
        $this->assertInstanceOf(FormRequest::class, $request);
        $request->validateResolved();

        return app($controller)->{$method}($request);
    }

    public static function oldShapeFileNameReports(): array
    {
        return [
            'admin tax details' => [AdminReportExports::ADMIN_TAX_DETAILS],
            'vendor tax details' => [AdminReportExports::VENDOR_TAX_DETAILS],
        ];
    }

    private function storeOldShapeExport(string $report, int $ownerId): ReportExport
    {
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => $ownerId,
            'business_module' => BusinessModule::RETAIL,
            'report' => $report,
            'title' => 'Old shape report',
            'file_name' => $service->buildFileName(report: $report, extension: 'xlsx'),
            'parameters' => ['search' => null],
            'parameters_hash' => hash('sha256', $report.$ownerId.'old-shape'),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_COMPLETED])->saveQuietly();
        Storage::disk($export->disk)->put($export->path, 'file-content');

        return $export;
    }
}
