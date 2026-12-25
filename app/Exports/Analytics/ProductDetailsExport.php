<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class ProductDetailsExport implements FromView, ShouldAutoSize, WithEvents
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
                translate('Ownership'),
                translate('Vendor'),
                translate('Category'),
                translate('Brand'),
                translate('Sales'),
                translate('Orders'),
                ...($this->isAuctionReport ? [] : [translate('Stock')]),
                $this->isAuctionReport ? translate('Saved') : translate('Wishlist'),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['name'],
                ...($this->hasModuleColumn ? [$row['module'] ?? '—'] : []),
                $row['owner_label'],
                $row['store'],
                $row['category'],
                $row['brand'],
                $row['sales'],
                $row['orders'],
                ...($this->isAuctionReport ? [] : [$row['stock']]),
                $row['wishlist'],
                $row['status']['label'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
