<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class DisbursementDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(
        private readonly array $rows,
        private readonly array $filters,
        private readonly string $title,
        private readonly string $currencySymbol,
    )
    {
        $this->sections = [$this->detailSection()];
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

    private function detailSection(): array
    {
        return [
            'title' => translate('Disbursement details'),
            'headers' => [
                translate('Disbursement ID'),
                translate('Recipient'),
                translate('Type'),
                translate('Amount').' ('.$this->currencySymbol.')',
                translate('Date'),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['id'],
                $row['recipient'],
                $row['type'],
                $row['amount_value'],
                $row['date'],
                $row['status'][1],
            ], $this->rows),
            'total' => null,
            'has_serial' => false,
        ];
    }
}
