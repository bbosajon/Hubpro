<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class VendorProductDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters, private readonly bool $isAuctionReport = false, private readonly bool $hasModuleColumn = false)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Product overview report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Product details'),
            'headers' => [
                translate('Product'),
                ...($this->hasModuleColumn ? [translate('Module')] : []),
                translate('Category'),
                translate('Type'),
                translate('Price'),
                ...($this->isAuctionReport ? [] : [translate('Stock')]),
                translate('Units sold'),
                translate('Sales'),
                ...($this->isAuctionReport ? [] : [translate('Rating')]),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['name'],
                ...($this->hasModuleColumn ? [$row['module'] ?? '—'] : []),
                $row['category'],
                $row['type'],
                $row['price'],
                ...($this->isAuctionReport ? [] : [$row['stock']]),
                $row['units'],
                $row['sales'],
                ...($this->isAuctionReport ? [] : [$row['rating']]),
                $row['status']['label'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
