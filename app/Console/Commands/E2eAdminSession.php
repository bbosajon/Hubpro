<?php

namespace App\Console\Commands;

use App\Services\New\AdminService;
use App\Traits\PlaywrightStorageStateTrait;
use Illuminate\Console\Command;

class E2eAdminSession extends Command
{
    use PlaywrightStorageStateTrait;

    protected $signature = 'e2e:admin-session
        {--admin= : Admin id to log in as (default: the first active super admin)}
        {--output=playwright/.auth/admin.json : Playwright storage state file to write}
        {--url= : Base URL the session cookie is issued for (default: app.playwright_base_url, PLAYWRIGHT_BASE_URL, or APP_URL; localhost, 127.0.0.1 or .test only)}';

    protected $description = 'Write a Playwright storage state holding a logged-in admin session (local and testing only)';

    public function handle(AdminService $adminService): int
    {
        if (! $this->runsInTestEnvironment()) {
            return self::FAILURE;
        }

        $admin = $this->option('admin') !== null
            ? $adminService->findBy(params: ['id' => (int) $this->option('admin'), 'status' => 1])
            : $adminService->findBy(params: ['admin_role_id' => AdminService::ROLE_SUPER_ADMIN, 'status' => 1]);

        if ($admin === null) {
            $this->error('No active admin found to log in as.');

            return self::FAILURE;
        }

        $host = $this->storageStateHost();

        if ($host === null) {
            return self::FAILURE;
        }

        $this->writeSessionStorageState(guard: 'admin', userId: $admin->getKey(), host: $host);
        $this->info("Admin #{$admin->getKey()} session written to {$this->option('output')}.");

        return self::SUCCESS;
    }
}
