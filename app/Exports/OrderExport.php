<?php

namespace App\Exports;

use App\Traits\ExportRowHeightTrait;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OrderExport implements FromView, ShouldAutoSize, WithColumnWidths, WithEvents, WithStyles
{
    use Exportable;
    use ExportRowHeightTrait;

    protected $data;

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function view(): View
    {
        return view('file-exports.order-export', [
            'data' => $this->data,
        ]);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 15,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $hasOrderStatusColumn = ($this->data['order_status'] == 'all');
        $hasStoreColumn = (isset($this->data['data-from']) && $this->data['data-from'] == 'admin');

        if ($hasStoreColumn && $hasOrderStatusColumn) {
            $lastColumn = 'R';
        } elseif ($hasStoreColumn || $hasOrderStatusColumn) {
            $lastColumn = 'Q';
        } else {
            $lastColumn = 'P';
        }

        $sheet->getStyle('A1')->getFont()->setBold(true);
        $sheet->getStyle('A4:'.$lastColumn.'4')->getFont()->setBold(true)->getColor()
            ->setARGB('FFFFFF');

        $sheet->getStyle('A4:'.$lastColumn.'4')->getFill()->applyFromArray([
            'fillType' => 'solid',
            'rotation' => 0,
            'color' => ['rgb' => '063C93'],
        ]);

        if ($hasStoreColumn && $hasOrderStatusColumn) {
            $sheet->getStyle('Q5:Q'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'D6BC00'],
            ]);

            $sheet->getStyle('O5:O'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'FFF9D1'],
            ]);
        } elseif ($hasOrderStatusColumn) {
            $sheet->getStyle('P5:P'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'D6BC00'],
            ]);

            $sheet->getStyle('N5:N'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'FFF9D1'],
            ]);
        } elseif ($hasStoreColumn) {
            $sheet->getStyle('O5:O'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'FFF9D1'],
            ]);
        } else {
            $sheet->getStyle('N5:N'.($this->data['orders']->count() + 4))->getFill()->applyFromArray([
                'fillType' => 'solid',
                'rotation' => 0,
                'color' => ['rgb' => 'FFF9D1'],
            ]);
        }

        $sheet->setShowGridlines(false);

        return [
            'A1:'.$lastColumn.($this->data['orders']->count() + 4) => [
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
                $hasOrderStatusColumn = ($this->data['order_status'] == 'all');
                $hasStoreColumn = (isset($this->data['data-from']) && $this->data['data-from'] == 'admin');

                if ($hasStoreColumn && $hasOrderStatusColumn) {
                    $lastColumn = 'R';
                    $filterColumn = 'R';
                } elseif ($hasStoreColumn || $hasOrderStatusColumn) {
                    $lastColumn = 'Q';
                    $filterColumn = 'Q';
                } else {
                    $lastColumn = 'P';
                    $filterColumn = 'P';
                }

                $event->sheet->getStyle('A1:'.$lastColumn.'1')
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->getStyle('A4:'.$lastColumn.($this->data['orders']->count() + 4))
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->getStyle('A2:'.$filterColumn.'3')
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_LEFT)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $event->sheet->mergeCells('A1:'.$lastColumn.'1');

                $event->sheet->mergeCells('A2:B2');
                $event->sheet->mergeCells('C2:'.$filterColumn.'2');
                $event->sheet->mergeCells('A3:B3');
                $event->sheet->mergeCells('C3:'.$filterColumn.'3');

                $this->fitRowHeightToContent(sheet: $event->sheet->getDelegate(), row: 2, minimumHeight: 110);
                $event->sheet->getDefaultRowDimension()->setRowHeight(30);
            },
        ];
    }
}
