<?php

namespace App\Traits;

use App\Services\New\ReportExportService;
use Illuminate\Pagination\Paginator;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait QueuedExportTrait
{
    private function exportExtension(?string $exportType): string
    {
        return $exportType === 'csv' ? 'csv' : 'xlsx';
    }

    private function downloadOrQueueExport(string $report, array $parameters, string $extension): BinaryFileResponse
    {
        $reportExportService = app(ReportExportService::class);
        $definition = $reportExportService->reportDefinition(report: $report);

        abort_if($definition === null, 404);

        Paginator::currentPageResolver(fn (): int => 1);

        return Excel::download(
            $definition['build']($parameters),
            $reportExportService->downloadFileName(report: $report, parameters: $parameters, extension: $extension),
        );
    }
}
