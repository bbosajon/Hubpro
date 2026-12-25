<?php

namespace Modules\TaxModule\app\Providers;

use App\Enums\CacheGroup;
use App\Observers\Cache\CacheGroupObserver;
use App\Services\New\ReportExportService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Modules\TaxModule\app\Exports\Queued\Exports;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Models\Taxable;
use Modules\TaxModule\app\Models\TaxAdditionalSetup;

class TaxModuleServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'TaxModule';

    protected string $moduleNameLower = 'taxmodule';

    public function boot(): void
    {
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));

        CacheGroupObserver::watch(model: Tax::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: SystemTaxSetup::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: TaxAdditionalSetup::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: Taxable::class, groups: [CacheGroup::SETTINGS]);
    }

    public function register(): void
    {
        $this->app->register(RouteServiceProvider::class);

        $this->app->tag([Exports::class], ReportExportService::REGISTRY_TAG);
    }

    public function registerTranslations(): void
    {
        $langPath = resource_path('lang/modules/'.$this->moduleNameLower);

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->moduleNameLower);
            $this->loadJsonTranslationsFrom($langPath);
        } else {
            $this->loadTranslationsFrom(module_path($this->moduleName, 'lang'), $this->moduleNameLower);
            $this->loadJsonTranslationsFrom(module_path($this->moduleName, 'lang'));
        }
    }

    protected function registerConfig(): void
    {
        $this->publishes([module_path($this->moduleName, 'config/config.php') => config_path($this->moduleNameLower.'.php')], 'config');
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/config.php'), $this->moduleNameLower);
    }

    public function registerViews(): void
    {
        $viewPath = resource_path('views/modules/'.$this->moduleNameLower);
        $sourcePath = module_path($this->moduleName, 'resources/views');

        $this->publishes([$sourcePath => $viewPath], ['views', $this->moduleNameLower.'-module-views']);

        $this->loadViewsFrom(array_merge($this->getPublishableViewPaths(), [$sourcePath]), $this->moduleNameLower);

        $componentNamespace = str_replace('/', '\\', config('modules.namespace').'\\'.$this->moduleName.'\\'.config('modules.paths.generator.component-class.path'));
        Blade::componentNamespace($componentNamespace, $this->moduleNameLower);
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];
        foreach (config('view.paths') as $path) {
            if (is_dir($path.'/modules/'.$this->moduleNameLower)) {
                $paths[] = $path.'/modules/'.$this->moduleNameLower;
            }
        }

        return $paths;
    }
}
