<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class PromotionalDealsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Promotional deals report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Deal details'),
            'headers' => [
                translate('Deal'),
                translate('Deal type'),
                translate('Products'),
                translate('Orders'),
                translate('Units'),
                translate('Customers'),
                translate('Discount'),
                translate('Sales'),
                translate('Sales per discount dollar'),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['title'],
                $row['type_label'],
                $row['products'],
                $row['orders'],
                $row['units'],
                $row['customers'],
                $row['discount'],
                $row['sales'],
                $row['sales_per_discount'],
                $row['status'][1],
            ], $this->rows),
            'total' => null,
        ];
    }
}
