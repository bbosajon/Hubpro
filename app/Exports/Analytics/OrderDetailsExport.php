<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class OrderDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Order overview report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Order details'),
            'headers' => [
                translate('Order ID'),
                translate('Order date'),
                translate('Customer'),
                translate('Vendor'),
                translate('Module'),
                translate('Order status'),
                translate('Order amount'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['id'],
                $row['date'],
                $row['customer'],
                $row['store'],
                $row['module_label'],
                $row['status_label'],
                $row['amount'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
