<?php

namespace Tests\Feature\Auction;

use App\Jobs\GenerateReportExportJob;
use App\Models\Admin;
use App\Services\New\ReportExportService;
use App\Traits\QueuedExportTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Auction\app\Exports\Queued\Exports;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReportExportQueueTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    #[Test]
    public function auction_exports_download_inline_through_the_core_trait_without_reaching_the_queue(): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => -1]);
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $this->actingAs($admin, 'admin');

        $producer = new class
        {
            use QueuedExportTrait;

            public function produce(): BinaryFileResponse
            {
                return $this->downloadOrQueueExport(
                    report: Exports::BRAND_LIST,
                    parameters: ['searchValue' => null],
                    extension: 'xlsx',
                );
            }
        };

        $response = $producer->produce();

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        Excel::assertDownloaded('auction-brand-list.xlsx');
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('report_exports', ['report' => Exports::BRAND_LIST, 'owner_id' => $admin->id]);
    }

    #[Test]
    public function a_retried_auction_export_reaches_the_core_job_on_the_exports_connection_and_queue(): void
    {
        Queue::fake();
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $service = app(ReportExportService::class);
        $export = $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => $admin->id,
            'business_module' => $service->businessModuleFor(report: Exports::BRAND_LIST, parameters: []),
            'report' => Exports::BRAND_LIST,
            'title' => 'Auction brands',
            'file_name' => $service->buildFileName(report: Exports::BRAND_LIST, extension: 'xlsx'),
            'parameters' => ['searchValue' => null],
            'parameters_hash' => $service->parametersHash(parameters: ['searchValue' => null], extension: 'xlsx'),
        ]);
        $export->forceFill(['status' => ReportExportService::STATUS_FAILED])->saveQuietly();

        $this->assertTrue($service->retry(id: $export->id, ownerType: ReportExportService::OWNER_ADMIN, ownerId: $admin->id));

        Queue::assertPushed(
            GenerateReportExportJob::class,
            fn (GenerateReportExportJob $job): bool => $job->exportId === $export->id && $job->connection === 'database_exports' && $job->queue === 'exports',
        );
        $this->assertDatabaseHas('report_exports', ['id' => $export->id, 'business_module' => 'auction', 'status' => ReportExportService::STATUS_QUEUED]);
    }
}
