<?php

namespace App\Exports\Analytics;

use App\Traits\AnalyticsExportSheetTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;

class ExpenseDetailsExport implements FromView, ShouldAutoSize, WithEvents
{
    use AnalyticsExportSheetTrait;

    private readonly array $sections;

    public function __construct(private readonly array $rows, private readonly array $filters)
    {
        $this->sections = [$this->detailSection()];
    }

    public function view(): View
    {
        return $this->reportSheetView(title: translate('Expense report'), filters: $this->filters, sections: $this->sections);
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
            'title' => translate('Expense details'),
            'headers' => [
                translate('Order ID'),
                translate('Date'),
                translate('Module'),
                translate('Order amount'),
                translate('Expense type'),
                translate('Coupon'),
                translate('Expense %'),
                translate('Expense'),
            ],
            'rows' => array_map(fn (array $row): array => [
                $row['order_id'],
                $row['date'],
                $row['module_label'],
                $row['order_amount'],
                implode(', ', array_column($row['types'], 'label')),
                $row['coupon_code'] ?? '—',
                $row['expense_share'].'%',
                $row['expense'],
            ], $this->rows),
            'total' => null,
        ];
    }
}
