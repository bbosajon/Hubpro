<?php

namespace App\Console\Commands;

use App\Services\New\CustomerService;
use App\Traits\PlaywrightStorageStateTrait;
use Illuminate\Console\Command;

class E2eCustomerSession extends Command
{
    use PlaywrightStorageStateTrait;

    protected $signature = 'e2e:customer-session
        {--customer= : Customer id to log in as (default: the first active registered customer)}
        {--output=playwright/.auth/customer.json : Playwright storage state file to write}
        {--url= : Base URL the session cookie is issued for (default: app.playwright_base_url, PLAYWRIGHT_BASE_URL, or APP_URL; localhost, 127.0.0.1 or .test only)}';

    protected $description = 'Write a Playwright storage state holding a logged-in customer session (local and testing only)';

    public function handle(CustomerService $customerService): int
    {
        if (! $this->runsInTestEnvironment()) {
            return self::FAILURE;
        }

        $customer = $customerService->getList(
            dataLimit: 1,
            filters: [
                'is_active' => 1,
                CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true,
                ...($this->option('customer') !== null ? ['id' => (int) $this->option('customer')] : []),
            ],
            sortBy: CustomerService::SORT_OLDEST,
        )->first();

        if ($customer === null) {
            $this->error('No active customer found to log in as.');

            return self::FAILURE;
        }

        $host = $this->storageStateHost();

        if ($host === null) {
            return self::FAILURE;
        }

        $this->writeSessionStorageState(guard: 'customer', userId: $customer->getKey(), host: $host);
        $this->info("Customer #{$customer->getKey()} session written to {$this->option('output')}.");

        return self::SUCCESS;
    }
}
