<?php

namespace App\Console\Commands;

use App\Utils\LoadTest\LoadTestTarget;
use App\Utils\LoadTest\RequestProbe;
use App\Utils\LoadTest\WebModeProcess;
use Illuminate\Console\Command;

class LoadTestProbe extends Command
{
    protected $signature = 'loadtest:probe
        {uri : Path and query to request as a guest, e.g. "api/v6/products/latest?limit=10"}
        {--min-ms=0 : Only list queries at least this slow}
        {--html : Send Accept text/html instead of application/json}
        {--memory-limit= : PHP memory_limit of the probing process (default load_test.sweep.probe_memory_limit)}';

    protected $description = 'Request one URL in web mode and print its status, time, peak memory and every query with the app frames that ran it';

    public function handle(LoadTestTarget $target, WebModeProcess $webMode): int
    {
        $reason = $target->getRefusalReason();

        if ($reason !== null) {
            $this->components->error($reason === LoadTestTarget::REASON_PRODUCTION
                ? 'The probe is never run on production. Use a local or staging install.'
                : 'Database "'.$target->databaseName().'" is not a load-test copy. Run with DB_DATABASE=<name containing "'.LoadTestTarget::REQUIRED_DATABASE_MARKER.'">.');

            return self::FAILURE;
        }

        if (! $webMode->isWebMode()) {
            return $webMode->runArtisan(
                command: $this->getName(),
                arguments: array_values(array_filter([
                    (string) $this->argument('uri'),
                    '--min-ms='.$this->option('min-ms'),
                    $this->option('html') ? '--html' : null,
                ])),
                memoryLimit: (string) ($this->option('memory-limit') ?: config('load_test.sweep.probe_memory_limit')),
                onOutput: fn (string $output) => $this->output->write($output),
            );
        }

        $result = app(RequestProbe::class)->probe(
            url: config('load_test.sweep.base_url').ltrim((string) $this->argument('uri'), '/'),
            acceptsHtml: (bool) $this->option('html'),
            minimumQueryMs: (float) $this->option('min-ms'),
        );

        $this->line($result['body_preview']);
        $this->line(sprintf('status %d  %d ms  peak %d MB  body %d B  %d queries listed', $result['status'], $result['ms'], $result['peak_mb'], $result['body_bytes'], count($result['queries'])));

        foreach ($result['queries'] as $query) {
            $this->line(sprintf('%7.1f ms  mem %5d MB  %s', $query['ms'], $query['memory_mb'], $query['sql']));
            $this->line('      '.implode(' < ', $query['frames']));
        }

        return self::SUCCESS;
    }
}
