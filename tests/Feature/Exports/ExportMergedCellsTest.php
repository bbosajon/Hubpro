<?php

namespace Tests\Feature\Exports;

use App\Exports\CouponListExport;
use App\Models\Seller;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InspectsMergedCells;
use Tests\TestCase;

class ExportMergedCellsTest extends TestCase
{
    use InspectsMergedCells;

    public static function couponListPerspectives(): array
    {
        return [
            'admin' => [[]],
            'vendor' => [['data-from' => 'vendor', 'vendor' => new Seller]],
        ];
    }

    #[DataProvider('couponListPerspectives')]
    public function test_the_coupon_list_export_has_no_overlapping_merged_cells(array $perspective): void
    {
        $contents = Excel::raw(new CouponListExport([
            'coupon' => collect(),
            'search' => 'summer',
        ] + $perspective), ExcelFormat::XLSX);

        $path = tempnam(sys_get_temp_dir(), 'coupon-export').'.xlsx';
        file_put_contents($path, $contents);
        $mergedRanges = array_merge(...array_values($this->getMergedRanges(path: $path)));
        $overlaps = $this->getOverlappingMergedRanges(path: $path);
        unlink($path);

        $this->assertSame(['A1:M1', 'A2:B2', 'C2:M2'], $mergedRanges);
        $this->assertSame([], $overlaps);
    }

    public function test_no_export_class_merges_overlapping_literal_ranges(): void
    {
        $exportFiles = [
            ...File::allFiles(app_path('Exports')),
            ...collect(File::directories(base_path('Modules')))
                ->map(fn (string $module): string => $module.'/app/Exports')
                ->filter(fn (string $directory): bool => File::isDirectory($directory))
                ->flatMap(fn (string $directory): array => File::allFiles($directory))
                ->all(),
        ];

        $overlaps = [];
        foreach ($exportFiles as $exportFile) {
            preg_match_all("/mergeCells\\('([A-Za-z]+\\d+:[A-Za-z]+\\d+)'\\)/", $exportFile->getContents(), $matches);

            foreach ($this->getOverlappingRanges(ranges: array_map(strtoupper(...), $matches[1])) as $pair) {
                $overlaps[] = $exportFile->getRelativePathname().' '.$pair;
            }
        }

        $this->assertSame([], $overlaps);
    }
}
