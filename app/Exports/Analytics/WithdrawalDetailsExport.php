<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class WithdrawalDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Withdrawal report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Withdrawal requests'),
            'headers' => [
                translate('Request ID'),
                translate('Requested on'),
                translate('Method'),
                translate('Amount'),
                translate('Updated on'),
                translate('Admin note'),
                translate('Status'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['id'],
                $row['requested_on'],
                $row['method'],
                $row['amount'],
                $row['updated_on'],
                $row['note'],
                $row['status'][1],
            ], $this->rows),
            'total' => null,
        ];
    }
}
