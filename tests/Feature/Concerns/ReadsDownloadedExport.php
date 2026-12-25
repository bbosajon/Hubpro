<?php

namespace Tests\Feature\Concerns;

use DateTimeInterface;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

trait ReadsDownloadedExport
{
    /**
     * @return array{header: list<list<string>>, headings: list<string>, rows: list<array<string, string>>}
     */
    protected function downloadedExport(TestResponse $response, string $fileName, string $firstHeading): array
    {
        $response->assertOk();
        $response->assertDownload($fileName);

        $download = $response->baseResponse;
        Assert::assertInstanceOf(BinaryFileResponse::class, $download);

        $sheetRows = $this->readSheetRows(path: $download->getFile()->getPathname(), fileName: $fileName);
        $headingIndex = $this->headingRowIndex(sheetRows: $sheetRows, firstHeading: $firstHeading);
        $headings = $sheetRows[$headingIndex];

        $rows = [];
        foreach (array_slice($sheetRows, $headingIndex + 1) as $cells) {
            $rows[] = array_combine($headings, array_pad(array_slice($cells, 0, count($headings)), count($headings), ''));
        }

        return [
            'header' => array_slice($sheetRows, 0, $headingIndex),
            'headings' => $headings,
            'rows' => $rows,
        ];
    }

    /**
     * @return list<string>
     */
    protected function exportColumn(array $export, string $heading): array
    {
        Assert::assertContains($heading, $export['headings'], "Export has no '{$heading}' column.");

        return array_column($export['rows'], $heading);
    }

    protected function exportHeaderText(array $export): string
    {
        return implode("\n", array_map(static fn (array $cells): string => implode(' ', array_filter($cells, static fn (string $cell): bool => $cell !== '')), $export['header']));
    }

    /**
     * @return list<list<string>>
     */
    private function readSheetRows(string $path, string $fileName): array
    {
        $reader = str_ends_with(strtolower($fileName), '.csv') ? new CsvReader : new XlsxReader;
        $reader->open($path);

        $sheetRows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheetRows[] = array_map(static fn (mixed $value): string => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value, $row->toArray());
            }
            break;
        }

        $reader->close();

        return $sheetRows;
    }

    private function headingRowIndex(array $sheetRows, string $firstHeading): int
    {
        foreach ($sheetRows as $index => $cells) {
            if (($cells[0] ?? null) === $firstHeading) {
                return $index;
            }
        }

        Assert::fail("No heading row starting with '{$firstHeading}' was found in the export.");
    }
}
