<?php

namespace App\Exports;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

abstract class StreamedSheetExport
{
    private const TITLE_ROW = 1;

    private const FILTER_ROW = 2;

    private const SUMMARY_ROW = 3;

    private const MINIMUM_COLUMN_COUNT = 3;

    private const HEADING_FILL = '063C93';

    private const HEADING_FONT = 'FFFFFF';

    private const BORDER_COLOR = '000000';

    private const DEFAULT_COLUMN_WIDTH = 20;

    private const FIRST_COLUMN_WIDTH = 10;

    private const TITLE_FONT_SIZE = 16;

    private const DATA_ROW_HEIGHT = 30;

    private const HEADER_BLOCK_LINE_HEIGHT = 16;

    private const TEMPORARY_FILE_PREFIX = 'export-';

    public const FORMAT_XLSX = 'xlsx';

    public const FORMAT_CSV = 'csv';

    private int $serial = 0;

    public function __construct(private readonly iterable $rows) {}

    abstract protected function title(): string;

    abstract protected function columns(): array;

    abstract protected function row(mixed $item): array;

    protected function filterCriteria(): array
    {
        return [];
    }

    protected function summaryLabel(): ?string
    {
        return null;
    }

    protected function summary(): array
    {
        return [];
    }

    protected function highlightedColumns(): array
    {
        return [];
    }

    protected function nextSerial(): int
    {
        return ++$this->serial;
    }

    public function download(string $fileName): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), self::TEMPORARY_FILE_PREFIX);
        $this->store(path: $path, format: $this->formatOf(fileName: $fileName));

        return response()->download($path, $fileName)->deleteFileAfterSend();
    }

    public function store(string $path, string $format = self::FORMAT_XLSX): void
    {
        $writer = $format === self::FORMAT_CSV ? new CsvWriter : $this->spreadsheetWriter();
        $writer->openToFile($path);

        if ($writer instanceof Writer) {
            $writer->getCurrentSheet()->setSheetView((new SheetView)->setShowGridLines(false));
        }

        $this->writeHeaderBlock(writer: $writer);
        $this->writeDataRows(writer: $writer);

        $writer->close();
    }

    private function formatOf(string $fileName): string
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === self::FORMAT_CSV ? self::FORMAT_CSV : self::FORMAT_XLSX;
    }

    private function spreadsheetWriter(): Writer
    {
        return new Writer($this->writerOptions());
    }

    private function writerOptions(): Options
    {
        $options = new Options;
        $lastColumnIndex = $this->columnCount() - 1;

        $options->setColumnWidth(self::FIRST_COLUMN_WIDTH, 1);
        $options->setColumnWidthForRange(self::DEFAULT_COLUMN_WIDTH, 2, $this->columnCount());

        $options->mergeCells(0, self::TITLE_ROW, $lastColumnIndex, self::TITLE_ROW);
        foreach ($this->headerBlockRows() as $rowNumber) {
            $options->mergeCells(0, $rowNumber, 1, $rowNumber);
            $options->mergeCells(2, $rowNumber, $lastColumnIndex, $rowNumber);
        }

        return $options;
    }

    private function writeHeaderBlock(WriterInterface $writer): void
    {
        $writer->addRow(Row::fromValues(
            $this->padded(values: [$this->title()]),
            $this->bordered(style: (new Style)->setFontBold()->setFontSize(self::TITLE_FONT_SIZE)->setCellAlignment(CellAlignment::CENTER)->setCellVerticalAlignment(CellVerticalAlignment::CENTER)),
        )->setHeight(self::DATA_ROW_HEIGHT));

        $this->writeHeaderBlockRow(writer: $writer, label: translate('Filter Criteria').' -', lines: $this->filterCriteria());

        if ($this->hasSummary()) {
            $this->writeHeaderBlockRow(writer: $writer, label: $this->summaryLabel(), lines: $this->summary());
        }

        $writer->addRow(Row::fromValues(
            $this->columns(),
            $this->bordered(style: $this->centered(style: (new Style)->setFontBold()->setFontColor(self::HEADING_FONT)->setBackgroundColor(self::HEADING_FILL))),
        )->setHeight(self::DATA_ROW_HEIGHT));
    }

    private function writeHeaderBlockRow(WriterInterface $writer, string $label, array $lines): void
    {
        $style = $this->bordered(style: (new Style)->setCellAlignment(CellAlignment::LEFT)->setCellVerticalAlignment(CellVerticalAlignment::CENTER)->setShouldWrapText());

        $writer->addRow(Row::fromValuesWithStyles(
            $this->padded(values: [$label, '', implode("\n", $lines)]),
            $style,
            [0 => $this->bordered(style: (new Style)->setFontBold()->setCellAlignment(CellAlignment::LEFT)->setCellVerticalAlignment(CellVerticalAlignment::CENTER))],
        )->setHeight(max(self::DATA_ROW_HEIGHT, max(count($lines), 1) * self::HEADER_BLOCK_LINE_HEIGHT)));
    }

    private function writeDataRows(WriterInterface $writer): void
    {
        $rowStyle = $this->bordered(style: $this->centered(style: new Style));
        $columnStyles = [];
        foreach ($this->highlightedColumns() as $columnIndex => $color) {
            $columnStyles[$columnIndex] = $this->bordered(style: $this->centered(style: (new Style)->setBackgroundColor($color)));
        }

        foreach ($this->rows as $item) {
            $writer->addRow(Row::fromValuesWithStyles($this->row($item), $rowStyle, $columnStyles)->setHeight(self::DATA_ROW_HEIGHT));
        }
    }

    private function headerBlockRows(): array
    {
        return $this->hasSummary() ? [self::FILTER_ROW, self::SUMMARY_ROW] : [self::FILTER_ROW];
    }

    private function hasSummary(): bool
    {
        return $this->summaryLabel() !== null;
    }

    private function columnCount(): int
    {
        return max(count($this->columns()), self::MINIMUM_COLUMN_COUNT);
    }

    private function padded(array $values): array
    {
        return array_pad($values, $this->columnCount(), '');
    }

    private function centered(Style $style): Style
    {
        return $style->setCellAlignment(CellAlignment::CENTER)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setShouldWrapText();
    }

    private function bordered(Style $style): Style
    {
        return $style->setBorder(new Border(
            new BorderPart(Border::TOP, self::BORDER_COLOR, Border::WIDTH_THIN),
            new BorderPart(Border::RIGHT, self::BORDER_COLOR, Border::WIDTH_THIN),
            new BorderPart(Border::BOTTOM, self::BORDER_COLOR, Border::WIDTH_THIN),
            new BorderPart(Border::LEFT, self::BORDER_COLOR, Border::WIDTH_THIN),
        ));
    }
}
