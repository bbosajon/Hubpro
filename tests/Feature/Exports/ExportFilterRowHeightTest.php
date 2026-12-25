<?php

namespace Tests\Feature\Exports;

use App\Exports\OrderExport;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class ExportFilterRowHeightTest extends TestCase
{
    public function test_order_export_filter_row_is_tall_enough_for_every_criteria_line(): void
    {
        $sheet = $this->renderOrderExport(filterCriteria: [
            'Payment Status' => 'All',
            'Order Types' => 'All',
            'Edit Order Amount Settlement' => 'All',
            'Delivery Type' => 'All',
            'Coupon' => 'All',
        ]);

        $filterLineCount = substr_count(trim((string) $sheet->getCell('C2')->getValue()), "\n") + 1;

        $this->assertGreaterThanOrEqual(10, $filterLineCount);
        $this->assertGreaterThanOrEqual($filterLineCount * 15, $sheet->getRowDimension(2)->getRowHeight());
    }

    public function test_order_export_filter_row_keeps_its_minimum_height_for_few_criteria(): void
    {
        $sheet = $this->renderOrderExport(filterCriteria: []);

        $this->assertSame(110.0, (float) $sheet->getRowDimension(2)->getRowHeight());
    }

    private function renderOrderExport(array $filterCriteria): Worksheet
    {
        $contents = Excel::raw(new OrderExport([
            'orders' => collect(),
            'order_summaries' => [],
            'order_status' => 'all',
            'status_array' => ['pending' => 1],
            'searchValue' => '',
            'order_type' => 'all',
            'store_name' => null,
            'customer' => null,
            'date_type' => 'all',
            'from' => null,
            'to' => null,
            'filter_criteria' => $filterCriteria,
            'data-from' => 'admin',
        ]), ExcelFormat::XLSX);

        $path = tempnam(sys_get_temp_dir(), 'order-export').'.xlsx';
        file_put_contents($path, $contents);
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        return $sheet;
    }
}
