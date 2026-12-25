<?php

namespace App\Console\Commands;

use App\Services\New\VendorService;
use App\Traits\PlaywrightStorageStateTrait;
use Illuminate\Console\Command;

class E2eVendorSession extends Command
{
    use PlaywrightStorageStateTrait;

    protected $signature = 'e2e:vendor-session
        {--vendor= : Vendor id to log in as (default: the first approved vendor with a shop)}
        {--output=playwright/.auth/vendor.json : Playwright storage state file to write}
        {--url= : Base URL the session cookie is issued for (default: app.playwright_base_url, PLAYWRIGHT_BASE_URL, or APP_URL; localhost, 127.0.0.1 or .test only)}';

    protected $description = 'Write a Playwright storage state holding a logged-in vendor session (local and testing only)';

    public function handle(VendorService $vendorService): int
    {
        if (! $this->runsInTestEnvironment()) {
            return self::FAILURE;
        }

        $vendor = $vendorService->getList(
            dataLimit: 1,
            filters: [
                'status' => VendorService::STATUS_APPROVED,
                VendorService::FILTER_HAS_SHOP => true,
                ...($this->option('vendor') !== null ? ['id' => (int) $this->option('vendor')] : []),
            ],
            sortBy: VendorService::SORT_OLDEST,
        )->first();

        if ($vendor === null) {
            $this->error('No approved vendor with a shop found to log in as.');

            return self::FAILURE;
        }

        $host = $this->storageStateHost();

        if ($host === null) {
            return self::FAILURE;
        }

        $this->writeSessionStorageState(guard: 'seller', userId: $vendor->getKey(), host: $host);
        $this->info("Vendor #{$vendor->getKey()} session written to {$this->option('output')}.");

        return self::SUCCESS;
    }
}
