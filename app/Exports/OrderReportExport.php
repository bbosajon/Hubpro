<?php

namespace App\Exports;

use App\Traits\ExportRowHeightTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OrderReportExport implements FromView, WithColumnWidths, WithEvents, WithStyles
{
    use Exportable;
    use ExportRowHeightTrait;

    protected $data;

    protected string $lastColumn = 'M';

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function view(): View
    {
        return view('file-exports.order-report-export', [
            'data' => $this->data,
        ]);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 8,
            'B' => 20,
            'C' => 18,
            'D' => 18,
            'E' => 18,
            'F' => 18,
            'G' => 18,
            'H' => 18,
            'I' => 18,
            'J' => 15,
            'K' => 18,
            'L' => 22,
            'M' => 15,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $rowCount = $this->data['orders']->count() + 3;

        $sheet->getStyle('A1:A2')->getFont()->setBold(true);

        $sheet->getStyle("A3:{$this->lastColumn}3")
            ->getFont()
            ->setBold(true)
            ->getColor()
            ->setARGB('FFFFFF');

        $sheet->getStyle("A3:{$this->lastColumn}3")->getFill()->applyFromArray([
            'fillType' => 'solid',
            'color' => ['rgb' => '063C93'],
        ]);

        $sheet->getStyle("L4:L{$rowCount}")->getFill()->applyFromArray([
            'fillType' => 'solid',
            'color' => ['rgb' => 'FFF9D1'],
        ]);

        $sheet->getStyle("M4:M{$rowCount}")->getFill()->applyFromArray([
            'fillType' => 'solid',
            'color' => ['rgb' => 'E6F2FF'],
        ]);

        $sheet->setShowGridlines(false);

        return [
            "A1:{$this->lastColumn}{$rowCount}" => [
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => '000000'],
                    ],
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $rowCount = $this->data['orders']->count() + 3;

                $event->sheet->getStyle("A1:{$this->lastColumn}1")->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->getStyle("A3:{$this->lastColumn}{$rowCount}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->getStyle("A2:{$this->lastColumn}2")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_LEFT)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->mergeCells("A1:{$this->lastColumn}1");
                $event->sheet->mergeCells('A2:B2');
                $event->sheet->mergeCells("C2:{$this->lastColumn}2");

                $this->fitRowHeightToContent(sheet: $event->sheet->getDelegate(), row: 2, minimumHeight: 80);
                $event->sheet->getDefaultRowDimension()->setRowHeight(30);
            },
        ];
    }
}
