<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Exports\Queued\VendorReportExports;
use App\Http\Controllers\Vendor\Report\VatController;
use App\Http\Requests\Vendor\Report\Vat\FilterRequest as VatFilterRequest;
use App\Jobs\GenerateReportExportJob;
use App\Models\Seller;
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
use Tests\Feature\Concerns\RecordsInlineExports;
use Tests\TestCase;

class VendorReportExportTest extends TestCase
{
    use DatabaseTransactions;
    use RecordsInlineExports;

    private const ABOVE_THRESHOLD = -1;

    private Seller $seller;

    private Seller $otherSeller;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);

        $sellers = Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->limit(2)->get();

        if ($sellers->count() < 2) {
            $this->markTestSkipped('Test database has fewer than 2 approved sellers with a shop.');
        }

        [$this->seller, $this->otherSeller] = $sellers->all();
        $this->actingAs($this->seller, 'seller');
    }

    #[DataProvider('exportEndpoints')]
    public function test_export_above_the_old_queue_threshold_still_downloads_inline(string $report, string $controller, string $requestClass): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => self::ABOVE_THRESHOLD]);

        $response = $this->callExport(controller: $controller, requestClass: $requestClass, query: []);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report, 'owner_id' => $this->seller->id]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('downloadFileNames')]
    public function test_inline_download_keeps_the_original_file_name(string $report, string $controller, string $requestClass, string $fileName): void
    {
        Excel::fake();
        Queue::fake();

        $this->callExport(controller: $controller, requestClass: $requestClass, query: []);

        Excel::assertDownloaded(str_replace('{shopName}', (string) $this->seller->shop->name, $fileName));
    }

    #[DataProvider('exportEndpoints')]
    public function test_the_worker_builds_the_same_file_as_the_inline_path(string $report, string $controller, string $requestClass): void
    {
        $this->recordInlineExports();
        $this->callExport(controller: $controller, requestClass: $requestClass, query: []);
        $export = $this->storeQueuedExport(ownerType: ReportExportService::OWNER_VENDOR, ownerId: $this->seller->id, report: $report, parameters: $this->lastInlineExport(report: $report)['parameters']);

        (new GenerateReportExportJob(exportId: $export->id))->handle(app(ReportExportService::class));

        $export->refresh();
        $definition = app(ReportExportService::class)->reportDefinition(report: $report);
        $inlinePath = 'inline/'.$export->file_name;
        Excel::store($definition['build']($export->parameters), $inlinePath, $export->disk);

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        Storage::disk($export->disk)->assertExists($export->path);
        $this->assertSame((int) $definition['count']($export->parameters), $export->row_count);
        $this->assertSame($this->sheetRows(path: $inlinePath, disk: $export->disk), $this->sheetRows(path: $export->path, disk: $export->disk));
    }

    #[DataProvider('exportEndpoints')]
    public function test_a_forged_seller_id_in_the_query_string_does_not_change_the_exported_rows(string $report, string $controller, string $requestClass): void
    {
        Queue::fake();
        $this->recordInlineExports();
        $forged = ['seller_id' => $this->otherSeller->id, 'sellerId' => $this->otherSeller->id];

        $honestResponse = $this->callExport(controller: $controller, requestClass: $requestClass, query: []);
        $tamperedResponse = $this->callExport(controller: $controller, requestClass: $requestClass, query: $forged);
        [$honest, $tampered] = $this->inlineExportsOf(report: $report);

        $this->assertSame($honest['parameters'], $tampered['parameters']);
        $this->assertSame($this->seller->id, $tampered['parameters']['sellerId'] ?? $this->seller->id);
        $this->assertSame($this->seller->shop->id, $tampered['parameters']['shopId'] ?? $this->seller->shop->id);
        $this->assertSame($this->downloadedSheetRows(response: $honestResponse), $this->downloadedSheetRows(response: $tamperedResponse));
        $this->assertDatabaseMissing('report_exports', ['report' => $report]);
        Queue::assertNothingPushed();
    }

    public function test_a_custom_period_has_no_anchor(): void
    {
        $this->assertNull(app(OrderReportService::class)->periodAnchor(dateType: 'custom_date'));
    }

    public function test_a_vendor_without_a_shop_gets_not_found(): void
    {
        Queue::fake();
        $this->actingAs(new Seller(['id' => 2147483647]), 'seller');

        $this->expectException(NotFoundHttpException::class);

        try {
            $this->callExport(controller: VatController::class, requestClass: VatFilterRequest::class, query: []);
        } finally {
            Queue::assertNothingPushed();
        }
    }

    public function test_every_vendor_report_is_registered_once_with_the_vendor_prefix(): void
    {
        $reports = (new VendorReportExports)->reports();

        $this->assertCount(6, $reports);

        foreach ($reports as $key => $definition) {
            $this->assertStringStartsWith('vendor-report-', $key);
            $this->assertSame(BusinessModule::RETAIL, $definition['module']);
            $this->assertIsCallable($definition['count']);
            $this->assertIsCallable($definition['build']);
            $this->assertNotNull(app(ReportExportService::class)->reportDefinition(report: $key));
        }
    }

    public function test_an_export_stored_before_the_file_name_change_keeps_its_stored_name(): void
    {
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_VENDOR,
            'owner_id' => $this->seller->id,
            'business_module' => BusinessModule::RETAIL,
            'report' => VendorReportExports::VAT,
            'title' => 'Old shape report',
            'file_name' => $service->buildFileName(report: VendorReportExports::VAT, extension: 'xlsx'),
            'parameters' => ['search' => null],
            'parameters_hash' => hash('sha256', 'vendor-old-shape'.$this->seller->id),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_COMPLETED])->saveQuietly();

        $this->assertSame($export->file_name, $service->downloadName(export: $export));
    }

    public static function exportEndpoints(): array
    {
        return [
            'vat' => [VendorReportExports::VAT, VatController::class, VatFilterRequest::class],
        ];
    }

    public static function downloadFileNames(): array
    {
        $fileNames = [
            VendorReportExports::ORDER => 'Order-Report-List.xlsx',
            VendorReportExports::ORDER_TRANSACTION => 'Order-Transaction-Report-List.xlsx',
            VendorReportExports::EXPENSE_TRANSACTION => 'Expense-Transaction-Report-List.xlsx',
            VendorReportExports::PRODUCT => 'Product-Report-List.xlsx',
            VendorReportExports::PRODUCT_STOCK => 'Product-stock-report.xlsx',
            VendorReportExports::VAT => '{shopName} TaxExport.xlsx',
        ];

        $cases = [];

        foreach (self::exportEndpoints() as $name => $endpoint) {
            $cases[$name] = [...$endpoint, $fileNames[$endpoint[0]]];
        }

        return $cases;
    }

    private function sheetRows(string $path, string $disk): array
    {
        return Excel::toArray(new class {}, $path, $disk)[0] ?? [];
    }

    private function callExport(string $controller, string $requestClass, array $query): mixed
    {
        $request = $requestClass::createFrom(Request::create('/', 'GET', $query));
        $request->setContainer(app())->setRedirector(app('redirect'));
        $this->assertInstanceOf(FormRequest::class, $request);
        $request->validateResolved();

        return app($controller)->exportList($request);
    }
}
