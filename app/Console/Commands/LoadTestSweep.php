<?php

namespace App\Console\Commands;

use App\Utils\LoadTest\LoadTestTarget;
use App\Utils\LoadTest\RouteSweep;
use App\Utils\LoadTest\WebModeProcess;
use Database\Seeders\LoadTest\SweepSubjectPicker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;

class LoadTestSweep extends Command
{
    private const SUBJECTS_SUFFIX = '.subjects.json';

    private const DEFAULT_OUTPUT_DIRECTORY = 'app/load-test';

    protected $signature = 'loadtest:sweep
        {--only=* : Route URI fnmatch patterns, repeatable or comma-separated, e.g. "vendor-shop/*,best-sell"}
        {--out= : JSONL output file (default storage/app/load-test/sweep-<database>-<time>.jsonl)}
        {--resume : Continue an existing --out file instead of starting a fresh sweep}
        {--tokens= : Reuse the ids and tokens in this JSON file (customer_id, seller_id, delivery_man_id, customer, vendor, deliveryman) instead of issuing new ones}
        {--attempts= : Restarts allowed after a route kills the process (default load_test.sweep.attempts)}
        {--memory-limit= : PHP memory_limit of the sweeping process (default load_test.sweep.memory_limit)}
        {--worker : Internal: sweep inside this process; the command starts it in web mode}';

    protected $description = 'Request every GET route once cold and twice warm as the busiest admin, vendor, customer and delivery man, and write one JSON line per route';

    public function handle(LoadTestTarget $target, WebModeProcess $webMode): int
    {
        if (! $this->isSafeTarget(target: $target)) {
            return self::FAILURE;
        }

        if ($this->option('resume') && ! $this->option('out')) {
            $this->components->error('--resume needs the --out file to continue.');

            return self::FAILURE;
        }

        if ($this->option('tokens') && ! File::exists($this->option('tokens'))) {
            $this->components->error('No tokens file at '.$this->option('tokens').'.');

            return self::FAILURE;
        }

        $outputPath = $this->option('out') ?: storage_path(self::DEFAULT_OUTPUT_DIRECTORY.'/sweep-'.$target->databaseName().'-'.now()->format('Ymd-His').'.jsonl');

        if ($this->option('worker')) {
            return $this->sweepInThisProcess(webMode: $webMode, outputPath: $outputPath);
        }

        $this->prepareOutput(outputPath: $outputPath);

        return $this->superviseWorkers(webMode: $webMode, outputPath: $outputPath);
    }

    private function isSafeTarget(LoadTestTarget $target): bool
    {
        $reason = $target->getRefusalReason();

        if ($reason === LoadTestTarget::REASON_PRODUCTION) {
            $this->components->error('The route sweep is never run on production. Use a local or staging install.');
        }

        if ($reason === LoadTestTarget::REASON_NOT_A_LOAD_TEST_DATABASE) {
            $this->components->error('Database "'.$target->databaseName().'" is not a load-test copy. Run with DB_DATABASE=<name containing "'.LoadTestTarget::REQUIRED_DATABASE_MARKER.'">.');
        }

        return $reason === null;
    }

    private function prepareOutput(string $outputPath): void
    {
        File::ensureDirectoryExists(dirname($outputPath));
        $subjectsPath = $outputPath.self::SUBJECTS_SUFFIX;

        if (! $this->option('resume')) {
            File::delete([$outputPath, $outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX, $subjectsPath]);
        }

        if (! File::exists($subjectsPath)) {
            $subjects = (new SweepSubjectPicker(connectionName: (string) config('database.default')))->pick(reusedTokens: $this->getReusedTokens());
            File::put($subjectsPath, json_encode($subjects, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->components->info('Customer '.$subjects['customer_id'].', vendor '.$subjects['seller_id'].', delivery man '.$subjects['delivery_man_id'].', admin '.$subjects['admin_id'].'.');
        }
    }

    private function getReusedTokens(): ?array
    {
        $path = $this->option('tokens');

        return $path ? json_decode(File::get($path), true) : null;
    }

    private function superviseWorkers(WebModeProcess $webMode, string $outputPath): int
    {
        $attempts = max((int) ($this->option('attempts') ?: config('load_test.sweep.attempts')), 1);
        $arguments = ['--worker', '--out='.$outputPath, ...array_map(static fn (string $pattern): string => '--only='.$pattern, $this->option('only'))];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $linesBefore = $this->countLines(path: $outputPath);
            $exitCode = $webMode->runArtisan(
                command: $this->getName(),
                arguments: $arguments,
                memoryLimit: (string) ($this->option('memory-limit') ?: config('load_test.sweep.memory_limit')),
                onOutput: fn (string $output) => $this->output->write($output),
            );

            if ($exitCode === self::SUCCESS) {
                $this->components->twoColumnDetail('Finished after', $attempt.' attempt(s)');
                $this->components->twoColumnDetail('Output', $outputPath);

                return self::SUCCESS;
            }

            $crashedUri = File::exists($outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX) ? trim(File::get($outputPath.RouteSweep::CURRENT_ROUTE_SUFFIX)) : '';

            if ($crashedUri === '' && $this->countLines(path: $outputPath) === $linesBefore) {
                $this->components->error('The sweep stopped before requesting a route (exit code '.$exitCode.').');

                return self::FAILURE;
            }

            $this->components->warn('Attempt '.$attempt.' died at '.($crashedUri ?: 'an unknown route').'; resuming.');
        }

        $this->components->error('Gave up after '.$attempts.' attempts. Run again with --resume --out='.$outputPath.' to continue.');

        return self::FAILURE;
    }

    private function sweepInThisProcess(WebModeProcess $webMode, string $outputPath): int
    {
        if (! $webMode->isWebMode()) {
            $this->components->error('--worker runs only in web mode (APP_RUNNING_IN_CONSOLE=false); run loadtest:sweep without it.');

            return self::FAILURE;
        }

        $subjectsPath = $outputPath.self::SUBJECTS_SUFFIX;

        if (! File::exists($subjectsPath)) {
            $this->components->error('No subjects file at '.$subjectsPath.'.');

            return self::FAILURE;
        }

        Passport::$validateKeyPermissions = false;
        $picker = new SweepSubjectPicker(connectionName: (string) config('database.default'));
        $picker->limitStatementTime(milliseconds: (int) config('load_test.sweep.statement_timeout_ms'));
        $subjects = json_decode(File::get($subjectsPath), true);
        $routeSweep = app(RouteSweep::class);
        $routes = $routeSweep->discoverRoutes(subjects: $subjects, onlyPatterns: $routeSweep->splitPatterns(values: $this->option('only')));
        $this->line(count($routes).' routes to sweep');

        $routeSweep->sweep(
            routes: $routes,
            sessionUsers: $picker->findSessionUsers(subjects: $subjects),
            tokens: $subjects['tokens'],
            outputPath: $outputPath,
            onProgress: fn (int $index, int $total, string $uri) => $this->line($index.'/'.$total.' '.$uri),
        );
        $this->line('done');

        return self::SUCCESS;
    }

    private function countLines(string $path): int
    {
        return File::exists($path) ? count(file($path, FILE_SKIP_EMPTY_LINES | FILE_IGNORE_NEW_LINES)) : 0;
    }
}
