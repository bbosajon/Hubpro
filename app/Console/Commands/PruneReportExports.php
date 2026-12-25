<?php

namespace App\Console\Commands;

use App\Services\New\ReportExportService;
use Illuminate\Console\Command;

class PruneReportExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Fail stale report exports and delete expired export rows, their files and orphan files';

    public function handle(ReportExportService $reportExportService): int
    {
        $result = $reportExportService->pruneExpired();

        $this->info("Timed out: {$result['timed_out']}. Deleted: {$result['deleted']}. Orphan files deleted: {$result['orphans']}.");

        return self::SUCCESS;
    }
}
