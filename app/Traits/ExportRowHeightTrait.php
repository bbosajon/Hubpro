<?php

namespace App\Traits;

use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait ExportRowHeightTrait
{
    private const EXPORT_LINE_HEIGHT = 15;

    private const EXPORT_ROW_PADDING = 10;

    private function fitRowHeightToContent(Worksheet $sheet, int $row, int $minimumHeight): void
    {
        $lineCount = 1;
        foreach ($sheet->getRowIterator(startRow: $row, endRow: $row)->current()->getCellIterator() as $cell) {
            $lineCount = max($lineCount, $this->getFilledLineCount(value: (string) $cell->getValue()));
        }

        $sheet->getRowDimension($row)->setRowHeight(max($minimumHeight, $lineCount * self::EXPORT_LINE_HEIGHT + self::EXPORT_ROW_PADDING));
    }

    private function getFilledLineCount(string $value): int
    {
        return count(array_filter(
            preg_split('/\R/', $value),
            fn (string $line): bool => trim($line) !== ''
        ));
    }
}
