<?php

namespace App\Traits;

use Illuminate\Contracts\View\View;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait AnalyticsExportSheetTrait
{
    private const SHEET_HEADER_FILL = '063C93';

    private const SHEET_BORDER_COLOR = '000000';

    private const SHEET_TITLE_ROW = 1;

    private const SHEET_FILTER_ROW = 2;

    private const SHEET_HEADING_ROW_HEIGHT = 30;

    private const SHEET_FILTER_LINE_HEIGHT = 15;

    private const SHEET_FILTER_LABEL_SPAN = 2;

    private const SHEET_MAX_COLUMN_WIDTH = 40;

    private function reportSheetView(string $title, array $filters, array $sections): View
    {
        $sections = $this->reportSections(sections: $sections);
        $columnCount = $this->reportColumnCount(sections: $sections);

        return view('file-exports.analytics.sectioned-report', [
            'title' => $title,
            'filterLines' => array_map(fn (string $label, string $value): string => $label.' - '.($value === '' ? translate('N/A') : $value), array_keys($filters), $filters),
            'sections' => $sections,
            'isSingleList' => $this->isSingleListReport(sections: $sections),
            'columnCount' => $columnCount,
            'emptyLabel' => translate('No data found'),
            'filterLabelSpan' => $this->reportFilterLabelSpan(columnCount: $columnCount),
        ]);
    }

    private function reportSections(array $sections): array
    {
        if (! $this->isSingleListReport(sections: $sections) || ($sections[0]['has_serial'] ?? true) === false) {
            return $sections;
        }

        $section = $sections[0];
        $rows = array_values($section['rows']);

        return [[
            'title' => $section['title'],
            'headers' => [translate('Serial'), ...$section['headers']],
            'rows' => array_map(fn (array $row, int $index): array => [$index + 1, ...array_values($row)], $rows, array_keys($rows)),
            'total' => $section['total'] === null ? null : [$section['total'][0], '', ...array_slice($section['total'], 1)],
        ]];
    }

    private function isSingleListReport(array $sections): bool
    {
        return count($sections) === 1;
    }

    private function reportColumnCount(array $sections): int
    {
        return max(array_map(fn (array $section): int => count($section['headers']), $sections));
    }

    private function reportFilterLabelSpan(int $columnCount): int
    {
        return $columnCount > self::SHEET_FILTER_LABEL_SPAN ? self::SHEET_FILTER_LABEL_SPAN : 1;
    }

    private function styleReportSheet(Worksheet $sheet, array $sections): void
    {
        $sections = $this->reportSections(sections: $sections);
        $columnCount = $this->reportColumnCount(sections: $sections);
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);
        $isSingleList = $this->isSingleListReport(sections: $sections);
        $sheet->setShowGridlines(false);

        $this->styleReportHeading(sheet: $sheet, columnCount: $columnCount, lastColumn: $lastColumn);

        $row = $isSingleList ? self::SHEET_FILTER_ROW + 1 : self::SHEET_FILTER_ROW + 2;

        foreach ($sections as $section) {
            $row = $this->styleReportSection(sheet: $sheet, section: $section, firstRow: $row, hasTitleRow: ! $isSingleList) + 2;
        }

        $this->capReportColumnWidths(sheet: $sheet, columnCount: $columnCount);
    }

    private function capReportColumnWidths(Worksheet $sheet, int $columnCount): void
    {
        $sheet->calculateColumnWidths();

        for ($columnIndex = 1; $columnIndex <= $columnCount; $columnIndex++) {
            $dimension = $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($columnIndex));

            if ($dimension->getWidth() > self::SHEET_MAX_COLUMN_WIDTH) {
                $dimension->setAutoSize(false)->setWidth(self::SHEET_MAX_COLUMN_WIDTH);
            }
        }
    }

    private function styleReportHeading(Worksheet $sheet, int $columnCount, string $lastColumn): void
    {
        $titleRange = 'A'.self::SHEET_TITLE_ROW.':'.$lastColumn.self::SHEET_TITLE_ROW;
        $sheet->mergeCells($titleRange);
        $sheet->getStyle($titleRange)->applyFromArray([
            'font' => ['bold' => true, 'size' => 18],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(self::SHEET_TITLE_ROW)->setRowHeight(self::SHEET_HEADING_ROW_HEIGHT);

        $labelSpan = $this->reportFilterLabelSpan(columnCount: $columnCount);
        $labelColumn = Coordinate::stringFromColumnIndex($labelSpan);
        $valueColumn = Coordinate::stringFromColumnIndex($labelSpan + 1);
        $filterRow = self::SHEET_FILTER_ROW;

        if ($labelSpan > 1) {
            $sheet->mergeCells('A'.$filterRow.':'.$labelColumn.$filterRow);
        }

        $sheet->mergeCells($valueColumn.$filterRow.':'.$lastColumn.$filterRow);
        $sheet->getStyle('A'.$filterRow.':'.$lastColumn.$filterRow)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getStyle('A'.$filterRow)->getFont()->setBold(true);

        $filterLineCount = substr_count((string) $sheet->getCell($valueColumn.$filterRow)->getValue(), "\n") + 1;
        $sheet->getRowDimension($filterRow)->setRowHeight(max(self::SHEET_HEADING_ROW_HEIGHT, $filterLineCount * self::SHEET_FILTER_LINE_HEIGHT + 10));

        $sheet->getStyle('A'.self::SHEET_TITLE_ROW.':'.$lastColumn.$filterRow)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::SHEET_BORDER_COLOR);
    }

    private function styleReportSection(Worksheet $sheet, array $section, int $firstRow, bool $hasTitleRow): int
    {
        $sectionColumn = Coordinate::stringFromColumnIndex(count($section['headers']));
        $headerRow = $hasTitleRow ? $firstRow + 1 : $firstRow;
        $isEmpty = $section['rows'] === [];
        $lastRow = $headerRow + max(count($section['rows']), 1) + ($section['total'] === null ? 0 : 1);

        if ($hasTitleRow) {
            $sheet->mergeCells('A'.$firstRow.':'.$sectionColumn.$firstRow);
            $sheet->getStyle('A'.$firstRow.':'.$sectionColumn.$firstRow)->applyFromArray([
                'font' => ['bold' => true, 'size' => 12],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($firstRow)->setRowHeight(self::SHEET_HEADING_ROW_HEIGHT);
        }

        $sheet->getStyle('A'.$headerRow.':'.$sectionColumn.$headerRow)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => self::SHEET_HEADER_FILL]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(self::SHEET_HEADING_ROW_HEIGHT);

        $sheet->getStyle('A'.$firstRow.':'.$sectionColumn.$lastRow)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::SHEET_BORDER_COLOR);

        $sheet->getStyle('A'.$headerRow.':'.$sectionColumn.$lastRow)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

        if ($isEmpty) {
            $sheet->mergeCells('A'.($headerRow + 1).':'.$sectionColumn.($headerRow + 1));
            $sheet->getRowDimension($headerRow + 1)->setRowHeight(self::SHEET_HEADING_ROW_HEIGHT);
        }

        if ($section['total'] !== null) {
            $sheet->getStyle('A'.$lastRow.':'.$sectionColumn.$lastRow)->getFont()->setBold(true);
        }

        return $lastRow;
    }
}
