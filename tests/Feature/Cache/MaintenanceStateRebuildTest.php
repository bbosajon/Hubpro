<?php

namespace Tests\Feature\Cache;

use App\Http\Controllers\Admin\Settings\BusinessSettingsController;
use App\Services\New\MaintenanceModeService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MaintenanceStateRebuildTest extends TestCase
{
    use DatabaseTransactions;

    public function test_state_rebuilds_from_settings_after_cache_flush(): void
    {
        $this->turnMaintenanceOn(duration: ['maintenance_duration' => 'until_change']);

        Cache::flush();

        $this->assertTrue(app(MaintenanceModeService::class)->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE));
    }

    public function test_an_expired_window_reports_inactive_without_a_second_save(): void
    {
        $this->turnMaintenanceOn(duration: [
            'maintenance_duration' => 'customize',
            'start_date' => now()->subDays(2)->toDateTimeString(),
            'end_date' => now()->subDay()->toDateTimeString(),
        ]);

        $this->assertFalse(app(MaintenanceModeService::class)->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE));
    }

    public function test_turning_it_off_is_reflected_on_the_next_read(): void
    {
        $this->turnMaintenanceOn(duration: ['maintenance_duration' => 'until_change']);

        $this->assertTrue(app(MaintenanceModeService::class)->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE));

        $this->callUpdateSystemMode(['maintenance_mode' => 0]);

        $this->assertFalse(app(MaintenanceModeService::class)->isUnderMaintenance(MaintenanceModeService::SYSTEM_USER_WEBSITE));
    }

    /**
     * @param  array<string, mixed>  $duration
     */
    private function turnMaintenanceOn(array $duration): void
    {
        $this->callUpdateSystemMode([
            'maintenance_mode' => 1,
            'user_website' => 1,
            'maintenance_duration' => $duration['maintenance_duration'] ?? null,
            'start_date' => $duration['start_date'] ?? null,
            'end_date' => $duration['end_date'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function callUpdateSystemMode(array $data): void
    {
        $request = Request::create(
            uri: '/admin/settings/business-settings/maintenance-mode',
            method: 'POST',
            parameters: $data,
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        app(BusinessSettingsController::class)->updateSystemMode($request);

        RequestMemo::forgetPrefixed(prefix: 'web-config:');
    }
}
