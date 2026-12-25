<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class VendorOrderDetailsExport implements FromView, ShouldAutoSize, WithEvents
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
                translate('Module'),
                translate('Payment'),
                translate('Delivered by'),
                translate('Order amount'),
                translate('Order status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['id'],
                $row['date'],
                $row['customer'],
                $row['module_label'],
                $row['payment_label'],
                $row['delivered_by'],
                $row['amount'],
                $row['status_label'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
