<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class LedgerTransactionsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters, private readonly string $currencySymbol)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Transaction report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('All transactions'),
            'headers' => [
                translate('Date'),
                translate('Journal'),
                translate('Category'),
                translate('Type'),
                translate('Reference'),
                translate('Transaction ID'),
                translate('Payment method'),
                translate('Module'),
                translate('Who is affected'),
                translate('Entries'),
                translate('Amount').' ('.$this->currencySymbol.')',
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['date'],
                $row['number'],
                $row['category'],
                $row['type'],
                $row['reference']['label'],
                $row['transaction_ref'],
                $row['payment_method'],
                $row['module_label'],
                $row['effects_text'],
                $row['entries_text'],
                $row['amount_value'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
