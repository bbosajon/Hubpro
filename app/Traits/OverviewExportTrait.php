<?php

namespace App\Traits;

use App\Exports\Analytics\ReportOverviewExport;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait OverviewExportTrait
{
    private function downloadOverviewExport(string $title, array $filters, array $rows, string $fileName): BinaryFileResponse
    {
        return Excel::download(new ReportOverviewExport(title: $title, filters: $filters, rows: $rows), $fileName.'-'.now()->format('Y-m-d').'.xlsx');
    }

    private function overviewRow(string $section, string $metric, mixed $current, mixed $previous = '', mixed $change = ''): array
    {
        return [$section, $metric, $current, $previous ?? '', $change ?? ''];
    }

    private function overviewKpiRows(string $section, array $cards): array
    {
        return array_map(fn (array $card): array => $this->overviewRow(
            section: $section,
            metric: (string) $card['label'],
            current: $card['full_value'] ?? $card['title'] ?? $card['value'] ?? '',
            previous: $card['full_previous'] ?? '',
            change: $this->overviewChange(growth: $card['growth'] ?? null),
        ), array_values($cards));
    }

    private function overviewChange(?array $growth): string
    {
        if ($growth === null) {
            return '';
        }

        $sign = match ($growth['direction'] ?? null) {
            'up' => '↑ ',
            'down' => '↓ ',
            default => '',
        };

        return str_ends_with((string) $growth['text'], '%') ? $sign.$growth['text'] : (string) $growth['text'];
    }
}
