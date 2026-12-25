<?php

namespace Tests\Feature\Exports;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Services\New\ReportExportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Modules\Wholesale\app\Exports\Queued\AdminReportExports;
use Modules\Wholesale\app\Services\OrderReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WholesaleAdminReportExportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    #[DataProvider('oldShapeFileNameReports')]
    public function test_an_export_stored_before_the_file_name_change_keeps_its_stored_name(string $report): void
    {
        $admin = $this->actingAdmin();
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => $admin->id,
            'business_module' => BusinessModule::WHOLESALE,
            'report' => $report,
            'title' => 'Old shape report',
            'file_name' => $service->buildFileName(report: $report, extension: 'xlsx'),
            'parameters' => ['search' => null],
            'parameters_hash' => hash('sha256', $report.$admin->id.'old-shape'),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_COMPLETED])->saveQuietly();

        $this->assertSame($export->file_name, $service->downloadName(export: $export));
    }

    public static function oldShapeFileNameReports(): array
    {
        return [
            'admin tax details' => [AdminReportExports::ADMIN_TAX_DETAILS],
            'vendor tax details' => [AdminReportExports::VENDOR_TAX_DETAILS],
        ];
    }

    public function test_identical_requests_store_identical_parameters(): void
    {
        $first = AdminReportExports::periodParameters(dateType: OrderReportService::DATE_TYPE_THIS_MONTH, from: null, to: null);
        $second = AdminReportExports::periodParameters(dateType: OrderReportService::DATE_TYPE_THIS_MONTH, from: null, to: null);

        $this->assertSame($first, $second);
        $this->assertSame(['date_type', 'asOf', 'from', 'to'], array_keys($first));
    }

    public function test_a_custom_period_keeps_its_own_dates_and_no_anchor(): void
    {
        $parameters = AdminReportExports::periodParameters(dateType: OrderReportService::DATE_TYPE_CUSTOM, from: '2026-02-01', to: '2026-02-10');

        $this->assertNull($parameters['asOf']);
        $this->assertSame('2026-02-01', $parameters['from']);
        $this->assertSame('2026-02-10', $parameters['to']);
    }

    public function test_every_wholesale_admin_report_is_registered_once_with_the_wholesale_prefix(): void
    {
        $reports = (new AdminReportExports)->reports();

        $this->assertCount(15, $reports);

        foreach ($reports as $key => $definition) {
            $this->assertStringStartsWith('wholesale-admin-report-', $key);
            $this->assertSame(BusinessModule::WHOLESALE, $definition['module']);
            $this->assertIsCallable($definition['count']);
            $this->assertIsCallable($definition['build']);
        }

        $registered = app(ReportExportService::class)->registeredReports();

        foreach (array_keys($reports) as $key) {
            $this->assertArrayHasKey($key, $registered);
        }
    }

    private function actingAdmin(): Admin
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $this->actingAs($admin, 'admin');

        return $admin;
    }
}
