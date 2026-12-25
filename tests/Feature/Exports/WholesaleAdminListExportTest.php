<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Jobs\GenerateReportExportJob;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\ReportExportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Wholesale\app\Exports\Queued\AdminListExports;
use Modules\Wholesale\app\Http\Controllers\Admin\BrandController;
use Modules\Wholesale\app\Http\Controllers\Admin\CampaignController;
use Modules\Wholesale\app\Http\Controllers\Admin\CategoryController;
use Modules\Wholesale\app\Http\Controllers\Admin\CustomerController;
use Modules\Wholesale\app\Http\Controllers\Admin\Marketing\CouponController;
use Modules\Wholesale\app\Http\Controllers\Admin\Orders\OrderController;
use Modules\Wholesale\app\Http\Controllers\Admin\Products\ProductController;
use Modules\Wholesale\app\Http\Controllers\Admin\Products\RestockController;
use Modules\Wholesale\app\Http\Controllers\Admin\Products\VendorProductController;
use Modules\Wholesale\app\Http\Controllers\Admin\SubCategoryController;
use Modules\Wholesale\app\Http\Controllers\Admin\SubSubCategoryController;
use Modules\Wholesale\app\Http\Controllers\Admin\VendorController;
use Modules\Wholesale\app\Models\Campaign;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\InspectsMergedCells;
use Tests\Feature\Concerns\RecordsInlineExports;
use Tests\TestCase;

class WholesaleAdminListExportTest extends TestCase
{
    use DatabaseTransactions;
    use InspectsMergedCells;
    use InteractsWithApiTestEnvironment;
    use RecordsInlineExports;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    public static function exports(): array
    {
        return [
            'brand' => [AdminListExports::BRAND],
            'category' => [AdminListExports::CATEGORY],
            'sub category' => [AdminListExports::SUB_CATEGORY],
            'sub sub category' => [AdminListExports::SUB_SUB_CATEGORY],
            'coupon' => [AdminListExports::COUPON],
            'vendor orders' => [AdminListExports::VENDOR_ORDERS],
            'customer orders' => [AdminListExports::CUSTOMER_ORDERS],
            'orders' => [AdminListExports::ORDER],
            'campaign' => [AdminListExports::CAMPAIGN],
            'campaign shops' => [AdminListExports::CAMPAIGN_SHOPS],
            'in house products' => [AdminListExports::IN_HOUSE_PRODUCTS],
            'vendor products' => [AdminListExports::VENDOR_PRODUCTS],
            'restock requests' => [AdminListExports::RESTOCK_REQUESTS],
        ];
    }

    public static function inlineFileNames(): array
    {
        return [
            'brand' => [AdminListExports::BRAND, 'Wholesale-brand-list.xlsx'],
            'category' => [AdminListExports::CATEGORY, 'wholesale-category-list.xlsx'],
            'sub category' => [AdminListExports::SUB_CATEGORY, 'wholesale-sub-category-list.xlsx'],
            'sub sub category' => [AdminListExports::SUB_SUB_CATEGORY, 'wholesale-sub-sub-category-list.xlsx'],
            'coupon' => [AdminListExports::COUPON, 'Wholesale-coupon-list.xlsx'],
            'vendor orders' => [AdminListExports::VENDOR_ORDERS, 'wholesale-vendor-order-list.xlsx'],
            'customer orders' => [AdminListExports::CUSTOMER_ORDERS, 'wholesale-customer-order-list.xlsx'],
            'orders' => [AdminListExports::ORDER, 'Wholesale-orders.xlsx'],
            'campaign' => [AdminListExports::CAMPAIGN, 'wholesale-campaign-list.xlsx'],
            'campaign shops' => [AdminListExports::CAMPAIGN_SHOPS, 'wholesale-campaign-shop-list.xlsx'],
            'in house products' => [AdminListExports::IN_HOUSE_PRODUCTS, 'wholesale-in-house-product-list.xlsx'],
            'vendor products' => [AdminListExports::VENDOR_PRODUCTS, 'wholesale-vendor-product-list-'.ProductWholesaleService::REQUEST_STATE_APPROVED.'.xlsx'],
            'restock requests' => [AdminListExports::RESTOCK_REQUESTS, 'wholesale-in-house-restock-request-list.xlsx'],
        ];
    }

    #[DataProvider('inlineFileNames')]
    public function test_inline_download_keeps_the_original_file_name(string $report, string $fileName): void
    {
        Excel::fake();

        $this->callExport(report: $report);

        Excel::assertDownloaded($fileName);
    }

    #[DataProvider('exports')]
    public function test_the_downloaded_file_has_no_overlapping_merged_cells(string $report): void
    {
        $response = $this->callExport(report: $report);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame([], $this->getOverlappingMergedRanges(path: $response->getFile()->getPathname()));
    }

