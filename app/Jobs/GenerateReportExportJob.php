<?php

namespace App\Jobs;

use App\Services\New\ReportExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use LogicException;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Throwable;

class GenerateReportExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CONNECTION = 'database_exports';

    public const QUEUE = 'exports';

    private const STORE_FAILED_CODE = 1001;

    public int $tries = 1;

    public int $timeout = ReportExportService::PROCESSING_TIMEOUT_SECONDS;

    public function __construct(public readonly int $exportId)
    {
        $this->onConnection(self::CONNECTION);
        $this->onQueue(self::QUEUE);
        $this->afterCommit();
    }

    public function handle(ReportExportService $reportExportService): void
    {
        $export = $reportExportService->find(id: $this->exportId);

        if ($export === null || ! $reportExportService->markProcessing(id: $export->id)) {
            return;
        }

        $definition = $reportExportService->reportDefinition(report: $export->report);

        if ($definition === null) {
            $reportExportService->markFailed(id: $export->id, reason: ReportExportService::REASON_UNKNOWN_REPORT);

            return;
        }

        try {
            $rowCount = useContentLanguage(
                code: $export->locale,
                callback: fn (): int => $this->buildAndStore(export: $export, definition: $definition),
            );

            $reportExportService->markCompleted(id: $export->id, rowCount: $rowCount);
        } catch (Throwable $exception) {
            $this->logFailure(exception: $exception, report: $export->report);
            $reportExportService->markFailed(id: $export->id, reason: $this->failureReason(exception: $exception));

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        $this->logFailure(exception: $exception, report: null);
        app(ReportExportService::class)->markFailed(id: $this->exportId, reason: $this->failureReason(exception: $exception));
    }

    private function failureReason(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof MaxAttemptsExceededException => ReportExportService::REASON_TIMED_OUT,
            $exception->getCode() === self::STORE_FAILED_CODE => ReportExportService::REASON_STORE_FAILED,
            default => ReportExportService::REASON_BUILD_FAILED,
        };
    }

    private function logFailure(Throwable $exception, ?string $report): void
    {
        Log::error('Report export failed', [
            'export_id' => $this->exportId,
            'report' => $report,
            'exception' => $exception,
        ]);
    }

    private function buildAndStore(Model $export, array $definition): int
    {
        $parameters = $export->parameters ?? [];
        $rowCount = (int) $definition['count']($parameters);
        $build = $definition['build']($parameters);

        if ($build instanceof ShouldQueue) {
            throw new LogicException('Report export ['.$export->report.'] must build synchronously');
        }

        if (Excel::store($build, $export->path, $export->disk) !== true) {
            throw new RuntimeException('The export file could not be written', self::STORE_FAILED_CODE);
        }

        return $rowCount;
    }
}
