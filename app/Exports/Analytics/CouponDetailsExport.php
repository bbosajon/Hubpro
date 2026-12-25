<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class CouponDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Coupon performance report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Coupon details'),
            'headers' => [
                translate('Coupon code'),
                translate('Title'),
                translate('Module'),
                translate('Orders'),
                translate('Sales'),
                translate('Discount value'),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['code'],
                $row['title'],
                $row['module_label'],
                $row['orders'],
                $row['sales'],
                $row['discount'],
                $row['status'][1],
            ], $this->rows),
            'total' => null,
        ];
    }
}
