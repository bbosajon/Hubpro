<?php

namespace Modules\Courier\app\Console;

use Illuminate\Console\Command;
use Modules\Courier\app\Services\New\CourierService;

class SyncShipmentStatusesCommand extends Command
{
    protected $signature = 'courier:sync-shipment-statuses';

    protected $description = 'Ask each courier partner for the latest status of every open shipment and move its order along';

    public function handle(CourierService $courierService): int
    {
        $updated = $courierService->syncShipmentStatuses();

        $this->info("Updated {$updated} shipment status(es).");

        return self::SUCCESS;
    }
}
