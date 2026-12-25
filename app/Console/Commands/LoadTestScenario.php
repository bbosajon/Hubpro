<?php

namespace App\Console\Commands;

use Alimrun\Ledger\Support\Table;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Listeners\LedgerBackfillBatchListener;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\WalletTransactionService;
use Closure;
use Database\Seeders\LoadTest\ColumnValueGenerator;
use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\Scenario\Builders\AuctionBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\Builder;
use Database\Seeders\LoadTest\Scenario\Builders\CampaignBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\CartBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\CatalogBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\EngagementBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\ModuleBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\OrderBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\PeopleBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\ProductBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\PromotionBuilder;
use Database\Seeders\LoadTest\Scenario\Builders\WalletBuilder;
use Database\Seeders\LoadTest\Scenario\BulkWriter;
use Database\Seeders\LoadTest\Scenario\Context;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\IntegrityCheck;
use Database\Seeders\LoadTest\Scenario\LedgerFundingPoster;
use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Timeline;
use Database\Seeders\LoadTest\Scenario\Volume;
use Database\Seeders\LoadTest\Scenario\WalletLedgerAlignment;
use Database\Seeders\LoadTest\SchemaInspector;
use Database\Seeders\LoadTest\TableSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;

class LoadTestScenario extends Command
{
    private const MIGRATIONS_TABLE = 'migrations';

    private const PRIMARY_KEY_CONSTRAINT = 'PRIMARY KEY';

    private const CORE_TABLES = ['users', 'sellers', 'products', 'orders', 'order_details'];

    public const BUILDER_CLASSES = [
        PeopleBuilder::class,
        CatalogBuilder::class,
        ProductBuilder::class,
        PromotionBuilder::class,
        OrderBuilder::class,
        CartBuilder::class,
        WalletBuilder::class,
        EngagementBuilder::class,
        AuctionBuilder::class,
        CampaignBuilder::class,
        ModuleBuilder::class,
    ];

    private const LEDGER_PACKAGE_TABLES = ['accounts', 'journals', 'entries', 'balances', 'reconciliation_issues'];

    private const LEDGER_OUTBOX_TABLE = 'ledger_outbox';

    private const LEDGER_DOMAINS_READ_FROM_LEDGER = ['wallet', 'cash'];

    private const LEDGER_BACKFILL_CHUNK = 1000;

    private const TEST_PASSWORD = '12345678';

    protected $signature = 'loadtest:scenario
        {--stage=1 : 1 builds 70k orders (about 2.3 GB), 2 builds 2M orders (about 41 GB)}
        {--scale= : Override the stage with any multiplier of the stage 1 volumes}
        {--count=* : Override one volume as key=rows (e.g. retail_orders=1500000)}
        {--rebaseline : Forget earlier baselines of this database so every current row counts as original data}
        {--only=* : Builders to run (people, catalog, products, promotions, orders, carts, wallets, engagement, auction, campaigns, modules)}
        {--seed=6 : Random seed, so two runs generate the same marketplace}
        {--post : Accepted for older scripts; the ledger, summaries and checks always run unless --skip-post}
        {--skip-post : Generate rows only, without the ledger replay, summaries, wallet alignment and statistics}
        {--ledger-limit= : Source rows per ledger domain to replay with --post (default all, 0 skips the ledger)}
        {--verify : Only run the integrity checks}
        {--purge : Delete every row this command generated}
        {--dry-run : Print the plan without writing}
        {--force : Skip the confirmation prompt of --purge and --rebaseline}';

    protected $description = 'Generate a realistic, connected marketplace (retail, wholesale, auction and every module) in a throwaway load-test database';

    private SchemaInspector $schema;

    private LoadTestManifest $manifest;

    private Registry $registry;

    private BulkWriter $writer;

    public function handle(): int
    {
        if (! $this->isSafeTarget() || ! $this->migrateSchema()) {
            return self::FAILURE;
        }

        $this->schema = new SchemaInspector(connectionName: config('database.default'));
        $this->manifest = new LoadTestManifest(connectionName: config('database.default'), databaseName: $this->schema->databaseName());
        $this->registry = new Registry(schema: $this->schema, manifest: $this->manifest);

        if ($this->option('purge')) {
            return $this->purge();
        }

        if ($this->option('verify')) {
            return $this->printIntegrity();
        }

        $overrides = $this->volumeOverrides();

        if ($overrides === null) {
            return self::FAILURE;
        }

        $volume = $this->option('scale') !== null
            ? new Volume(scale: (float) $this->option('scale'), overrides: $overrides)
            : Volume::forStage(stage: (int) $this->option('stage'), overrides: $overrides);
        $builders = $this->resolveBuilders($volume);

        if ($builders === null) {
            return self::FAILURE;
        }

        $this->printPlan(builders: $builders, volume: $volume);

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if ($this->option('rebaseline') && ! $this->rebaseline()) {
            return self::SUCCESS;
        }

        $this->generate($builders);

        $isPostHealthy = $this->option('skip-post') || $this->runPostSteps();
        $integrity = $this->printIntegrity();

        return $isPostHealthy ? $integrity : self::FAILURE;
    }

