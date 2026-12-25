<?php

namespace Tests\Feature\Auction;

use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Auction\app\Exports\CategoryListExport;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class CategoryListExportColumnsTest extends TestCase
{
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function taxCases(): array
    {
        return [
            'without category-wise tax' => [false, 'F'],
            'with category-wise tax' => [true, 'G'],
        ];
    }

    #[Test]
    #[DataProvider('taxCases')]
    public function the_export_styles_no_column_past_the_last_data_column(bool $categoryWiseTax, string $expectedLastColumn): void
    {
        $sheet = $this->buildSheet(categoryWiseTax: $categoryWiseTax);

        $this->assertSame($expectedLastColumn, $sheet->getHighestColumn());
        $this->assertSame('Auction Home Status', $sheet->getCell($expectedLastColumn.'4')->getValue());
    }

    private function buildSheet(bool $categoryWiseTax): Worksheet
    {
        $category = (object) [
            'name' => 'Sample',
            'priority' => 1,
            'auction_product_count' => 0,
            'auction_home_status' => 1,
            'icon_full_url' => ['key' => null],
            'icon_storage_type' => 'public',
            'taxVats' => collect(),
        ];

        $contents = Excel::raw(new CategoryListExport([
            'categories' => collect([$category]),
            'active' => 1,
            'inactive' => 0,
            'search' => null,
            'category_wise_tax' => $categoryWiseTax,
        ]), ExcelFormat::XLSX);

        $path = tempnam(sys_get_temp_dir(), 'auction-category-export').'.xlsx';
        file_put_contents($path, $contents);

        try {
            return IOFactory::load($path)->getActiveSheet();
        } finally {
            @unlink($path);
        }
    }
}
