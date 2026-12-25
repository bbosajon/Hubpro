<?php

namespace App\Utils\LoadTest;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class BenchmarkReportWriter
{
    public const VERDICT_PASS = 'pass';

    public const VERDICT_SLOW = 'slow';

    public const VERDICT_SERVER_ERROR = 'server error';

    public const VERDICT_NOT_MEASURED = 'not measured';

    private const STATUS_CLIENT_ERROR = 400;

    private const STATUS_SERVER_ERROR = 500;

    private const SQL_PREVIEW_LENGTH = 160;

    private const POSSIBLE_KEYS_PREVIEW_LENGTH = 60;

    private const FULL_SCAN_TYPE = 'ALL';

    private const FULL_SCAN_ROW_THRESHOLD = 10000;

    public function verdict(array $result): string
    {
        return match (true) {
            $result['status'] >= self::STATUS_SERVER_ERROR => self::VERDICT_SERVER_ERROR,
            $result['p95_ms'] >= (float) config('load_test.benchmark.slow_threshold_ms') => self::VERDICT_SLOW,
            $result['status'] >= self::STATUS_CLIENT_ERROR => self::VERDICT_NOT_MEASURED,
            default => self::VERDICT_PASS,
        };
    }

    public function isFailing(array $result): bool
    {
        return in_array($this->verdict($result), [self::VERDICT_SLOW, self::VERDICT_SERVER_ERROR], true);
    }

    public function write(array $results, array $tableCounts, array $context): string
    {
        $path = base_path(config('load_test.benchmark.report_directory').'/load-test-'.now()->format('Y-m-d-His').'.md');

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $this->render(results: $results, tableCounts: $tableCounts, context: $context));

        return $path;
    }

    private function render(array $results, array $tableCounts, array $context): string
    {
        $failing = array_values(array_filter($results, fn (array $result): bool => $this->isFailing($result)));
        $notMeasured = array_values(array_filter($results, fn (array $result): bool => $this->verdict($result) === self::VERDICT_NOT_MEASURED));
        $threshold = (int) config('load_test.benchmark.slow_threshold_ms');

        $lines = [
            '# Load test benchmark — '.$context['generated_at'],
            '',
            '- Database: `'.$context['database'].'`',
            '- Iterations per endpoint: '.$context['iterations'].' (after one warm-up request)',
            '- Pass rule: p95 under '.$threshold.' ms and no 5xx',
            '- Endpoints: '.count($results).', failing: '.count($failing).', not measured (4xx, usually a required parameter): '.count($notMeasured),
            '',
            '## Largest tables (approximate row counts)',
            '',
            '| Table | Rows |',
            '|---|---:|',
        ];

        foreach ($tableCounts as $table => $rows) {
            $lines[] = '| '.$table.' | '.number_format($rows).' |';
        }

        $lines = [...$lines, '', '## Failing endpoints', ''];

        if ($failing === []) {
            $lines[] = 'None.';
        }

        foreach ($failing as $result) {
            $lines[] = '- `'.$result['uri'].'` — '.$this->verdict($result).', status '.$result['status'].', p95 '.$result['p95_ms'].' ms, '.$result['queries'].' queries'
                .($result['slowest_query']['sql'] === null ? '' : '; slowest query '.$result['slowest_query']['ms'].' ms: `'.$this->sqlPreview($result['slowest_query']['sql']).'`');
        }

        $lines = [
            ...$lines,
            '',
            '## All endpoints',
            '',
            '| Endpoint | Audience | Status | p50 ms | p95 ms | Max ms | Queries | Peak MB | Slowest query ms | Verdict |',
            '|---|---|---:|---:|---:|---:|---:|---:|---:|---|',
        ];

        foreach ($results as $result) {
            $lines[] = '| `'.$result['uri'].'` | '.$result['audience'].' | '.$result['status'].' | '.$result['p50_ms'].' | '.$result['p95_ms'].' | '.round($result['max_ms'], 1).' | '.$result['queries'].' | '.$result['peak_mb'].' | '.round($result['slowest_query']['ms'], 1).' | '.($this->isFailing($result) ? '**'.$this->verdict($result).'**' : $this->verdict($result)).' |';
        }

        return implode("\n", [...$lines, ...$this->explainedQueryLines($results)])."\n";
    }

    private function explainedQueryLines(array $results): array
    {
        $explained = array_values(array_filter($results, static fn (array $result): bool => ($result['explain'] ?? []) !== []));

        if ($explained === []) {
            return [];
        }

        $lines = ['', '## Slowest queries explained', '', 'A **full scan** row (`type = ALL` over at least '.number_format(self::FULL_SCAN_ROW_THRESHOLD).' rows) needs an index on the columns the query filters, joins or sorts by.', ''];

        foreach ($explained as $result) {
            $lines[] = '### `'.$result['uri'].'` — '.$result['slowest_query']['ms'].' ms';
            $lines[] = '';
            $lines[] = '`'.$this->sqlPreview($result['slowest_query']['sql']).'`';
            $lines[] = '';
            $lines[] = '| Table | Type | Possible keys | Key used | Rows | Extra | Flag |';
            $lines[] = '|---|---|---|---|---:|---|---|';

            foreach ($result['explain'] as $row) {
                $lines[] = sprintf(
                    '| %s | %s | %s | %s | %s | %s | %s |',
                    $row['table'] ?? '',
                    $row['type'] ?? '',
                    Str::limit((string) ($row['possible_keys'] ?? ''), self::POSSIBLE_KEYS_PREVIEW_LENGTH),
                    $row['key'] ?? '',
                    number_format((int) ($row['rows'] ?? 0)),
                    $row['Extra'] ?? '',
                    $this->isFullScan($row) ? '**full scan**' : '',
                );
            }

            $lines[] = '';
        }

        return $lines;
    }

    private function isFullScan(array $explainRow): bool
    {
        return ($explainRow['type'] ?? null) === self::FULL_SCAN_TYPE
            && (int) ($explainRow['rows'] ?? 0) >= self::FULL_SCAN_ROW_THRESHOLD;
    }

    private function sqlPreview(string $sql): string
    {
        return Str::limit(str_replace(['`', "\n"], ['', ' '], $sql), self::SQL_PREVIEW_LENGTH);
    }
}
