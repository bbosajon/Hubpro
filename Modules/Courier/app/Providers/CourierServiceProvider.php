<?php

namespace Modules\Courier\app\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Modules\Courier\app\Console\SyncCodRemittancesCommand;
use Modules\Courier\app\Console\SyncShipmentStatusesCommand;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;
use Modules\Courier\app\Contracts\CourierOwnerResolver;
use Modules\Courier\app\Contracts\CourierShipmentAccessResolver;
use Modules\Courier\app\Models\CourierWebhookLog;
use Modules\Courier\app\Services\BookingOwnerAccessResolver;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\Services\PlatformOwnerResolver;
use Modules\Courier\app\Services\RequestedCodAmountResolver;
use Modules\Courier\app\Support\CountryList;

class CourierServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Courier';

    protected string $moduleNameLower = 'courier';

    public function boot(): void
    {
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->registerAssets();
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));
        $this->registerCommandSchedules();

        if (! addon_published_status($this->moduleName)) {
            return;
        }

        $this->commands([SyncCodRemittancesCommand::class, SyncShipmentStatusesCommand::class]);
        $this->app->booted(function (): void {
            $schedule = $this->app->make(Schedule::class);
            $schedule->command('courier:sync-cod-remittances')->hourly()->withoutOverlapping(30)->onOneServer();
            $schedule->command('courier:sync-shipment-statuses')->everyThirtyMinutes()->withoutOverlapping(30)->onOneServer();
        });

        foreach (['send-to-courier', 'delivery-partner-selection'] as $viewName) {
            View::composer("courier::admin.{$viewName}", fn ($view) => $this->composeDeliveryPartner($view, 'admin.settings.courier.', 5));
            View::composer("courier::vendor.{$viewName}", fn ($view) => $this->composeDeliveryPartner($view, 'vendor.courier.', 4));
        }
    }

    private function composeDeliveryPartner($view, string $routePrefix, int $bootstrapVersion): void
    {
        $order = $view->getData()['courierOrder'] ?? null;
        $registry = $this->registryForOrder(order: $order);
        $enabledOptions = $this->withOrderAmounts(options: $registry->enabledOptions(), order: $order);

        $view->with('courierProviders', $enabledOptions);
        $view->with('courierCountries', CountryList::options());
        $view->with('courierBs', $bootstrapVersion);

        $view->with('courierRoutes', [
            'dispatch' => $routePrefix.'dispatch',
            'revise' => $routePrefix.'revise',
            'estimate' => $routePrefix.'estimate',
            'stores' => $routePrefix.'locations.stores',
            'cities' => $routePrefix.'locations.cities',
            'zones' => $routePrefix.'locations.zones',
            'areas' => $routePrefix.'locations.areas',
            'track' => $routePrefix.'track',
            'cod_remittance' => $routePrefix.'cod-remittance',
        ]);

        $shipment = is_array($order) && isset($order['id'])
            ? $this->app->make(CourierService::class)->shipmentDetailsFor((string) $order['id'], $registry->owner())
            : null;

        $activeProvider = $shipment['provider'] ?? null;
        $panelMayDispatch = (bool) (is_array($order) ? ($order['can_dispatch'] ?? true) : true);
        $ownedByCaller = $panelMayDispatch && (bool) ($shipment['can_manage'] ?? false);

        $selectableProviders = array_values(array_filter(
            $enabledOptions,
            static fn (array $provider): bool => $provider['id'] !== $activeProvider,
        ));

        $view->with('courierShipment', $shipment);
        $view->with('courierActiveProvider', $activeProvider);
        $view->with('courierDispatchDetails', $shipment['dispatch_details'] ?? []);
        $canSwitch = $ownedByCaller && $selectableProviders !== [];

        $view->with('courierCanSwitch', $canSwitch);
        $view->with('courierCanRevise', $ownedByCaller);
        $view->with('courierSelectableProviders', $shipment === null ? $enabledOptions : $selectableProviders);
        $view->with('courierDispatchAvailable', $shipment === null ? $panelMayDispatch : ($canSwitch || $ownedByCaller));
        $view->with('courierCanRecordCodRemittance', $ownedByCaller && (bool) ($shipment['is_cod_remittance_due'] ?? false) && Route::has($routePrefix.'cod-remittance'));
    }

    private function withOrderAmounts(array $options, mixed $order): array
    {
        $hostOrderReference = is_array($order) && isset($order['id']) ? (string) $order['id'] : null;
        $amounts = $this->app->make(CourierCodAmountResolver::class);

        return array_map(static function (array $option) use ($amounts, $hostOrderReference): array {
            $isCollectable = $amounts->canCollectIn(currency: $option['currency']);

            return $option + [
                'can_collect_cash' => $isCollectable,
                'cod_amount' => $amounts->resolveCodAmount(hostOrderReference: $hostOrderReference, currency: $option['currency'], decimals: $option['cod_amount_decimals']),
                'order_value' => $amounts->resolveOrderValue(hostOrderReference: $hostOrderReference, currency: $option['currency']),
                'cash_collection_notice' => $isCollectable ? null : translate('This delivery partner collects cash in :currency, which is not an active currency in this store. Add :currency with its exchange rate under multi currency, or send the order with nothing to collect.', ['currency' => (string) $option['currency']]),
            ];
        }, $options);
    }

    private function registryForOrder(mixed $order): ProviderRegistry
    {
        $registry = $this->app->make(ProviderRegistry::class);
        $businessModule = is_array($order) ? ($order['business_module'] ?? null) : null;

        return is_string($businessModule) && $businessModule !== ''
            ? $registry->forBusinessModule($businessModule)
            : $registry;
    }

    public function register(): void
    {
        if (! addon_published_status($this->moduleName)) {
            return;
        }

        $this->app->register(RouteServiceProvider::class);

        $this->app->bindIf(CourierOwnerResolver::class, PlatformOwnerResolver::class);
        $this->app->bindIf(CourierShipmentAccessResolver::class, BookingOwnerAccessResolver::class);
        $this->app->bindIf(CourierCodAmountResolver::class, RequestedCodAmountResolver::class);

        $this->app->singleton(ProviderRegistry::class);
        $this->app->singleton(CourierService::class);
    }

    protected function registerCommandSchedules(): void
    {
        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('model:prune', ['--model' => [CourierWebhookLog::class]])
                ->dailyAt('03:40')
                ->withoutOverlapping(30)
                ->onOneServer()
                ->runInBackground();
        });
    }

    protected function registerAssets(): void
    {
        $this->publishes([
            module_path($this->moduleName, 'module-assets') => public_path('Modules/Courier/module-assets'),
        ], 'courier-assets');
    }

    protected function registerConfig(): void
    {
        $this->publishes([module_path($this->moduleName, 'config/config.php') => config_path($this->moduleNameLower.'.php')], 'config');
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/config.php'), $this->moduleNameLower);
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
