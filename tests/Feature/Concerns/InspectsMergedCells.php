<?php

namespace Tests\Feature\Concerns;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

trait InspectsMergedCells
{
    private function getMergedRanges(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $mergedRanges = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $mergedRanges[$sheet->getTitle()] = array_values($sheet->getMergeCells());
        }

        return $mergedRanges;
    }

    private function getOverlappingRanges(array $ranges): array
    {
        $bounds = array_map(fn (string $range): array => Coordinate::rangeBoundaries($range), $ranges);
        $overlaps = [];

        foreach ($bounds as $first => [[$firstLeft, $firstTop], [$firstRight, $firstBottom]]) {
            foreach (array_slice($bounds, $first + 1, preserve_keys: true) as $second => [[$secondLeft, $secondTop], [$secondRight, $secondBottom]]) {
                $isOverlapping = $firstLeft <= $secondRight && $secondLeft <= $firstRight && $firstTop <= $secondBottom && $secondTop <= $firstBottom;

                if ($isOverlapping) {
                    $overlaps[] = $ranges[$first].' & '.$ranges[$second];
                }
            }
        }

        return $overlaps;
    }

    private function getOverlappingMergedRanges(string $path): array
    {
        $overlaps = [];

        foreach ($this->getMergedRanges(path: $path) as $sheetTitle => $ranges) {
            foreach ($this->getOverlappingRanges(ranges: $ranges) as $pair) {
                $overlaps[] = $sheetTitle.': '.$pair;
            }
        }

        return $overlaps;
    }
}