    private function migrateSchema(): bool
    {
        if (! Schema::hasTable(self::MIGRATIONS_TABLE)) {
            $this->components->error('Database "'.config('database.connections.'.config('database.default').'.database').'" is empty. Import the application database into it first (php tests/bootstrap/import_snapshot_db.php or installation/backup/database.sql), then run this command again.');

            return false;
        }

        $tablesWithoutPrimaryKey = $this->getCoreTablesWithoutPrimaryKey();

        if ($tablesWithoutPrimaryKey !== []) {
            $this->components->error('Database "'.config('database.connections.'.config('database.default').'.database').'" has lost its primary keys and indexes ('.implode(', ', $tablesWithoutPrimaryKey).' have no primary key), so the app cannot insert rows into it reliably and a load test would measure nothing. Recreate it from installation/backup/database.sql (or a mysqldump of a healthy copy), then run this command again.');

            return false;
        }

        return $this->option('dry-run') || $this->call('migrate', ['--force' => true]) === self::SUCCESS;
    }

    private function getCoreTablesWithoutPrimaryKey(): array
    {
        $keyed = DB::table('information_schema.table_constraints')
            ->where('table_schema', DB::raw('DATABASE()'))
            ->where('constraint_type', self::PRIMARY_KEY_CONSTRAINT)
            ->whereIn('table_name', self::CORE_TABLES)
            ->selectRaw('TABLE_NAME AS keyed_table')
            ->pluck('keyed_table')
            ->map(static fn (mixed $table): string => (string) $table)
            ->all();

        return array_values(array_diff(self::CORE_TABLES, $keyed));
    }

    private function isSafeTarget(): bool
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('Load test data is never generated on production.');

