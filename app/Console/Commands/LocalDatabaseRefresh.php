<?php

namespace App\Console\Commands;

use App\Services\New\BusinessSettingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class LocalDatabaseRefresh extends Command
{
    protected $signature = 'local:database-refresh';

    protected $description = 'Refresh local database settings for development';

    public function handle(BusinessSettingService $businessSettingService): void
    {
        $this->storeBusinessSetting(businessSettingService: $businessSettingService, type: 'timezone', value: 'Asia/Dhaka');
        $this->storeBusinessSetting(businessSettingService: $businessSettingService, type: 'country_code', value: 'BD');

        $recaptcha = getWebConfig(name: 'recaptcha');
        $recaptchaValue = json_encode(['status' => 0, 'site_key' => $recaptcha['site_key'], 'secret_key' => $recaptcha['secret_key']]);
        $this->storeBusinessSetting(businessSettingService: $businessSettingService, type: 'recaptcha', value: $recaptchaValue);

        Artisan::call('optimize:clear');
        $this->info('Local database settings refreshed successfully.');
    }

    private function storeBusinessSetting(BusinessSettingService $businessSettingService, string $type, string $value): void
    {
        $data = ['value' => $value];

        if (! $businessSettingService->exists(params: ['type' => $type])) {
            $data['created_at'] = now();
        }

        $businessSettingService->updateOrInsert(params: ['type' => $type], data: $data);
    }
}
