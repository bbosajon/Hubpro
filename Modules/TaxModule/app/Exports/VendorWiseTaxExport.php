<?php

namespace Modules\TaxModule\app\Exports;

use App\Traits\ExportRowHeightTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use Modules\TaxModule\app\Traits\VatTaxConfiguration;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class VendorWiseTaxExport implements FromView, ShouldAutoSize, WithColumnWidths, WithEvents, WithStyles
{
    use Exportable;
    use ExportRowHeightTrait;
    use VatTaxConfiguration;

    private const HEADER_ROW = 3;

    private const ROW_HEIGHT = 50;

    private const TAX_LINE_HEIGHT = 18;

    protected $data;

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function view(): View
    {
        return view('taxmodule::6valley.file-exports.vendor-wise-tax-report', [
            'data' => $this->data,
        ]);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 15,
            'B' => 30,
            'C' => 20,
            'D' => 22,
            'E' => 45,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A1:A2')->getFont()->setBold(true);
        $sheet->getStyle('A3:E3')->getFont()->setBold(true)->getColor()->setARGB('FFFFFF');
        $sheet->getStyle('A3:E3')->getFill()->applyFromArray([
            'fillType' => 'solid',
            'rotation' => 0,
            'color' => ['rgb' => '063C93'],
        ]);

        $sheet->setShowGridlines(false);

        return [
            'A1:E'.$this->lastRow() => [
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => '000000'],
                    ],
                ],
                'alignment' => [
                    'wrapText' => true,
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $lastRow = $this->lastRow();

                $event->sheet->getStyle('A1:E1')
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);
                $event->sheet->getStyle('A3:E'.$lastRow)
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);
                $event->sheet->getStyle('A2:E2')
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_LEFT)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->mergeCells('A1:E1');
                $event->sheet->mergeCells('A2:B2');
                $event->sheet->mergeCells('C2:E2');
                $event->sheet->getRowDimension(1)->setRowHeight(30);
                $this->fitRowHeightToContent(sheet: $event->sheet->getDelegate(), row: 2, minimumHeight: 120);
                $event->sheet->getRowDimension(self::HEADER_ROW)->setRowHeight(30);
                $event->sheet->getDefaultRowDimension()->setRowHeight(self::ROW_HEIGHT);

                if ($this->data['shopTaxList']->isEmpty()) {
                    $event->sheet->mergeCells('A4:E4');

                    return;
                }

                foreach ($this->data['shopTaxList']->values() as $index => $shopTaxItem) {
                    $taxLineCount = $shopTaxItem->pluck('orderTaxes')->flatten()->unique(fn ($orderTax): string => $orderTax->tax_on.'|'.$orderTax->tax_name)->count() + 1;
                    $event->sheet->getRowDimension(self::HEADER_ROW + 1 + $index)
                        ->setRowHeight(max(self::ROW_HEIGHT, $taxLineCount * self::TAX_LINE_HEIGHT));
                }
            },
        ];
    }

    private function lastRow(): int
    {
        return max($this->data['shopTaxList']->count(), 1) + self::HEADER_ROW;
    }
}
