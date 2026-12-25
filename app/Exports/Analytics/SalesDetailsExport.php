<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class SalesDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters, private readonly array $total)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Sales overview report'), filters: $this->filters, sections: $this->sections);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $this->styleReportSheet(sheet: $event->sheet->getDelegate(), sections: $this->sections);
            },
        ];
    }

    private function detailSection(): array
    {
        return [
            'title' => translate('Sales details'),
            'headers' => [
                translate('Product'),
                translate('Store'),
                translate('Module'),
                translate('Category'),
                translate('Brand'),
                translate('Qty sold'),
                translate('Sales amount'),
                translate('Sales date'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['product'],
                $row['store'],
                $row['module_label'],
                $row['category'],
                $row['brand'],
                $row['quantity'],
                $row['amount'],
                $row['date'],
            ], $this->rows),
            'total' => [translate('Total'), '', '', '', '', $this->total['quantity'], $this->total['amount'], ''],
        ];
    }
}
