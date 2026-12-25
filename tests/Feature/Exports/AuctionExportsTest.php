<?php

namespace Tests\Feature\Exports;

use App\Jobs\GenerateReportExportJob;
use App\Models\Admin;
use App\Models\ReportExport;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\ReportExportService;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Exports\Queued\Exports;
use Modules\Auction\app\Http\Controllers\Admin\BrandController;
use Modules\Auction\app\Http\Controllers\Admin\CategoryController;
use Modules\Auction\app\Http\Controllers\Admin\CustomerController;
use Modules\Auction\app\Http\Controllers\Admin\Products\OfflinePaymentVerifyController;
use Modules\Auction\app\Http\Controllers\Admin\Products\ProductController;
use Modules\Auction\app\Http\Controllers\Admin\Reports\CustomerVatReportController;
use Modules\Auction\app\Http\Controllers\Admin\Reports\VatTaxReportController;
use Modules\Auction\app\Http\Controllers\Admin\VendorController;
use Modules\Auction\app\Http\Controllers\Admin\WithdrawController;
use Modules\Auction\app\Http\Controllers\Vendor\Reports\SalesReportController;
use Modules\Auction\app\Http\Controllers\Vendor\Reports\TransactionController;
use Modules\Auction\app\Http\Controllers\Vendor\Reports\VatReportController;
use Modules\Auction\app\Http\Requests\Admin\Report\CustomerTax\FilterRequest as CustomerTaxFilterRequest;
use Modules\Auction\app\Http\Requests\Admin\Report\Tax\DetailsRequest;
use Modules\Auction\app\Http\Requests\Shared\Report\SalesFilterRequest;
use Modules\Auction\app\Http\Requests\Vendor\Report\VatReportRequest;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\SalesReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\RecordsInlineExports;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class AuctionExportsTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as beginExportTestTransaction;
    }
    use InteractsWithApiTestEnvironment;
    use RecordsInlineExports;
    use RunsMigrationSteps;

    private const ABOVE_THRESHOLD = -1;

    private const ADMIN = 'admin';

    private const SELLER = 'seller';

    private const MIGRATION = 'Modules/Auction/database/migrations/2026_10_25_130100_move_auction_report_exports_to_report_exports.php';

    private const LEGACY_TABLE_MIGRATION = 'Modules/Auction/database/migrations/2026_09_15_090000_create_auction_report_exports_table.php';

    private const LEGACY_TABLE = 'auction_report_exports';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    public function beginDatabaseTransaction(): void
    {
        $createsLegacyTable = ! Schema::hasTable(self::LEGACY_TABLE);

        if ($createsLegacyTable) {
            $this->runMigrationStep(migrationPath: self::LEGACY_TABLE_MIGRATION, step: 'up');
            $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'addLocaleColumn');
        }

        $this->beginExportTestTransaction();

        if ($createsLegacyTable) {
            $this->beforeApplicationDestroyed(fn () => Schema::dropIfExists(self::LEGACY_TABLE));
        }
    }

    public static function endpoints(): array
    {
        $taxQuery = ['date_range_type' => 'this_fiscal_year', 'calculate_tax_on' => 'all_source'];

        return [
            'brands' => [Exports::BRAND_LIST, self::ADMIN, BrandController::class, 'exportList', Request::class, [], [], 'auction-brand-list.xlsx'],
            'categories' => [Exports::CATEGORY_LIST, self::ADMIN, CategoryController::class, 'getExportList', Request::class, [], [], 'auction-category-list.xlsx'],
            'customer created auctions' => [Exports::CUSTOMER_AUCTION_LIST, self::ADMIN, CustomerController::class, 'exportAuctionList', Request::class, [], ['{customer}'], 'customer-created-auction-list.xlsx'],
            'customer bidding auctions' => [Exports::CUSTOMER_AUCTION_LIST, self::ADMIN, CustomerController::class, 'exportAuctionList', Request::class, ['auction_list' => 'bidding'], ['{customer}'], 'customer-bidding-auction-list.xlsx'],
            'vendor auctions' => [Exports::VENDOR_AUCTION_LIST, self::ADMIN, VendorController::class, 'exportAuctionList', Request::class, [], ['{seller}'], 'vendor-auction-list.xlsx'],
            'vendor withdraws' => [Exports::WITHDRAW_LIST, self::ADMIN, WithdrawController::class, 'exportList', Request::class, [], [], 'Vendor-auction-withdraw-list.xlsx'],
            'customer withdraws' => [Exports::WITHDRAW_LIST, self::ADMIN, WithdrawController::class, 'exportCustomerList', Request::class, [], [], 'Customer-auction-withdraw-list.xlsx'],
            'entry fee payments' => [Exports::ENTRY_FEE_PAYMENT_LIST, self::ADMIN, OfflinePaymentVerifyController::class, 'exportList', Request::class, [], [], 'entry-fee-payments-offline-pending.xlsx'],
            'products' => [Exports::PRODUCT_LIST, self::ADMIN, ProductController::class, 'exportList', Request::class, [], ['inhouse', 'all'], 'Inhouse-auction-product-list.xlsx'],
            'customer vat summary' => [Exports::CUSTOMER_VAT_SUMMARY, self::ADMIN, CustomerVatReportController::class, 'customerWiseTaxExport', CustomerTaxFilterRequest::class, [], [], 'CustomerWiseVatExport.xlsx'],
            'admin tax details' => [Exports::ADMIN_TAX_DETAILS, self::ADMIN, VatTaxReportController::class, 'adminTaxDetailsExport', DetailsRequest::class, $taxQuery + ['source' => 'admin_commission'], [], 'admin_commission TaxExport.xlsx'],
            'vendor sales report' => [Exports::VENDOR_PANEL_SALES, self::SELLER, SalesReportController::class, 'exportList', SalesFilterRequest::class, [], [], 'auction-sales-report.xlsx'],
            'vendor transactions' => [Exports::VENDOR_PANEL_TRANSACTIONS, self::SELLER, TransactionController::class, 'exportList', Request::class, [], [], 'auction-transaction-history.xlsx'],
            'vendor vat report' => [Exports::VENDOR_PANEL_VAT, self::SELLER, VatReportController::class, 'exportList', VatReportRequest::class, ['export_type' => 'excel'], [], '{shopName}s AuctionVatExport.xlsx'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_export_above_the_old_queue_threshold_still_downloads_inline(string $report, string $guard, string $controller, string $method, string $requestClass, array $query, array $arguments, string $fileName): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => self::ABOVE_THRESHOLD]);
        $owner = $this->actingOwner(guard: $guard);

        $response = $this->callExport($controller, $method, $requestClass, $query, $this->resolveArguments($arguments));

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertDatabaseMissing('report_exports', ['report' => $report, 'owner_id' => $owner->id]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('endpoints')]
    public function test_the_queued_worker_builds_the_stored_export(string $report, string $guard, string $controller, string $method, string $requestClass, array $query, array $arguments, string $fileName): void
    {
        $owner = $this->actingOwner(guard: $guard);
        $this->recordInlineExports();

        $this->callExport($controller, $method, $requestClass, $query, $this->resolveArguments($arguments));

        $reportExportService = app(ReportExportService::class);
        $parameters = $this->lastInlineExport(report: $report)['parameters'];
        $stored = $this->storeQueuedExport(
            ownerType: $guard === self::ADMIN ? ReportExportService::OWNER_ADMIN : ReportExportService::OWNER_VENDOR,
            ownerId: $owner->id,
            report: $report,
            parameters: $parameters,
        );

        (new GenerateReportExportJob(exportId: $stored->id))->handle($reportExportService);

        $export = $reportExportService->find(id: $stored->id);
        $expectedRowCount = (int) (new Exports)->reports()[$report]['count']($parameters);

        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        $this->assertTrue(Storage::disk($export->disk)->exists($export->path));
        $this->assertSame($expectedRowCount, (int) $export->row_count);
    }

    #[DataProvider('endpoints')]
    public function test_inline_download_keeps_the_original_file_name(string $report, string $guard, string $controller, string $method, string $requestClass, array $query, array $arguments, string $fileName): void
    {
        Excel::fake();
        $this->actingOwner(guard: $guard);

        $this->callExport($controller, $method, $requestClass, $query, $this->resolveArguments($arguments));

        $expected = str_contains($fileName, '{shopName}')
            ? str_replace('{shopName}', (string) (app(ShopService::class)->findBy(params: ['seller_id' => auth('seller')->id()])?->name ?? 'auction'), $fileName)
            : $fileName;

        Excel::assertDownloaded($expected);
    }

    public function test_every_auction_report_key_is_unique_across_all_registries_and_prefixed(): void
    {
        $keys = array_keys((new Exports)->reports());
        $registered = app(ReportExportService::class)->registeredReports();

        $this->assertSame(array_unique($keys), $keys);

        foreach ($keys as $key) {
            $this->assertStringStartsWith('auction-', $key);
            $this->assertArrayHasKey($key, $registered);
            $this->assertSame('auction', $registered[$key]['module']);
            $this->assertArrayHasKey('file_name', $registered[$key]);
        }
    }

    public function test_the_migration_copies_legacy_rows_and_moves_their_files(): void
    {
        $admin = $this->actingOwner(guard: self::ADMIN);
        $oldPath = 'auction-exports/legacy-file.xlsx';
        Storage::disk('local')->put($oldPath, 'contents');
        $columns = [
            'admin_id' => $admin->id,
            'title' => 'Legacy',
            'file_name' => 'legacy-file.xlsx',
            'disk' => 'local',
            'path' => $oldPath,
            'row_count' => 7,
            'file_size' => 8,
            'parameters' => json_encode(['date_type' => 'this_month', 'from' => null, 'to' => null, 'search' => null]),
            'locale' => 'en',
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('auction_report_exports')->insert([
            $columns + ['report' => 'inhouse-auction-sales', 'status' => 'completed'],
            array_merge($columns, ['report' => 'vendor-vat-details', 'status' => 'processing', 'file_name' => 'legacy-pending.xlsx', 'path' => null]),
            array_merge($columns, [
                'report' => 'auction-product-list',
                'status' => 'failed',
                'file_name' => 'legacy-products.xlsx',
                'path' => null,
                'parameters' => json_encode(['query' => ['searchValue' => 'lamp'], 'type' => 'inhouse', 'auction_status' => 'all']),
            ]),
            array_merge($columns, [
                'report' => 'vendor-auction-sales',
                'status' => 'failed',
                'file_name' => 'legacy-vendor-sales.xlsx',
                'path' => null,
                'parameters' => json_encode(['date_type' => 'custom_date', 'from' => '2026-01-01', 'to' => '2026-01-31', 'search' => null]),
            ]),
            array_merge($columns, [
                'report' => 'customer-vat-details',
                'status' => 'failed',
                'file_name' => 'legacy-vat.xlsx',
                'path' => null,
                'parameters' => json_encode(['owner_id' => 4, 'owner_label' => 'Jane', 'from' => '2026-01-01 00:00:00', 'to' => '2026-01-31 23:59:59', 'search' => null]),
            ]),
            array_merge($columns, ['report' => 'removed-report', 'status' => 'failed', 'file_name' => 'legacy-removed.xlsx', 'path' => null]),
        ]);
        DB::table('jobs')->insert([
            ['queue' => 'exports', 'payload' => '{"displayName":"Modules\\\\Auction\\\\app\\\\Jobs\\\\GenerateReportExportJob"}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()],
            ['queue' => 'exports', 'payload' => '{"displayName":"App\\\\Jobs\\\\GenerateReportExportJob"}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()],
        ]);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');

        $copied = DB::table('report_exports')->where(['business_module' => 'auction', 'owner_id' => $admin->id, 'file_name' => 'legacy-file.xlsx']);
        $this->assertSame(1, $copied->count());
        $row = $copied->first();
        $this->assertSame(Exports::INHOUSE_SALES, $row->report);
        $this->assertSame('admin', $row->owner_type);
        $this->assertSame('completed', $row->status);
        $this->assertTrue(Storage::disk('local')->exists($row->path));
        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertSame('failed', DB::table('report_exports')->where('file_name', 'legacy-pending.xlsx')->value('status'));
        $this->assertSame(ReportExportService::REASON_LEGACY_UNSUPPORTED, DB::table('report_exports')->where('file_name', 'legacy-pending.xlsx')->value('failure_reason'));

        $salesParameters = json_decode($row->parameters, true);
        $this->assertSame([OwnerType::ADMIN], $salesParameters['owner_types']);
        $this->assertNull($salesParameters['owner_id']);
        $this->assertFalse($salesParameters['delivered_auctions_list_only']);
        $this->assertSame(now()->toDateString(), $salesParameters['as_of']);

        $vendorSales = json_decode(DB::table('report_exports')->where('file_name', 'legacy-vendor-sales.xlsx')->value('parameters'), true);
        $this->assertSame([OwnerType::SELLER, OwnerType::CUSTOMER], $vendorSales['owner_types']);
        $this->assertNull($vendorSales['as_of']);

        $productList = DB::table('report_exports')->where('file_name', 'legacy-products.xlsx')->first();
        $productParameters = json_decode($productList->parameters, true);
        $this->assertSame('inhouse', $productParameters['type']);
        $this->assertSame('lamp', $productParameters['filters']['searchValue']);
        $this->assertSame('failed', $productList->status);

        $vatParameters = json_decode(DB::table('report_exports')->where('file_name', 'legacy-vat.xlsx')->value('parameters'), true);
        $this->assertEqualsCanonicalizing(['from', 'owner_id', 'owner_label', 'search', 'to'], array_keys($vatParameters));

        $unsupported = DB::table('report_exports')->where('file_name', 'legacy-removed.xlsx')->first();
        $this->assertSame(ReportExportService::REASON_LEGACY_UNSUPPORTED, $unsupported->failure_reason);
        $this->assertFalse(app(ReportExportService::class)->isRetryable(export: ReportExport::query()->find($unsupported->id)));
        $this->assertTrue(app(ReportExportService::class)->isRetryable(export: ReportExport::query()->find($productList->id)));

        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Auction%GenerateReportExportJob%')->count());
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%App%GenerateReportExportJob%')->count());

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'down');

        $this->assertSame(0, DB::table('report_exports')->where('file_name', 'legacy-file.xlsx')->count());
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
    }

    public function test_the_tax_details_export_is_not_found_without_a_generated_report(): void
    {
        Queue::fake();
        $this->actingOwner(guard: self::ADMIN);

        $this->expectException(NotFoundHttpException::class);

        $this->callExport(VatTaxReportController::class, 'adminTaxDetailsExport', DetailsRequest::class, ['source' => 'admin_commission'], []);
    }

    public function test_the_registry_rejects_a_parameter_shape_it_does_not_know_with_a_domain_error(): void
    {
        $reports = (new Exports)->reports();

        foreach ([Exports::PRODUCT_LIST, Exports::INHOUSE_SALES, Exports::VENDOR_SALES, Exports::CUSTOMER_VAT_DETAILS, Exports::VENDOR_VAT_DETAILS] as $report) {
            try {
                $reports[$report]['count'](['query' => []]);
                $this->fail($report.' accepted an unknown parameter shape');
            } catch (RuntimeException $exception) {
                $this->assertSame('The export parameters do not match this report', $exception->getMessage());
            }
        }
    }

    public function test_the_migration_maps_legacy_parameters_so_a_retry_can_build(): void
    {
        $admin = $this->actingOwner(guard: self::ADMIN);
        $base = [
            'admin_id' => $admin->id,
            'title' => 'Legacy',
            'disk' => 'local',
            'path' => null,
            'row_count' => 0,
            'file_size' => 0,
            'locale' => 'en',
            'status' => 'failed',
            'completed_at' => null,
            'created_at' => '2026-10-20 10:00:00',
            'updated_at' => '2026-10-20 10:00:00',
        ];
        DB::table('auction_report_exports')->insert([
            $base + ['report' => 'auction-product-list', 'file_name' => 'map-products.xlsx', 'parameters' => json_encode(['query' => ['searchValue' => 'abc'], 'type' => 'inhouse', 'auction_status' => 'all'])],
            $base + ['report' => 'inhouse-auction-sales', 'file_name' => 'map-inhouse.xlsx', 'parameters' => json_encode(['date_type' => 'this_month', 'from' => null, 'to' => null, 'search' => null, 'owner_id' => null])],
            $base + ['report' => 'vendor-auction-sales', 'file_name' => 'map-vendor.xlsx', 'parameters' => json_encode(['date_type' => 'custom_date', 'from' => '2026-01-01', 'to' => '2026-01-31'])],
            $base + ['report' => 'customer-vat-details', 'file_name' => 'map-vat.xlsx', 'parameters' => json_encode(['owner_id' => 5, 'from' => '2026-01-01', 'to' => '2026-01-31'])],
        ]);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');

        $reports = (new Exports)->reports();
        $parameters = fn (string $fileName): array => json_decode(DB::table('report_exports')->where('file_name', $fileName)->value('parameters'), true);

        $products = $parameters('map-products.xlsx');
        $this->assertSame('abc', $products['filters']['searchValue']);
        $this->assertSame('inhouse', $products['filters']['owner_type']);
        $this->assertIsInt($reports[Exports::PRODUCT_LIST]['count']($products));

        $inHouse = $parameters('map-inhouse.xlsx');
        $this->assertSame(['admin'], $inHouse['owner_types']);
        $this->assertSame('2026-10-20', $inHouse['as_of']);
        $this->assertFalse($inHouse['delivered_auctions_list_only']);
        $this->assertIsInt($reports[Exports::INHOUSE_SALES]['count']($inHouse));

        $vendor = $parameters('map-vendor.xlsx');
        $this->assertSame(['seller', 'customer'], $vendor['owner_types']);
        $this->assertNull($vendor['as_of']);
        $this->assertIsInt($reports[Exports::VENDOR_SALES]['count']($vendor));

        $vat = $parameters('map-vat.xlsx');
        $this->assertNull($vat['owner_label']);
        $this->assertIsInt($reports[Exports::CUSTOMER_VAT_DETAILS]['count']($vat));
    }

    public function test_the_migration_keeps_the_row_and_marks_it_store_failed_when_the_file_is_missing(): void
    {
        $admin = $this->actingOwner(guard: self::ADMIN);
        DB::table('auction_report_exports')->insert([
            'admin_id' => $admin->id,
            'title' => 'Legacy',
            'report' => 'inhouse-auction-sales',
            'file_name' => 'missing-file.xlsx',
            'disk' => 'local',
            'path' => 'auction-exports/missing-file.xlsx',
            'status' => 'completed',
            'row_count' => 1,
            'file_size' => 8,
            'parameters' => json_encode(['date_type' => 'this_month']),
            'locale' => 'en',
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');

        $rows = DB::table('report_exports')->where('file_name', 'missing-file.xlsx');
        $this->assertSame(1, $rows->count());
        $this->assertSame(ReportExportService::REASON_STORE_FAILED, $rows->value('failure_reason'));
    }

    public function test_the_migration_deletes_queued_jobs_of_the_retired_auction_export_job(): void
    {
        $retired = ['uuid' => 'a', 'displayName' => 'Modules\\Auction\\app\\Jobs\\GenerateReportExportJob'];
        $kept = ['uuid' => 'b', 'displayName' => 'App\\Jobs\\GenerateReportExportJob'];
        $row = fn (array $payload): array => ['queue' => 'exports', 'payload' => json_encode($payload), 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
        DB::table('jobs')->insert([$row($retired), $row($kept)]);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'moveRowsToReportExports');

        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Modules%GenerateReportExportJob%')->count());
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%App%GenerateReportExportJob%')->count());
    }

    public function test_the_inline_sales_and_product_exports_keep_the_newest_first_order(): void
    {
        $sales = app(SalesReportService::class)
            ->streamExportData(ownerTypes: [OwnerType::ADMIN, OwnerType::SELLER, OwnerType::CUSTOMER])
            ->take(500)
            ->map(fn ($auction): array => [(string) $auction->end_time, (int) $auction->id])
            ->values()
            ->all();
        $products = app(ProductService::class)
            ->streamAdminExport(filters: app(ProductService::class)->getAdminFilters(query: [], type: ProductService::OWNER_INHOUSE, pageStatus: ProductService::PAGE_STATUS_ALL))
            ->take(500)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (count($sales) < 2 || count($products) < 2) {
            $this->markTestSkipped('Needs at least two auction rows to prove the order');
        }

        $sortedSales = $sales;
        usort($sortedSales, fn (array $left, array $right): int => [$right[0], $right[1]] <=> [$left[0], $left[1]]);
        $sortedProducts = $products;
        rsort($sortedProducts);

        $this->assertSame($sortedSales, $sales);
        $this->assertSame($sortedProducts, $products);
    }

    private function actingOwner(string $guard): Model
    {
        $owner = $guard === self::ADMIN
            ? $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin')
            : $this->requireFixture(Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(), 'approved seller with a shop');

        $this->actingAs($owner, $guard);

        return $owner;
    }

    private function resolveArguments(array $arguments): array
    {
        return array_map(fn (mixed $argument): mixed => match ($argument) {
            '{customer}' => $this->requireFixture(User::query()->orderBy('id')->first(), 'customer')->id,
            '{seller}' => (int) Seller::query()->orderBy('id')->value('id'),
            default => $argument,
        }, $arguments);
    }

    private function callExport(string $controller, string $method, string $requestClass, array $query, array $arguments): mixed
    {
        $request = $requestClass::createFrom(Request::create('/', 'GET', $query));

        if ($request instanceof FormRequest) {
            $request->setContainer(app())->setRedirector(app('redirect'));
            $request->validateResolved();
        }

        return app($controller)->{$method}($request, ...$arguments);
    }
}
