<?php

namespace App\Console\Commands;

use App\Utils\LoadTest\BenchmarkReportWriter;
use App\Utils\LoadTest\EndpointBenchmark;
use Database\Seeders\LoadTest\SchemaInspector;
use Illuminate\Console\Command;
use Laravel\Passport\Passport;

class LoadTestBenchmark extends Command
{
    private const LARGEST_TABLES_SHOWN = 15;

    private const EXPLAINED_ENDPOINTS = 10;

    protected $signature = 'loadtest:benchmark
        {--iterations= : Timed requests per endpoint (default load_test.benchmark.iterations)}
        {--only= : Only benchmark URIs matching this pattern, e.g. "api/v6/products*"}
        {--skip=* : Leave out URIs matching this pattern (repeatable), e.g. an endpoint known to stall}
        {--customer-token= : Passport bearer token, so customer endpoints are included}
        {--vendor-token= : Vendor bearer token, so vendor endpoints are included}
        {--deliveryman-token= : Delivery man bearer token, so delivery man endpoints are included}
        {--erp-token= : ERP credentials as key:secret, so ERP endpoints are included}
        {--explain : Run EXPLAIN on the slowest query of the slowest endpoints}';

    protected $description = 'Time every parameterless GET api/v6 endpoint and write a pass/fail report to .claude/reports';

    public function handle(EndpointBenchmark $benchmark, BenchmarkReportWriter $reportWriter): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('The benchmark is never run on production. Use a local or staging install.');

            return self::FAILURE;
        }

        Passport::$validateKeyPermissions = false;

        $iterations = max((int) ($this->option('iterations') ?: config('load_test.benchmark.iterations')), 1);
        $endpoints = $benchmark->discoverEndpoints(tokens: $this->tokens());

        if ($this->option('only')) {
            $endpoints = array_values(array_filter($endpoints, fn (array $endpoint): bool => fnmatch($this->option('only'), $endpoint['uri'])));
        }

        foreach ($this->option('skip') as $skippedPattern) {
            $endpoints = array_values(array_filter($endpoints, static fn (array $endpoint): bool => ! fnmatch($skippedPattern, $endpoint['uri'])));
        }

        if ($endpoints === []) {
            $this->components->error('No endpoint matched.');

            return self::FAILURE;
        }

        $this->components->info('Benchmarking '.count($endpoints).' endpoints, '.$iterations.' runs each.');
        $bar = $this->output->createProgressBar(count($endpoints));
        $bar->start();

        $results = [];

        foreach ($endpoints as $endpoint) {
            if ($this->output->isVerbose()) {
                $this->line(' '.now()->format('H:i:s').' '.$endpoint['uri']);
            }

            $results[] = $benchmark->measure(endpoint: $endpoint, iterations: $iterations);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $schema = new SchemaInspector(connectionName: config('database.default'));

        if ($this->option('explain')) {
            $results = $this->explainSlowestQueries(results: $results, schema: $schema);
        }

        $path = $reportWriter->write(
            results: $results,
            tableCounts: $schema->largestTables(self::LARGEST_TABLES_SHOWN),
            context: [
                'generated_at' => now()->toDateTimeString(),
                'database' => $schema->databaseName(),
                'iterations' => $iterations,
            ],
        );

        $failing = array_filter($results, fn (array $result): bool => $reportWriter->isFailing($result));

        $this->components->twoColumnDetail('Endpoints', (string) count($results));
        $this->components->twoColumnDetail('Failing', (string) count($failing));
        $this->components->twoColumnDetail('Report', $path);

        return $failing === [] ? self::SUCCESS : self::FAILURE;
    }

    private function explainSlowestQueries(array $results, SchemaInspector $schema): array
    {
        $slowestFirst = $results;
        uasort($slowestFirst, static fn (array $a, array $b): int => $b['slowest_query']['ms'] <=> $a['slowest_query']['ms']);

        foreach (array_slice(array_keys($slowestFirst), 0, self::EXPLAINED_ENDPOINTS) as $index) {
            $query = $results[$index]['slowest_query'];

            if ($query['sql'] !== null) {
                $results[$index]['explain'] = $schema->explain(sql: $query['sql'], bindings: $query['bindings']);
            }
        }

        return $results;
    }

    private function tokens(): array
    {
        return array_filter([
            'customer' => $this->option('customer-token'),
            'vendor' => $this->option('vendor-token'),
            'deliveryman' => $this->option('deliveryman-token'),
            EndpointBenchmark::AUDIENCE_ERP => $this->option('erp-token'),
        ]);
    }
}