            return false;
        }

        return true;
    }

    private function volumeOverrides(): ?array
    {
        $overrides = [];

        foreach ($this->option('count') as $pair) {
            [$key, $rows] = array_pad(explode('=', (string) $pair, 2), 2, '');

            if (! in_array($key, Volume::keys(), true) || ! ctype_digit($rows) || (int) $rows < 1) {
                $this->components->error('Invalid --count "'.$pair.'". Use key=rows with rows of at least 1. Known keys: '.implode(', ', Volume::keys()).'.');

                return null;
            }

            $overrides[$key] = (int) $rows;
        }

        return $overrides;
    }

    private function rebaseline(): bool
    {
        $tables = $this->manifest->seededTables();

        if ($tables === []) {
            return true;
        }

        if (! $this->option('force') && ! $this->confirm('Forget the baselines of '.count($tables).' tables? Rows generated earlier in "'.$this->schema->databaseName().'" will then count as original data and stay after --purge.')) {
            return false;
        }

        foreach ($tables as $table) {
            $this->manifest->forget($table);
        }

        $this->components->info('Forgot '.count($tables).' baselines; new ones are recorded on the first write.');

        return true;
    }

    private function resolveBuilders(Volume $volume): ?array
    {
        $random = new RandomSource(seed: (int) $this->option('seed'));
        $this->writer = new BulkWriter(schema: $this->schema, manifest: $this->manifest);
        $context = new Context(
            volume: $volume,
            random: $random,
            timeline: new Timeline(random: $random, now: time()),
            writer: $this->writer,
            registry: $this->registry,
            images: new ImagePool(random: $random, registry: $this->registry),
            passwordHash: Hash::make(self::TEST_PASSWORD),
        );

        $builders = array_map(static fn (string $class): Builder => new $class($context), self::BUILDER_CLASSES);
        $requested = $this->option('only');

        if ($requested === []) {
            return $builders;
        }

        $known = array_map(static fn (Builder $builder): string => $builder->name(), $builders);
        $unknown = array_diff($requested, $known);

        if ($unknown !== []) {
            $this->components->error('Unknown builder: '.implode(', ', $unknown).'. Known: '.implode(', ', $known).'.');

            return null;
        }

        return array_values(array_filter($builders, static fn (Builder $builder): bool => in_array($builder->name(), $requested, true)));
    }

    private function printPlan(array $builders, Volume $volume): void
    {
        $this->components->info('Database "'.$this->schema->databaseName().'", scale '.$volume->scale());

        $this->table(['Builder', 'Tables', 'Estimated rows', 'State'], array_map(static fn (Builder $builder): array => [
            $builder->name(),
            implode(', ', $builder->tables()),
            number_format($builder->plannedRowCount()),
            $builder->isComplete() ? 'done, skipped' : 'to generate',
        ], $builders));

        $total = array_sum(array_map(static fn (Builder $builder): int => $builder->isComplete() ? 0 : $builder->plannedRowCount(), $builders));
        $this->components->twoColumnDetail('Estimated rows to write', number_format($total));
    }

    private function generate(array $builders): void
    {
        ini_set('memory_limit', '-1');
        $connection = $this->schema->connection();
        $connection->disableQueryLog();
        $connection->statement('SET SESSION foreign_key_checks = 0');
        $startedAt = microtime(true);
        $writtenBefore = 0;

        foreach ($builders as $builder) {
            if ($builder->isComplete()) {
                continue;
            }

            $builderStartedAt = microtime(true);
            $this->components->task('Building '.$builder->name(), function () use ($builder): void {
                $builder->build();
            });

            $this->writer->flushAll();
            $this->registry->reset();
            gc_collect_cycles();
            $written = array_sum($this->writer->writtenCounts());
            $this->components->twoColumnDetail($builder->name(), number_format($written - $writtenBefore).' rows, '.round(microtime(true) - $builderStartedAt, 1).'s, '.$this->megabytes(memory_get_usage()).' MB held, '.$this->megabytes(memory_get_peak_usage()).' MB peak');
            $writtenBefore = $written;
        }

        $connection->statement('SET SESSION foreign_key_checks = 1');
        $this->components->twoColumnDetail('Total', number_format($writtenBefore).' rows in '.round(microtime(true) - $startedAt, 1).'s');
    }

    private function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576);
    }

    private function runPostSteps(): bool
    {
        $this->call('products:backfill-aggregates', ['--fresh' => true]);
        $this->call('products:refresh-portfolio-counts', ['--force' => true]);

        $ledgerLimit = $this->option('ledger-limit') === null ? null : (int) $this->option('ledger-limit');
        $isLedgerHealthy = $ledgerLimit === 0 || $this->replayLedger(ledgerLimit: $ledgerLimit);

        $this->call('reports:rebuild-daily-summaries', ['--days' => 730]);

        if ($ledgerLimit !== 0) {
            $this->alignWalletsWithLedger();
            $isLedgerHealthy = $this->checkLedger() && $isLedgerHealthy;
        }

        $this->analyzeTables();
        $this->call('appcache:clear');

        return $isLedgerHealthy;
    }

    private function replayLedger(?int $ledgerLimit): bool
    {
        $this->rememberLedgerBaselines();
        $poster = $this->makeLedgerFundingPoster();

        $this->printPostResults(step: 'Customer wallet top-ups', results: $poster->postCustomerTopUps(progress: $this->progressReporter(step: 'Customer wallet top-ups')));
        $this->printPostResults(step: 'Referral earnings', results: $poster->postReferralEarnings(progress: $this->progressReporter(step: 'Referral earnings')));
        $this->printPostResults(step: 'Vendor cash collections', results: $poster->postVendorCashCollections(progress: $this->progressReporter(step: 'Vendor cash collections')));

        $isBackfillClean = $this->backfillGeneratedLedgerDomains(ledgerLimit: $ledgerLimit);

        if ($isBackfillClean) {
            $this->printPostResults(step: 'Delivery-man cash collections', results: $poster->postDeliveryManCashCollections(progress: $this->progressReporter(step: 'Delivery-man cash collections')));
        } else {
            $this->components->warn('Delivery-man cash collections skipped: a ledger domain did not replay cleanly. Rerun with --post to retry it.');
        }

        $this->call('ledger:sync-journal-figures');

        return $isBackfillClean;
    }

    private function backfillGeneratedLedgerDomains(?int $ledgerLimit): bool
    {
        $isBackfillClean = true;

        foreach (array_diff(LedgerBackfillBatchRequestedEvent::domains(), self::LEDGER_DOMAINS_READ_FROM_LEDGER) as $domain) {
            $isBackfillClean = $this->backfillGeneratedLedgerRows(domain: $domain, ledgerLimit: $ledgerLimit) && $isBackfillClean;
        }

        return $isBackfillClean;
    }

    private function backfillGeneratedLedgerRows(string $domain, ?int $ledgerLimit): bool
    {
        $sourceTable = $this->getLedgerSourceTables()[$domain] ?? null;

        if ($sourceTable === null) {
            $this->components->error('Ledger domain "'.$domain.'" has no source table in its backfill listener\'s SOURCE_TABLES, so its generated rows cannot be told apart from the snapshot. Add it there and rerun.');

            return false;
        }

        return $this->call('ledger:backfill', array_filter([
            '--limit' => $ledgerLimit,
            '--chunk' => self::LEDGER_BACKFILL_CHUNK,
            '--domain' => [$domain],
            '--after-id' => $this->registry->baseline($sourceTable),
            '--resume' => true,
        ], static fn (mixed $value): bool => $value !== null)) === self::SUCCESS;
    }

    private function getLedgerSourceTables(): array
    {
        return [...LedgerBackfillBatchListener::SOURCE_TABLES, ...AuctionLedgerBackfillListener::SOURCE_TABLES];
    }

    private function getLedgerTables(): array
    {
        return [...array_map(static fn (string $table): string => Table::name($table), self::LEDGER_PACKAGE_TABLES), self::LEDGER_OUTBOX_TABLE];
    }

    private function rememberLedgerBaselines(): void
    {
        foreach ($this->getLedgerTables() as $table) {
            if ($this->schema->tableExists($table)) {
                $this->manifest->baselineId($table) ?? $this->manifest->remember(table: $table, baselineId: $this->schema->maxId($table));
            }
        }
    }

    private function makeLedgerFundingPoster(): LedgerFundingPoster
    {
        return new LedgerFundingPoster(
            registry: $this->registry,
            ledgerPostingService: $this->laravel->make(LedgerPostingService::class),
            walletTransactionService: $this->laravel->make(WalletTransactionService::class),
            random: new RandomSource(seed: (int) $this->option('seed')),
            now: time(),
        );
    }

    private function progressReporter(string $step): Closure
    {
        return function (int $done, ?int $total) use ($step): void {
            $this->components->twoColumnDetail($step, number_format($done).($total === null ? '' : ' / '.number_format($total)));
        };
    }

    private function printPostResults(string $step, array $results): void
    {
        ksort($results);
        $this->components->twoColumnDetail($step.' done', $results === [] ? 'nothing to post' : collect($results)->map(fn (int $count, string $result): string => $result.' '.number_format($count))->implode(', '));
    }

    private function alignWalletsWithLedger(): void
    {
        $alignment = new WalletLedgerAlignment(
            registry: $this->registry,
            orderService: $this->laravel->make(OrderService::class),
            refundRequestService: $this->laravel->make(RefundRequestService::class),
        );

        $this->components->twoColumnDetail('Customer wallets aligned with the ledger', number_format($alignment->alignCustomerWallets()));
        $this->components->twoColumnDetail('Vendor wallets aligned with the ledger', number_format($alignment->alignSellerWallets()));
        $this->components->twoColumnDetail('Delivery-man wallets aligned with the ledger', number_format($alignment->alignDeliveryManWallets()));
    }

    private function checkLedger(): bool
    {
        $ledgerPostingService = $this->laravel->make(LedgerPostingService::class);
        $reconciliation = $ledgerPostingService->runReconciliation();
        $problems = $ledgerPostingService->verifyBooks();

        $this->table(['Ledger check', 'Checked', 'Differences'], [
            ...array_map(static fn (string $reconciler, array $summary): array => ['reconcile: '.$reconciler, number_format($summary['checked']), number_format($summary['differences'])], array_keys($reconciliation), $reconciliation),
            ['verify: books', '', number_format(count($problems))],
        ]);

        foreach (array_slice($problems, 0, 20) as $problem) {
            $this->components->error($problem);
        }

        return $problems === [] && array_sum(array_column($reconciliation, 'differences')) === 0;
    }

    private function analyzeTables(): void
    {
        foreach (array_chunk($this->manifest->seededTables(), 20) as $tables) {
            $this->schema->connection()->statement('ANALYZE TABLE '.implode(', ', array_map(static fn (string $table): string => '`'.$table.'`', $tables)));
        }
    }

    private function printIntegrity(): int
    {
        $results = (new IntegrityCheck(registry: $this->registry))->run();
        $this->table(['Integrity check', 'Violations'], array_map(static fn (string $check, int $violations): array => [$check, number_format($violations)], array_keys($results), $results));

        return array_sum($results) === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function purge(): int
    {
        $tables = array_reverse($this->manifest->seededTables());

        if ($tables === []) {
            $this->components->info('Nothing was generated in "'.$this->schema->databaseName().'".');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete every generated row in '.count($tables).' tables of "'.$this->schema->databaseName().'"?')) {
            return self::SUCCESS;
        }

        $seeder = new TableSeeder(schema: $this->schema, manifest: $this->manifest, generator: new ColumnValueGenerator);

        foreach ($tables as $table) {
            $this->components->twoColumnDetail($table, number_format($seeder->purge($table)).' removed');
        }

        if (in_array(Table::name('entries'), $tables, true)) {
            $this->call('ledger:rebuild-balances', ['--force' => true]);
        }

        BackfillLedger::forgetCheckpointsOf(databaseName: $this->schema->databaseName());
        $this->registry->forgetStepMarkers();

        return self::SUCCESS;
    }
}
