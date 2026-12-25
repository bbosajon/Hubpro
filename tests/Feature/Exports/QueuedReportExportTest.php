<?php

namespace Tests\Feature\Exports;

use App\Jobs\GenerateReportExportJob;
use App\Jobs\GenerateSiteMapJob;
use App\Models\ReportExport;
use App\Services\New\ReportExportService;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class QueuedReportExportTest extends TestCase
{
    use DatabaseTransactions;

    private const REPORT = 'test-queued-report';

    private const FAILING_REPORT = 'test-failing-report';

    private const QUEUED_BUILD_REPORT = 'test-queued-build-report';

    private const NAMED_REPORT = 'test-named-report';

    private const CALLABLE_NAMED_REPORT = 'test-callable-named-report';

    private const UNNAMED_PATTERN = '/^test-queued-report-\d{8}-\d{6}-[a-z0-9]{6}\.xlsx$/';

    private const OWNER_ID = 990001;

    private int $rowCount = 10;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local', 'exports.queue_threshold' => 5]);

        $this->app->instance('test.report-export-registry', $this->fakeRegistry());
        $this->app->tag(['test.report-export-registry'], ReportExportService::REGISTRY_TAG);
    }

    #[Test]
    public function inline_download_uses_a_fixed_file_name_from_the_definition(): void
    {
        $response = $this->downloadOrQueueExport(report: self::NAMED_REPORT);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame('Named report.xlsx', $this->downloadedFileName(response: $response));
    }

    #[Test]
    public function inline_download_resolves_a_callable_file_name_with_the_parameters(): void
    {
        $response = $this->downloadOrQueueExport(report: self::CALLABLE_NAMED_REPORT);

        $this->assertSame('Sales from 2026-01-01.xlsx', $this->downloadedFileName(response: $response));
    }

    #[Test]
    public function inline_download_without_a_file_name_keeps_the_generated_name(): void
    {
        $response = $this->downloadOrQueueExport();

        $this->assertMatchesRegularExpression(self::UNNAMED_PATTERN, $this->downloadedFileName(response: $response));
    }

    #[Test]
    public function stored_export_keeps_a_unique_file_but_downloads_under_the_defined_name(): void
    {
        $export = $this->createExport(report: self::CALLABLE_NAMED_REPORT, parameters: ['from' => '2026-01-01', 'search' => 'abc']);

        $this->assertMatchesRegularExpression('/^test-callable-named-report-\d{8}-\d{6}-[a-z0-9]{6}\.xlsx$/', $export->file_name);
        $this->assertStringEndsWith('/'.$export->file_name, $export->path);
        $this->assertSame('Sales from 2026-01-01.xlsx', app(ReportExportService::class)->downloadName(export: $export));
    }

    #[Test]
    public function download_name_falls_back_to_the_stored_name_without_a_definition_file_name(): void
    {
        $service = app(ReportExportService::class);
        $withoutFileName = $this->createExport(report: self::REPORT);
        $unregistered = $this->createExport(report: 'test-unregistered-report');

        $this->assertSame($withoutFileName->file_name, $service->downloadName(export: $withoutFileName));
        $this->assertSame($unregistered->file_name, $service->downloadName(export: $unregistered));
    }

    #[Test]
    public function defined_file_name_is_sanitized_and_keeps_unicode_letters(): void
    {
        $service = app(ReportExportService::class);

        $this->assertSame(
            'evilname report.csv',
            $service->downloadFileName(report: self::CALLABLE_NAMED_REPORT, parameters: ['name' => "../evil\\na:me\t report\x00"], extension: 'csv'),
        );
        $this->assertSame(
            'রিপোর্ট - ২০২৬.v2.xlsx',
            $service->downloadFileName(report: self::CALLABLE_NAMED_REPORT, parameters: ['name' => 'রিপোর্ট - ২০২৬.v2'], extension: 'xlsx'),
        );
        $this->assertMatchesRegularExpression(
            '/^test-callable-named-report-\d{8}-\d{6}-[a-z0-9]{6}\.xlsx$/',
            $service->downloadFileName(report: self::CALLABLE_NAMED_REPORT, parameters: ['name' => '/../'], extension: 'xlsx'),
        );
    }

    #[Test]
    public function export_above_the_old_queue_threshold_still_downloads_inline(): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => -1]);
        $this->rowCount = 1000;

        $response = $this->downloadOrQueueExport();

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame(0, ReportExport::query()->where('report', self::REPORT)->count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function parameters_hash_differs_by_locale(): void
    {
        $service = app(ReportExportService::class);

        $this->assertNotSame(
            $service->parametersHash(parameters: ['from' => '2026-01-01'], extension: 'xlsx', locale: 'en'),
            $service->parametersHash(parameters: ['from' => '2026-01-01'], extension: 'xlsx', locale: 'bd'),
        );
    }

    #[Test]
    public function report_keys_are_unique_across_every_tagged_registry(): void
    {
        $keys = [];

        foreach (app()->tagged(ReportExportService::REGISTRY_TAG) as $registry) {
            $keys = array_merge($keys, array_keys($registry->reports()));
        }

        $this->assertSame([], array_values(array_unique(array_diff_assoc($keys, array_unique($keys)))));
    }

    #[Test]
    public function duplicate_report_key_fails_loudly(): void
    {
        $this->app->instance('test.report-export-registry-duplicate', $this->fakeRegistry());
        $this->app->tag(['test.report-export-registry-duplicate'], ReportExportService::REGISTRY_TAG);

        $this->expectException(LogicException::class);

        app(ReportExportService::class)->reportDefinition(report: self::REPORT);
    }

    #[Test]
    public function failed_disk_write_marks_the_export_failed(): void
    {
        $export = $this->createExport(report: self::REPORT);
        Excel::shouldReceive('store')->once()->andReturn(false);

        try {
            app()->call([new GenerateReportExportJob(exportId: $export->id), 'handle']);
            $this->fail('A failed disk write was reported as completed');
        } catch (RuntimeException) {
        }

        $this->assertSame(ReportExportService::STATUS_FAILED, $export->refresh()->status);
    }

    #[Test]
    public function queued_export_build_is_rejected(): void
    {
        Queue::fake();
        $export = $this->createExport(report: self::QUEUED_BUILD_REPORT);

        try {
            app()->call([new GenerateReportExportJob(exportId: $export->id), 'handle']);
            $this->fail('A queued export build was accepted');
        } catch (LogicException) {
        }

        $this->assertSame(ReportExportService::STATUS_FAILED, $export->refresh()->status);
        Queue::assertNothingPushed();
        Storage::disk('local')->assertMissing($export->path);
    }

    #[Test]
    public function completing_never_overwrites_an_export_already_failed(): void
    {
        $export = $this->createExport(report: self::REPORT);
        $export->update(['status' => ReportExportService::STATUS_FAILED, 'failure_reason' => ReportExportService::REASON_TIMED_OUT]);

        $this->assertFalse(app(ReportExportService::class)->markCompleted(id: $export->id, rowCount: 10));
        $this->assertSame(ReportExportService::STATUS_FAILED, $export->refresh()->status);
    }

    #[Test]
    public function stale_queued_window_outlasts_the_longest_wait_on_the_exports_queue(): void
    {
        $sitemapTimeout = (new ReflectionClass(GenerateSiteMapJob::class))->getProperty('timeout')->getDefaultValue();
        $reportTimeout = (new ReflectionClass(GenerateReportExportJob::class))->getProperty('timeout')->getDefaultValue();

        $this->assertGreaterThanOrEqual($sitemapTimeout, ReportExportService::LONGEST_SHARED_QUEUE_JOB_SECONDS);
        $this->assertGreaterThan(($sitemapTimeout + $reportTimeout) / 60, (int) config('exports.stale_queued_minutes'));
    }

    #[Test]
    public function prune_keeps_a_queued_export_that_is_merely_waiting(): void
    {
        $waiting = $this->createExport(report: self::REPORT);
        $waiting->forceFill(['created_at' => now()->subMinutes(20)])->saveQuietly();

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertSame(ReportExportService::STATUS_QUEUED, $waiting->refresh()->status);
    }

    #[Test]
    public function job_marks_the_export_completed_with_row_count_and_file_size(): void
    {
        $export = $this->createExport(report: self::REPORT);

        app()->call([new GenerateReportExportJob(exportId: $export->id), 'handle']);

        $export->refresh();
        $this->assertSame(ReportExportService::STATUS_COMPLETED, $export->status);
        $this->assertSame(10, $export->row_count);
        $this->assertGreaterThan(0, $export->file_size);
        Storage::disk('local')->assertExists($export->path);
    }

    #[Test]
    public function job_exits_when_the_export_is_no_longer_queued(): void
    {
        $export = $this->createExport(report: self::REPORT);
        $export->update(['status' => ReportExportService::STATUS_PROCESSING]);

        app()->call([new GenerateReportExportJob(exportId: $export->id), 'handle']);

        $this->assertSame(ReportExportService::STATUS_PROCESSING, $export->refresh()->status);
        Storage::disk('local')->assertMissing($export->path);
    }

    #[Test]
    public function throwing_build_marks_the_export_failed_with_the_reason(): void
    {
        $export = $this->createExport(report: self::FAILING_REPORT);

        try {
            app()->call([new GenerateReportExportJob(exportId: $export->id), 'handle']);
            $this->fail('The build exception was swallowed');
        } catch (RuntimeException $exception) {
            $this->assertSame('Build exploded', $exception->getMessage());
        }

        $export->refresh();
        $this->assertSame(ReportExportService::STATUS_FAILED, $export->status);
        $this->assertSame(ReportExportService::REASON_BUILD_FAILED, $export->failure_reason);
    }

    #[Test]
    public function prune_removes_expired_rows_and_files_and_fails_stale_ones(): void
    {
        $expired = $this->createExport(report: self::REPORT);
        Storage::disk('local')->put($expired->path, 'old');
        $expired->forceFill(['status' => ReportExportService::STATUS_COMPLETED, 'completed_at' => now()->subDays(8)])->save();

        $missingFile = $this->createExport(report: self::REPORT);
        $missingFile->forceFill(['status' => ReportExportService::STATUS_FAILED, 'updated_at' => now()->subDays(8)])->saveQuietly();

        $fresh = $this->createExport(report: self::REPORT);
        Storage::disk('local')->put($fresh->path, 'new');
        $fresh->forceFill(['status' => ReportExportService::STATUS_COMPLETED, 'completed_at' => now()->subDay()])->save();

        $staleQueued = $this->createExport(report: self::REPORT);
        Storage::disk('local')->put($staleQueued->path, 'partial');
        $staleQueued->forceFill(['created_at' => now()->subMinutes((int) config('exports.stale_queued_minutes') + 1)])->saveQuietly();

        $runningProcessing = $this->createExport(report: self::REPORT);
        $runningProcessing->forceFill(['status' => ReportExportService::STATUS_PROCESSING, 'created_at' => now()->subDays(30), 'updated_at' => now()->subMinutes(10)])->saveQuietly();

        $orphanPath = config('exports.directory').'/orphan.xlsx';
        Storage::disk('local')->put($orphanPath, 'orphan');
        touch(Storage::disk('local')->path($orphanPath), now()->subDays(9)->getTimestamp());

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertNull(ReportExport::query()->find($expired->id));
        Storage::disk('local')->assertMissing($expired->path);
        $this->assertNull(ReportExport::query()->find($missingFile->id));
        Storage::disk('local')->assertExists($fresh->path);
        $this->assertSame(ReportExportService::STATUS_FAILED, $staleQueued->refresh()->status);
        $this->assertSame(ReportExportService::REASON_TIMED_OUT, $staleQueued->failure_reason);
        Storage::disk('local')->assertMissing($staleQueued->path);
        $this->assertSame(ReportExportService::STATUS_PROCESSING, $runningProcessing->refresh()->status);
        Storage::disk('local')->assertMissing($orphanPath);
    }

    private function downloadedFileName(BinaryFileResponse $response): string
    {
        preg_match("/filename\\*=utf-8''([^;]+)/i", (string) $response->headers->get('content-disposition'), $encoded);

        if ($encoded !== []) {
            return rawurldecode($encoded[1]);
        }

        preg_match('/filename="?([^";]+)"?/i', (string) $response->headers->get('content-disposition'), $plain);

        return $plain[1] ?? '';
    }

    private function downloadOrQueueExport(string $report = self::REPORT): BinaryFileResponse
    {
        $producer = new class
        {
            use QueuedExportTrait;

            public function produce(string $report): BinaryFileResponse
            {
                return $this->downloadOrQueueExport(
                    report: $report,
                    parameters: ['from' => '2026-01-01', 'search' => 'abc'],
                    extension: 'xlsx',
                );
            }
        };

        return $producer->produce(report: $report);
    }

    private function createExport(string $report, array $parameters = []): ReportExport
    {
        $service = app(ReportExportService::class);

        return $service->create(data: [
            'owner_type' => ReportExportService::OWNER_ADMIN,
            'owner_id' => self::OWNER_ID,
            'business_module' => 'retail',
            'report' => $report,
            'title' => 'Test report',
            'file_name' => $service->buildFileName(report: $report, extension: 'xlsx'),
            'parameters' => $parameters,
            'parameters_hash' => $service->parametersHash(parameters: $parameters, extension: 'xlsx'),
        ]);
    }

    private function fakeRegistry(): object
    {
        $test = $this;

        return new class($test)
        {
            public function __construct(private readonly QueuedReportExportTest $test) {}

            public function reports(): array
            {
                return [
                    'test-queued-report' => [
                        'title' => 'Test report',
                        'module' => 'retail',
                        'count' => fn (array $parameters): int => $this->test->fakeRowCount(),
                        'build' => fn (array $parameters): object => new class implements FromArray
                        {
                            public function array(): array
                            {
                                return [['id', 'name'], [1, 'Row']];
                            }
                        },
                    ],
                    'test-named-report' => [
                        'title' => 'Named report',
                        'module' => 'retail',
                        'file_name' => 'Named report',
                        'count' => fn (array $parameters): int => $this->test->fakeRowCount(),
                        'build' => fn (array $parameters): object => $this->test->fakeExport(),
                    ],
                    'test-callable-named-report' => [
                        'title' => 'Callable named report',
                        'module' => 'retail',
                        'file_name' => fn (array $parameters): string => $parameters['name'] ?? 'Sales from '.$parameters['from'],
                        'count' => fn (array $parameters): int => $this->test->fakeRowCount(),
                        'build' => fn (array $parameters): object => $this->test->fakeExport(),
                    ],
                    'test-failing-report' => [
                        'title' => 'Failing report',
                        'module' => 'retail',
                        'count' => fn (array $parameters): int => 1,
                        'build' => fn (array $parameters): object => throw new RuntimeException('Build exploded'),
                    ],
                    'test-queued-build-report' => [
                        'title' => 'Queued build report',
                        'module' => 'retail',
                        'count' => fn (array $parameters): int => 1,
                        'build' => fn (array $parameters): object => new class implements FromArray, ShouldQueue
                        {
                            public function array(): array
                            {
                                return [['id'], [1]];
                            }
                        },
                    ],
                ];
            }
        };
    }

    public function fakeExport(): object
    {
        return new class implements FromArray
        {
            public function array(): array
            {
                return [['id', 'name'], [1, 'Row']];
            }
        };
    }

    public function fakeRowCount(): int
    {
        return $this->rowCount;
    }
}
