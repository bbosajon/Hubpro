<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class DiscountDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Discount performance report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Discount details'),
            'headers' => [
                translate('Product'),
                translate('Discount type'),
                translate('Sales'),
                translate('Orders'),
                translate('Per unit discount'),
                translate('Discount value'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['name'],
                $row['type_label'],
                $row['sales'],
                $row['orders'],
                $row['per_unit_discount'],
                $row['discount'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
