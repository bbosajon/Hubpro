<?php

namespace App\Console\Commands;

use App\Services\New\AddonService;
use App\Traits\ReleasePackageTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class UpdatePackage extends Command
{
    use ReleasePackageTrait;

    protected $signature = 'prepare:updatable {--force : Build even when the tree is a git checkout}';

    protected $description = 'Create an updatable package.';

    public function handle(AddonService $addonService): int
    {
        if (! $this->isVendorReadyForRelease()) {
            return self::FAILURE;
        }

        if (! $this->isInPlaceBuildConfirmed()) {
            return self::FAILURE;
        }

        if (array_key_exists('debugbar:clear', Artisan::all())) {
            Artisan::call('debugbar:clear');
        }
        Artisan::call('optimize:clear');

        $this->removeUnshippedThemes();
        $this->removeModules(moduleNames: self::SEPARATELY_SHIPPED_MODULES);
        $this->removeDevelopmentFiles();
        $this->removeEnvironmentFile();

        if (! $addonService->convertShippedAddonsToReleaseInfo() || ! $addonService->removeShippedModuleStatuses()) {
            $this->error('The addon release info or module statuses could not be written. Make Modules/ and the project root writable, then run this command again.');

            return self::FAILURE;
        }

        copy(base_path('installation/activate_update_routes.txt'), base_path('app/Providers/RouteServiceProvider.php'));

        return self::SUCCESS;
    }
}
