<?php

namespace App\Utils\LoadTest;

class SweepReport
{
    private const STATUS_BUCKETS = ['2xx', '3xx', '4xx', '5xx', 'exception'];

    private const EXCEPTION_BUCKET = 'exception';

    private const FIRST_ERROR_STATUS = 500;

    private const FIRST_NON_SUCCESS_STATUS = 300;

    private const ROUTE_TABLE_HEADER = "| Route | Audience | Cold ms | Warm ms | Queries | Peak MB | Slowest query ms |\n|---|---|---:|---:|---:|---:|---:|\n";

    public function readRows(string $path): array
    {
        $rows = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);

            if (is_array($row) && isset($row['uri'], $row['cold'], $row['warm'])) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function render(array $rows, int $limit): string
    {
        $answering = array_values(array_filter($rows, fn (array $row): bool => is_int($row['warm']['status']) && $row['warm']['status'] < self::FIRST_NON_SUCCESS_STATUS));

        return implode('', [
            $this->renderStatusTable(rows: $rows),
            $this->renderRouteTable(title: 'Slowest warm', rows: $answering, metric: 'ms', sample: 'warm', limit: $limit),
            $this->renderRouteTable(title: 'Slowest cold (first request after cache clear)', rows: $answering, metric: 'ms', sample: 'cold', limit: $limit),
            $this->renderRouteTable(title: 'Most queries', rows: $answering, metric: 'queries', sample: 'warm', limit: $limit),
            $this->renderRouteTable(title: 'Most memory', rows: $answering, metric: 'peak_mb', sample: 'warm', limit: $limit),
            $this->renderErrors(rows: $rows),
            $this->renderThresholdCounts(rows: $answering),
        ]);
    }

    private function renderStatusTable(array $rows): string
    {
        $byAudience = [];

        foreach ($rows as $row) {
            $bucket = $this->statusBucket(status: $row['warm']['status']);
            $byAudience[$row['audience']][$bucket] = ($byAudience[$row['audience']][$bucket] ?? 0) + 1;
        }

        $output = '## Routes swept: '.count($rows)."\n\n| Audience | 2xx | 3xx | 4xx | 5xx | exception |\n|---|---:|---:|---:|---:|---:|\n";

        foreach ($byAudience as $audience => $counts) {
            $output .= "| {$audience} | ".implode(' | ', array_map(fn (string $bucket): int => $counts[$bucket] ?? 0, self::STATUS_BUCKETS))." |\n";
        }

        return $output;
    }

    private function renderRouteTable(string $title, array $rows, string $metric, string $sample, int $limit): string
    {
        usort($rows, fn (array $first, array $second): int => $second[$sample][$metric] <=> $first[$sample][$metric]);
        $output = "\n## {$title}\n\n".self::ROUTE_TABLE_HEADER;

        foreach (array_slice($rows, 0, $limit) as $row) {
            $output .= '| `'.$row['uri'].'` | '.$row['audience'].' | '.$row['cold']['ms'].' | '.$row['warm']['ms'].' | '.$row['warm']['queries'].' | '.$row['warm']['peak_mb'].' | '.$row['warm']['slowest_ms']." |\n";
        }

        return $output;
    }

    private function renderErrors(array $rows): string
    {
        $errors = array_values(array_filter($rows, fn (array $row): bool => ! is_int($row['warm']['status']) || $row['warm']['status'] >= self::FIRST_ERROR_STATUS));
        $output = "\n## Errors (5xx / exception): ".count($errors)."\n\n";

        foreach ($errors as $row) {
            $output .= '- `'.$row['url'].'` ('.$row['audience'].'): '.$row['warm']['status']."\n";
        }

        return $output;
    }

    private function renderThresholdCounts(array $rows): string
    {
        $thresholds = [
            'over 1 s warm' => fn (array $row): bool => $row['warm']['ms'] > 1000,
            'over 500 ms warm' => fn (array $row): bool => $row['warm']['ms'] > 500,
            'over 30 queries' => fn (array $row): bool => $row['warm']['queries'] > 30,
            'over 64 MB' => fn (array $row): bool => $row['warm']['peak_mb'] > 64,
            'over 3 s cold' => fn (array $row): bool => $row['cold']['ms'] > 3000,
        ];
        $output = "\n## Threshold counts (of ".count($rows)." answering routes)\n\n";

        foreach ($thresholds as $label => $isOver) {
            $output .= "- {$label}: ".count(array_filter($rows, $isOver))."\n";
        }

        return $output;
    }

    private function statusBucket(mixed $status): string
    {
        return is_int($status) ? intdiv($status, 100).'xx' : self::EXCEPTION_BUCKET;
    }
}
