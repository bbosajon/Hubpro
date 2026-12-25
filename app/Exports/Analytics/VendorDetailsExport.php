<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use App\Traits\PhoneTextCellTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class VendorDetailsExport extends DefaultValueBinder implements FromView, ShouldAutoSize, WithCustomValueBinder, WithEvents
{
    use AnalyticsExportSheetTrait;
    use PhoneTextCellTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Vendor report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Vendor details'),
            'headers' => [
                translate('Vendor'),
                translate('Store'),
                translate('Email'),
                translate('Phone'),
                translate('Status'),
                translate('Join date'),
                translate('Total sales'),
                translate('Last order'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['name'],
                $row['store'],
                $row['email'],
                $row['phone'],
                $row['status'][1],
                $row['joined'],
                $row['sales'],
                $row['last_order'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
