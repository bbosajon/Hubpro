<?php

namespace Tests\Feature\Concerns;

use App\Models\ReportExport;
use App\Services\New\ReportExportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait RecordsInlineExports
{
    private ?ReportExportService $inlineExportRecorder = null;

    private function recordInlineExports(): void
    {
        $this->inlineExportRecorder = new class(reportExport: app(ReportExport::class)) extends ReportExportService
        {
            public array $downloads = [];

            public function downloadFileName(string $report, array $parameters, string $extension): string
            {
                $this->downloads[] = ['report' => $report, 'parameters' => $parameters, 'extension' => $extension];

                return parent::downloadFileName(report: $report, parameters: $parameters, extension: $extension);
            }
        };

        $this->app->instance(ReportExportService::class, $this->inlineExportRecorder);
    }

    private function inlineExportsOf(string $report): array
    {
        Assert::assertNotNull($this->inlineExportRecorder, 'Call recordInlineExports() before exporting');

        $downloads = array_values(array_filter(
            $this->inlineExportRecorder->downloads,
            fn (array $download): bool => $download['report'] === $report,
        ));

        Assert::assertNotSame([], $downloads, 'No inline download was produced for ['.$report.']');

        return array_map(
            fn (array $download): array => ['parameters' => json_decode(json_encode($download['parameters']), true)] + $download,
            $downloads,
        );
    }

    private function lastInlineExport(string $report): array
    {
        $downloads = $this->inlineExportsOf(report: $report);

        return end($downloads);
    }

    private function downloadedSheetRows(BinaryFileResponse $response): array
    {
        return IOFactory::load($response->getFile()->getPathname())->getActiveSheet()->toArray();
    }

    private function storeQueuedExport(string $ownerType, int $ownerId, string $report, array $parameters, string $extension = 'xlsx'): ReportExport
    {
        $service = app(ReportExportService::class);

        return $service->create(data: [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'business_module' => $service->businessModuleFor(report: $report, parameters: $parameters),
            'report' => $report,
            'title' => $report,
            'file_name' => $service->buildFileName(report: $report, extension: $extension),
            'parameters' => $parameters,
            'parameters_hash' => $service->parametersHash(parameters: $parameters, extension: $extension),
        ]);
    }
}
