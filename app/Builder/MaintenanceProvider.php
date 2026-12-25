<?php

namespace App\Builder;

use App\Services\New\MaintenanceModeService;
use Carbon\Carbon;
use Modules\Builder\app\Contracts\MaintenanceProvider as MaintenanceProviderContract;
use Modules\Builder\app\ValueObjects\MaintenanceState;
use Modules\Builder\app\ValueObjects\StorefrontScope;
use Throwable;

class MaintenanceProvider implements MaintenanceProviderContract
{
    public function state(?StorefrontScope $scope = null): MaintenanceState
    {
        $service = app(MaintenanceModeService::class);

        if (! $service->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE)) {
            return MaintenanceState::inactive();
        }

        $message = $service->getMessages();

        return new MaintenanceState(
            active: true,
            title: $message['maintenance_message'] ?? null,
            body: $message['message_body'] ?? null,
            endDate: $this->endDate($service->getDuration()),
            phone: ! empty($message['business_number']) ? (getWebConfig(name: 'company_phone') ?: null) : null,
            email: ! empty($message['business_email']) ? (getWebConfig(name: 'company_email') ?: null) : null,
        );
    }

    private function endDate(array $duration): ?string
    {
        if (($duration['maintenance_duration'] ?? null) === MaintenanceModeService::DURATION_UNTIL_CHANGE) {
            return null;
        }

        $end = $duration['end_date'] ?? null;
        if (! $end) {
            return null;
        }

        try {
            return Carbon::parse($end)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
