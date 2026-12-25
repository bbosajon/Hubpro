<?php

namespace App\Console\Commands;

use App\Utils\LoadTest\SweepReport;
use Illuminate\Console\Command;

class LoadTestSweepReport extends Command
{
    protected $signature = 'loadtest:sweep-report
        {file : JSONL file written by loadtest:sweep}
        {--limit=25 : Routes per table}';

    protected $description = 'Summarise a route sweep: status per audience, then the slowest, heaviest and most-queried routes, as Markdown';

    public function handle(SweepReport $report): int
    {
        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->components->error('No sweep file at '.$path.'.');

            return self::FAILURE;
        }

        $this->output->write($report->render(rows: $report->readRows(path: $path), limit: max((int) $this->option('limit'), 1)));

        return self::SUCCESS;
    }
}