    #[DataProvider('exports')]
    public function test_export_above_the_old_queue_threshold_still_downloads_inline(string $report): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => -1]);

        $response = $this->callExport(report: $report);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('exports')]
    public function test_the_queued_worker_builds_the_stored_export(string $report): void
    {
        $admin = $this->actingAdmin();
        $this->recordInlineExports();

        $this->callExport(report: $report);
        $export = $this->runQueuedExport(report: $report, ownerId: $admin->id);
        $expectedRowCount = (int) (new AdminListExports)->reports()[$report]['count'](json_decode(json_encode($export->parameters), true));

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        $this->assertTrue(Storage::disk($export->disk)->exists($export->path));
        $this->assertSame($expectedRowCount, (int) $export->row_count);
    }

    public function test_an_export_stored_before_the_file_name_change_keeps_its_stored_name(): void
    {
        $admin = $this->actingAdmin();
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => $admin->id,
            'business_module' => BusinessModule::WHOLESALE,
            'report' => AdminListExports::VENDOR_PRODUCTS,
            'title' => 'Old shape report',
            'file_name' => $service->buildFileName(report: AdminListExports::VENDOR_PRODUCTS, extension: 'xlsx'),
            'parameters' => ['search' => null],
            'parameters_hash' => hash('sha256', 'wholesale-list-old-shape'.$admin->id),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_COMPLETED])->saveQuietly();

        $this->assertSame($export->file_name, $service->downloadName(export: $export));
    }

    public function test_export_parameters_hold_resolved_filters_and_no_page(): void
    {
        Excel::fake();
        $this->actingAdmin();
        $this->recordInlineExports();
        $seller = $this->requireFixture(Seller::query()->orderBy('id')->first(), 'seller');

        app(VendorController::class)->exportOrderList(Request::create('/', 'GET', ['searchValue' => '', 'page' => 3]), (string) $seller->id);
        $parameters = $this->lastInlineExport(report: AdminListExports::VENDOR_ORDERS)['parameters'];

        $this->assertArrayNotHasKey('page', $parameters);
        $this->assertSame((int) $seller->id, $parameters['seller_id']);
        $this->assertSame((int) $seller->id, $parameters['filters']['seller_id']);
    }

    public function test_the_order_export_builds_from_normalised_filters_and_criteria(): void
    {
        Excel::fake();
        $this->actingAdmin();
        $this->recordInlineExports();
        $request = Request::create('/', 'GET', [
            'searchValue' => 'x',
            'page' => 2,
            'order_current_status' => ['pending', 'confirmed'],
            'payment_status' => ['unpaid', 'paid'],
            'sort' => 'bogus',
        ]);

        app(OrderController::class)->exportList($request, 'all');
        $parameters = $this->lastInlineExport(report: AdminListExports::ORDER)['parameters'];

        $this->assertSame(['criteria', 'filters', 'searchValue', 'sort_by', 'status'], collect($parameters)->sortKeys()->keys()->all());
        $this->assertSame('all', $parameters['status']);
        $this->assertSame(['confirmed', 'pending'], $parameters['filters']['order_status']);
        $this->assertSame(['paid', 'unpaid'], $parameters['filters']['payment_status']);
        $this->assertCount(9, $parameters['criteria']);
    }

    public function test_report_keys_are_prefixed_and_unique_across_registries(): void
    {
        $keys = array_keys((new AdminListExports)->reports());

        $this->assertCount(13, $keys);

        foreach ($keys as $key) {
            $this->assertStringStartsWith(AdminListExports::REPORT_PREFIX, $key);
        }

        $this->assertArrayHasKey(AdminListExports::BRAND, app(ReportExportService::class)->registeredReports());
    }

    private function actingAdmin(): Admin
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function runQueuedExport(string $report, int $ownerId): Model
    {
        $reportExportService = app(ReportExportService::class);
        $export = $this->storeQueuedExport(ownerType: ReportExportService::OWNER_ADMIN, ownerId: $ownerId, report: $report, parameters: $this->lastInlineExport(report: $report)['parameters']);

        (new GenerateReportExportJob(exportId: $export->id))->handle($reportExportService);

        return $reportExportService->find(id: $export->id);
    }

    private function callExport(string $report): mixed
    {
        $this->actingAdmin();
        $request = Request::create('/', 'GET', ['searchValue' => '']);

        return match ($report) {
            AdminListExports::BRAND => app(BrandController::class)->exportList($request),
            AdminListExports::CATEGORY => app(CategoryController::class)->getExportList($request),
            AdminListExports::SUB_CATEGORY => app(SubCategoryController::class)->getExportList($request),
            AdminListExports::SUB_SUB_CATEGORY => app(SubSubCategoryController::class)->getExportList($request),
            AdminListExports::COUPON => app(CouponController::class)->exportList($request),
            AdminListExports::VENDOR_ORDERS => app(VendorController::class)->exportOrderList(
                $request,
                $this->requireFixture(Seller::query()->orderBy('id')->first(), 'seller')->id,
            ),
            AdminListExports::CUSTOMER_ORDERS => app(CustomerController::class)->exportOrderList(
                $request,
                (string) $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer')->id,
            ),
            AdminListExports::ORDER => app(OrderController::class)->exportList($request, 'all'),
            AdminListExports::CAMPAIGN => app(CampaignController::class)->exportList($request),
            AdminListExports::CAMPAIGN_SHOPS => app(CampaignController::class)->exportShopList(
                $request,
                $this->requireFixture(Campaign::query()->orderBy('id')->first(), 'campaign')->id,
            ),
            AdminListExports::IN_HOUSE_PRODUCTS => app(ProductController::class)->exportList($request),
            AdminListExports::VENDOR_PRODUCTS => app(VendorProductController::class)->exportList(
                $request,
                ProductWholesaleService::REQUEST_STATE_APPROVED,
            ),
            AdminListExports::RESTOCK_REQUESTS => app(RestockController::class)->exportList($request),
        };
    }
}
