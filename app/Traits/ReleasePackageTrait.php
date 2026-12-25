<?php

namespace App\Traits;

use Illuminate\Support\Facades\File;

trait ReleasePackageTrait
{
    private const DEVELOPMENT_DIRECTORIES = ['.claude', '.idea', 'build', 'public/build', 'docs', 'database/seeders/development', 'tests-e2e', 'tests/load', 'playwright', 'playwright-report', 'test-results'];

    private const DEVELOPMENT_FILES = ['database/seeders/DevelopmentSeeder.php', 'CLAUDE.md', 'playwright.config.ts'];

    private const MODULE_DEVELOPMENT_FILES = ['CLAUDE.md'];

    private const LOCAL_SECRET_FILE_PATTERNS = ['storage/*.key', 'storage/app/apple-login/*', 'storage/app/addon-installations.json', 'config/system-addons.php'];

    private const STORAGE_DIRECTORY = 'storage';

    private const SHIPPED_STORAGE_FILES = ['storage/.htaccess', 'storage/app/public/.htaccess', 'storage/framework/maintenance.php', 'storage/data/sidebar-search.json'];

    private const STORAGE_PLACEHOLDER_FILE = '.gitignore';

    private const SHIPPED_THEMES = ['default', 'theme_aster'];

    private const SEPARATELY_SHIPPED_MODULES = ['ApiPlayground', 'Auction', 'Gateways', 'Builder', 'Wholesale'];

    private const BOOTSTRAP_CACHE_FILES = 'bootstrap/cache/*.php';

    private const ENVIRONMENT_FILE = '.env';

    private const GIT_DIRECTORY = '.git';

    private function isVendorReadyForRelease(): bool
    {
        if (! $this->hasDevPackagesInstalled()) {
            return true;
        }

        if (app()->isLocal()) {
            $this->warn('vendor/ contains dev packages. Building anyway because APP_ENV is local; this package is for local use only.');

            return true;
        }

        $this->error('vendor/ contains dev packages. Run "composer install --no-dev --optimize-autoloader" first, then run this command again.');

        return false;
    }

    private function hasDevPackagesInstalled(): bool
    {
        $installedPackages = base_path('vendor/composer/installed.json');

        if (! is_file($installedPackages)) {
            return true;
        }

        $manifest = json_decode(file_get_contents($installedPackages), true);

        return ! is_array($manifest) || ($manifest['dev'] ?? true) !== false;
    }

    private function isInPlaceBuildConfirmed(): bool
    {
        if (file_exists(base_path(self::GIT_DIRECTORY)) && ! $this->option('force')) {
            $this->error('This command rewrites '.base_path().' in place (it deletes .env, local storage files and addon activation). This tree is a git checkout: run it on a fresh export or copy, or pass --force.');

            return false;
        }

        return ! $this->input->isInteractive()
            || $this->confirm('This rewrites '.base_path().' in place and deletes .env, local storage files and addon activation. Continue?');
    }

    private function removeDevelopmentFiles(): void
    {
        if (is_link(base_path('build'))) {
            unlink(base_path('build'));
        }

        foreach (self::DEVELOPMENT_DIRECTORIES as $directory) {
            File::deleteDirectory(base_path($directory));
        }

        File::delete(array_map(base_path(...), self::DEVELOPMENT_FILES));

        foreach (self::MODULE_DEVELOPMENT_FILES as $fileName) {
            File::delete(glob(base_path('Modules/*/'.$fileName)) ?: []);
        }

        $this->removeLocalSecretFiles();
        $this->removeLocalStorageFiles();
        $this->removeBootstrapCacheFiles();
    }

    private function removeBootstrapCacheFiles(): void
    {
        File::delete(glob(base_path(self::BOOTSTRAP_CACHE_FILES)) ?: []);
    }

    private function removeLocalSecretFiles(): void
    {
        foreach (self::LOCAL_SECRET_FILE_PATTERNS as $pattern) {
            File::delete(glob(base_path($pattern)) ?: []);
        }
    }

    private function removeLocalStorageFiles(): void
    {
        $storagePath = base_path(self::STORAGE_DIRECTORY);

        if (! File::isDirectory($storagePath)) {
            return;
        }

        foreach (File::allFiles(directory: $storagePath, hidden: true) as $file) {
            $relativePath = self::STORAGE_DIRECTORY.'/'.str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
            $isShipped = $file->getFilename() === self::STORAGE_PLACEHOLDER_FILE || in_array($relativePath, self::SHIPPED_STORAGE_FILES, true);

            if (! $isShipped) {
                File::delete($file->getPathname());
            }
        }
    }

    private function removeUnshippedThemes(): void
    {
        foreach (glob(base_path('resources/themes/*'), GLOB_ONLYDIR) ?: [] as $directory) {
            if (! in_array(basename($directory), self::SHIPPED_THEMES, true)) {
                File::deleteDirectory($directory);
            }
        }
    }

    private function removeModules(array $moduleNames): void
    {
        foreach ($moduleNames as $moduleName) {
            File::deleteDirectory(base_path('Modules/'.$moduleName));
            File::deleteDirectory(public_path('Modules/'.$moduleName));
        }
    }

    private function removeEnvironmentFile(): void
    {
        File::delete(base_path(self::ENVIRONMENT_FILE));
    }
}
