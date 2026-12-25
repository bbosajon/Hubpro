<?php

namespace App\Console\Commands;

use Database\Seeders\LoadTest\ColumnValueGenerator;
use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\SchemaInspector;
use Database\Seeders\LoadTest\TableSeeder;
use Illuminate\Console\Command;

class LoadTestSeed extends Command
{
    private const ALL_TABLES = 'all';

    private const BYTES_PER_MEGABYTE = 1048576;

    protected $signature = 'loadtest:seed
        {tables* : Table names to fill, or "all" for every table outside load_test.excluded_tables}
        {--rows= : Generated rows each table should hold (default load_test.default_rows)}
        {--connection= : Database connection to write to (default the app connection)}
        {--seed=6 : Random seed, so two runs generate the same data}
        {--purge : Delete every row this command generated in the given tables}
        {--dry-run : Print the plan and the estimated size without writing}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Fill tables with generated rows (1M each by default) for load testing, resumable and purgeable';

    private SchemaInspector $schema;

    private TableSeeder $seeder;

    public function handle(): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('Load test data is never generated on production. Use a local or staging database.');

            return self::FAILURE;
        }

        $connectionName = $this->option('connection') ?: config('database.default');
        $this->schema = new SchemaInspector(connectionName: $connectionName);
        $this->seeder = new TableSeeder(
            schema: $this->schema,
            manifest: new LoadTestManifest(connectionName: $connectionName, databaseName: $this->schema->databaseName()),
            generator: new ColumnValueGenerator,
        );

        $tables = $this->resolveTables();

        if ($tables === null) {
            return self::FAILURE;
        }

        mt_srand((int) $this->option('seed'));

        if ($this->option('purge')) {
            return $this->purge(array_reverse($tables));
        }

        $target = (int) ($this->option('rows') ?: config('load_test.default_rows'));

        if ($target < 1) {
            $this->components->error('Pass --rows=N with a positive number of rows per table.');

            return self::FAILURE;
        }

        $plan = $this->buildPlan(tables: $tables, target: $target);
        $this->printPlan($plan);

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $question = 'Write up to '.number_format(array_sum(array_column($plan, 'to_create'))).' rows into '.count($plan).' tables of database "'.$this->schema->databaseName().'"?';

        if (! $this->option('force') && ! $this->confirm($question)) {
            return self::SUCCESS;
        }

        return $this->generate(plan: $plan, target: $target);
    }

    private function resolveTables(): ?array
    {
        $requested = $this->argument('tables');

        if ($requested === [self::ALL_TABLES]) {
            $tables = array_values(array_filter(
                $this->schema->tableNames(),
                fn (string $table): bool => ! $this->schema->isExcluded($table),
            ));

            return $this->schema->orderByDependencies($tables);
        }

        $unknown = array_values(array_filter($requested, fn (string $table): bool => ! $this->schema->tableExists($table)));

        if ($unknown !== []) {
            $this->components->error('Unknown table: '.implode(', ', $unknown).'.');

            return null;
        }

        return $this->schema->orderByDependencies($requested);
    }

    private function buildPlan(array $tables, int $target): array
    {
        $plan = [];

        foreach ($tables as $table) {
            $generated = $this->seeder->generatedCount($table);
            $toCreate = max($target - $generated, 0);

            $plan[$table] = [
                'generated' => $generated,
                'to_create' => $toCreate,
                'estimated_bytes' => $toCreate * $this->schema->averageRowBytes($table),
                'blocking' => $this->seeder->blockingReason($table),
            ];
        }

        return $plan;
    }

    private function printPlan(array $plan): void
    {
        $this->components->info('Database "'.$this->schema->databaseName().'"');

        $rows = [];

        foreach ($plan as $table => $entry) {
            $rows[] = [
                $table,
                number_format($entry['generated']),
                number_format($entry['to_create']),
                number_format($entry['estimated_bytes'] / self::BYTES_PER_MEGABYTE, 1).' MB',
                $entry['blocking'] === null ? 'ready' : $this->describeReason($entry['blocking']),
            ];
        }

        $this->table(['Table', 'Generated', 'To create', 'Estimated size', 'State'], $rows);

        $totalBytes = array_sum(array_column($plan, 'estimated_bytes'));
        $this->components->twoColumnDetail('Estimated data size (indexes excluded)', number_format($totalBytes / self::BYTES_PER_MEGABYTE, 1).' MB');
    }

    private function generate(array $plan, int $target): int
    {
        $startedAt = microtime(true);
        $incomplete = [];

        foreach ($plan as $table => $entry) {
            if ($entry['to_create'] === 0 || ($entry['blocking']['reason'] ?? null) === TableSeeder::REASON_NO_AUTO_INCREMENT_ID) {
                continue;
            }

            $this->components->info('Seeding '.$table);
            $bar = $this->output->createProgressBar($entry['to_create']);
            $bar->start();

            $result = $this->seeder->topUpTo(
                table: $table,
                target: $target,
                onProgress: static fn (int $count) => $bar->advance($count),
            );

            $bar->finish();
            $this->newLine();

            if ($result['reason'] !== null) {
                $incomplete[$table] = $this->describeReason($result).' after '.number_format($result['created']).' rows';
            }
        }

        foreach ($incomplete as $table => $reason) {
            $this->components->warn($table.': '.$reason);
        }

        $this->components->twoColumnDetail('Duration', round(microtime(true) - $startedAt, 1).'s');
        $this->components->info('Rows were inserted without model events. Run products:backfill-aggregates and appcache:clear before benchmarking.');

        return $incomplete === [] ? self::SUCCESS : self::FAILURE;
    }

    private function purge(array $tables): int
    {
        if ($this->option('dry-run')) {
            foreach ($tables as $table) {
                $this->components->twoColumnDetail($table, number_format($this->seeder->generatedCount($table)).' generated rows');
            }

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete every generated row in '.count($tables).' tables of database "'.$this->schema->databaseName().'"?')) {
            return self::SUCCESS;
        }

        foreach ($tables as $table) {
            $this->components->twoColumnDetail($table, number_format($this->seeder->purge($table)).' removed');
        }

        return self::SUCCESS;
    }

    private function describeReason(array $blocking): string
    {
        return match ($blocking['reason']) {
            TableSeeder::REASON_NO_AUTO_INCREMENT_ID => 'skipped: no auto-increment id',
            TableSeeder::REASON_MISSING_PARENT_ROWS => 'blocked: seed parent first ('.$blocking['detail'].')',
            TableSeeder::REASON_INSERTS_STALLED => 'stopped: every row in a batch was rejected (unique or foreign key)',
            TableSeeder::REASON_PARENTS_EXHAUSTED => 'stopped: every parent row already has one ('.$blocking['detail'].')',
            default => $blocking['reason'],
        };
    }
}
