<?php

namespace Modules\Courier\app\Console;

use Illuminate\Console\Command;
use Modules\Courier\app\Services\New\CourierService;

class SyncCodRemittancesCommand extends Command
{
    protected $signature = 'courier:sync-cod-remittances';

    protected $description = 'Record cash-on-delivery amounts the courier partners have settled for delivered shipments';

    public function handle(CourierService $courierService): int
    {
        $recorded = $courierService->syncCodRemittances();

        $this->info("Recorded {$recorded} COD remittance(s).");

        return self::SUCCESS;
    }
}
