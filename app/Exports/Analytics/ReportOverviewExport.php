<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class ReportOverviewExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private const COLUMN_COUNT = 5;

    private const COMPARISON_COLUMNS = [3, 4];

    private const NOT_APPLICABLE = '—';

    private readonly array $sections;

    public function __construct(private readonly string $title, private readonly array $filters, array $rows)
    {
        $this->sections = [[
            'title' => $title,
            'headers' => [translate('Section'), translate('Metric'), translate('Current period'), translate('Previous period'), translate('Change')],
            'rows' => array_map(fn (array $row): array => $this->filledRow(row: $row), $rows),
            'total' => null,
        ]];
    }

    private function filledRow(array $row): array
    {
        $cells = array_pad(array_map(fn (mixed $cell): string => (string) $cell, $row), self::COLUMN_COUNT, '');

        foreach (self::COMPARISON_COLUMNS as $column) {
            $cells[$column] = $cells[$column] === '' ? self::NOT_APPLICABLE : $cells[$column];
        }

        return $cells;
    }

    public function view(): View
    {
        return $this->reportSheetView(title: $this->title, filters: $this->filters, sections: $this->sections);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $this->styleReportSheet(sheet: $event->sheet->getDelegate(), sections: $this->sections);
            },
        ];
    }
}
