<?php

namespace App\Traits;

use App\Services\New\MaintenanceModeService;

trait MaintenanceModeTrait
{
    public function checkMaintenanceMode(): bool
    {
        if (auth()->guard('admin')->check()) {
            return false;
        }

        $service = $this->maintenanceModeService();

        if ((request()->is('vendor/*') || request('maintenance_system') == 'vendor')
            && $service->isUnderMaintenance(MaintenanceModeService::SYSTEM_VENDOR_PANEL)) {
            return true;
        }

        if (! request()->is('admin/*') && ! request()->is('vendor/*')
            && $service->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE)) {
            return true;
        }

        if (request()->is('api/*') && $this->anySystemUnderMaintenance($service)) {
            return true;
        }

        return false;
    }

    private function anySystemUnderMaintenance(MaintenanceModeService $service): bool
    {
        foreach ([
            MaintenanceModeService::SYSTEM_USER_WEBSITE,
            MaintenanceModeService::SYSTEM_USER_APP,
            MaintenanceModeService::SYSTEM_VENDOR_APP,
            MaintenanceModeService::SYSTEM_VENDOR_PANEL,
            MaintenanceModeService::SYSTEM_DELIVERYMAN_APP,
        ] as $system) {
            if ($service->isUnderMaintenance($system)) {
                return true;
            }
        }

        return false;
    }

    private function maintenanceModeService(): MaintenanceModeService
    {
        return app(MaintenanceModeService::class);
    }
}
