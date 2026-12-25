<?php

namespace App\Console\Commands;

use App\Services\New\AddonService;
use App\Traits\ReleasePackageTrait;
use App\Utils\Helpers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Madnest\Madzipper\Facades\Madzipper;

class InstallablePackage extends Command
{
    use ReleasePackageTrait;

    protected $signature = 'prepare:installable {--force : Build even when the tree is a git checkout}';

    protected $description = 'Create an installable package.';

    public function handle(AddonService $addonService): int
    {
        if (! $this->isVendorReadyForRelease()) {
            return self::FAILURE;
        }

        if (! $this->isInPlaceBuildConfirmed()) {
            return self::FAILURE;
        }

        $this->removeDevelopmentFiles();

        if (array_key_exists('debugbar:clear', Artisan::all())) {
            Artisan::call('debugbar:clear');
        }
        Artisan::call('optimize:clear');

        Helpers::remove_dir(base_path('storage/app/public'));
        Madzipper::make(base_path('installation/backup/public.zip'))->extractTo(base_path('storage/app'));

        $this->removeUnshippedThemes();
        $this->removeModules(moduleNames: self::SEPARATELY_SHIPPED_MODULES);

        if (! $addonService->deactivateShippedAddons() || ! $addonService->deactivateShippedModuleStatuses() || ! $addonService->writeDefaultActivationConfig()) {
            $this->error('The addon info, module statuses or activation config could not be written. Make Modules/, config/ and the project root writable, then run this command again.');

            return self::FAILURE;
        }

        copy(base_path('.env.example'), base_path('.env'));
        copy(base_path('installation/activate_install_routes.txt'), base_path('app/Providers/RouteServiceProvider.php'));

        return self::SUCCESS;
    }
}
