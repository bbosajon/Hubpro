<?php

namespace App\Providers;

use App\Enums\CacheGroup;
use App\Exports\Queued\AdminAnalyticsExports;
use App\Exports\Queued\AdminReportExports;
use App\Exports\Queued\VendorReportExports;
use App\Models\CustomerSearch;
use App\Models\DeliverymanNotification;
use App\Models\DigitalProductOtpVerification;
use App\Models\ErpWebhookDelivery;
use App\Models\ErrorLogs;
use App\Models\GuestUser;
use App\Models\LedgerOutbox;
use App\Models\PasswordReset;
use App\Models\PhoneOrEmailVerification;
use App\Models\ProductRecentView;
use App\Models\RecentSearch;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\Cache\AppCache;
use App\Services\Courier\HostCourierCodAmountResolver;
use App\Services\Courier\HostCourierOwnerResolver;
use App\Services\Courier\HostCourierShipmentAccessResolver;
use App\Services\New\BusinessSettingService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\ProductPortfolioCountService;
use App\Services\New\QueueBacklogService;
use App\Services\New\ReportExportService;
use App\Services\ProductRecommendationService;
use App\Traits\AddonHelper;
use App\Traits\ThemeHelper;
use App\Traits\UpdateClass;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\Admin\BusinessModuleCountOrderComposer;
use App\View\Composers\Admin\HeaderComposer as AdminHeaderComposer;
use App\View\Composers\Admin\PeopleSidebarComposer;
use App\View\Composers\Admin\RetailSidebarComposer;
use App\View\Composers\Admin\SettingsSidebarComposer;
use App\View\Composers\Admin\SetupGuideComposer as AdminSetupGuideComposer;
use App\View\Composers\Admin\SidebarPinComposer as AdminSidebarPinComposer;
use App\View\Composers\Admin\SystemSettingsInlineMenuComposer;
use App\View\Composers\PanelSettingsComposer;
use App\View\Composers\Vendor\HeaderComposer as VendorHeaderComposer;
use App\View\Composers\Vendor\RetailSidebarComposer as VendorRetailSidebarComposer;
use App\View\Composers\Vendor\SetupGuideComposer as VendorSetupGuideComposer;
use App\View\Composers\Vendor\SidebarPinComposer as VendorSidebarPinComposer;
use App\View\Composers\Web\CartComposer;
use App\View\Composers\Web\CartSummaryComposer;
use App\View\Composers\Web\FooterComposer as WebFooterComposer;
use App\View\Composers\Web\HeaderComposer as WebHeaderComposer;
use App\View\Composers\Web\ProductFilterSidebarComposer;
use App\View\Composers\Web\ProfileSidebarComposer;
use App\View\Composers\Web\WishlistPanelComposer;
use App\View\Composers\Web\WishlistShopComposer;
use App\View\Composers\WebConfigComposer;
use Barryvdh\Debugbar\Console\ClearCommand as DebugbarClearCommand;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Closure;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Maatwebsite\Excel\Facades\Excel;
use Madnest\Madzipper\Madzipper;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;
use Modules\Courier\app\Contracts\CourierOwnerResolver;
use Modules\Courier\app\Contracts\CourierShipmentAccessResolver;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    use AddonHelper;
    use ThemeHelper;
    use UpdateClass;

    private const WEB_CONFIG_VIEW_PATTERNS = [
        'web-views.*',
        'layouts.front-end.*',
        'theme-views.*',
        'wholesale::themes.*',
        'auction::themes.*',
        'system-partials._analytics_script',
    ];

    private const PANEL_SETTINGS_VIEW_PATTERNS = [
        'layouts.admin.partials._style-partials',
        'layouts.admin.partials._firebase-script',
        'admin-views.auth.*',
        'vendor-views.auth.*',
        'errors.*',
        'errors::*',
    ];

    private const REPORT_CACHE_REFRESH_CRON = '*/8 * * * *';

    private const DAILY_SUMMARY_RECONCILE_DAYS = 400;

    private const SCHEDULED_DATABASE_WORKERS = ['high', 'default'];

    private const ADVANCED_SEARCH_MISSING_CRON = '3-59/10 * * * *';

    private const PASSPORT_ACCESS_TOKEN_DAYS = 365;

    private const PASSPORT_REFRESH_TOKEN_DAYS = 395;

    public const HTTP_CONNECT_TIMEOUT_SECONDS = 5;

    public const HTTP_TIMEOUT_SECONDS = 15;

    private const LOCAL_DEVELOPMENT_HOSTS = ['localhost', '127.0.0.1', '::1'];

    private const LOCAL_DEVELOPMENT_HOST_SUFFIXES = ['.test', '.localhost'];

    public function register(): void
    {
        $this->createMissingApplicationKey();
        $this->releaseLocalDevelopmentHostDomain();

        require_once app_path('Utils/retail-checkout-hooks.php');

        $loader = AliasLoader::getInstance();
        $loader->alias('Helper', Helpers::class);
        $loader->alias('Madzipper', Madzipper::class);
        $loader->alias('Excel', Excel::class);

        $this->app->singleton(ProductRecommendationService::class);

        $this->app->scoped(WebConfigComposer::class);
        $this->app->scoped(PanelSettingsComposer::class);
        $this->app->scoped(WebHeaderComposer::class);
        $this->app->scoped(WebFooterComposer::class);
        $this->app->scoped(CartComposer::class);
        $this->app->scoped(WishlistPanelComposer::class);
        $this->app->scoped(ProfileSidebarComposer::class);
        $this->app->scoped(RetailSidebarComposer::class);
        $this->app->scoped(PeopleSidebarComposer::class);
        $this->app->scoped(AdminHeaderComposer::class);
        $this->app->scoped(VendorRetailSidebarComposer::class);
        $this->app->scoped(VendorHeaderComposer::class);
        $this->app->scoped(AdminSetupGuideComposer::class);
        $this->app->scoped(AdminSidebarPinComposer::class);
        $this->app->scoped(VendorSetupGuideComposer::class);
        $this->app->scoped(VendorSidebarPinComposer::class);

        $this->app->singleton(BusinessModuleManager::class);

        $this->app->tag([
            AdminReportExports::class,
            AdminAnalyticsExports::class,
            VendorReportExports::class,
        ], ReportExportService::REGISTRY_TAG);

        if (addon_published_status('Courier') && interface_exists(CourierOwnerResolver::class)) {
            $this->app->bind(
                CourierOwnerResolver::class,
                HostCourierOwnerResolver::class,
            );
        }

        if (addon_published_status('Courier') && interface_exists(CourierShipmentAccessResolver::class)) {
            $this->app->bind(
                CourierShipmentAccessResolver::class,
                HostCourierShipmentAccessResolver::class,
            );
        }

        if (addon_published_status('Courier') && interface_exists(CourierCodAmountResolver::class)) {
            $this->app->bind(
                CourierCodAmountResolver::class,
                HostCourierCodAmountResolver::class,
            );
        }
    }

    private function releaseLocalDevelopmentHostDomain(): void
    {
        $hostDomain = strtolower(trim((string) config('app.host_domain')));

        if ($hostDomain === '' || ! $this->isLocalDevelopmentHost(host: $hostDomain)) {
            return;
        }

        config(['app.host_domain' => null]);
    }

    private function isLocalDevelopmentHost(string $host): bool
    {
        if (in_array($host, self::LOCAL_DEVELOPMENT_HOSTS, true)) {
            return true;
        }

        foreach (self::LOCAL_DEVELOPMENT_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function createMissingApplicationKey(): void
    {
        $environmentFile = $this->app->environmentFilePath();

        if (! empty(config('app.key')) || $this->app->runningUnitTests() || ! is_file($environmentFile) || ! is_writable($environmentFile)) {
            return;
        }

        $key = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $environment = file_get_contents($environmentFile);
        $environment = preg_match('/^APP_KEY=.*$/m', $environment)
            ? preg_replace('/^APP_KEY=.*$/m', 'APP_KEY='.$key, $environment)
            : 'APP_KEY='.$key.PHP_EOL.$environment;

        if (file_put_contents($environmentFile, $environment, LOCK_EX) !== false) {
            config(['app.key' => $key]);
        }
    }

    public function registerLazyLoadingGuard(): void
    {
        $mode = config('app.lazy_loading_guard');

        if (config('app.env') === 'production' || ! in_array($mode, ['log', 'throw'], true)) {
            Model::preventLazyLoading(false);
            Model::handleLazyLoadingViolationUsing(null);

            return;
        }

        Model::automaticallyEagerLoadRelationships(false);
        Model::preventLazyLoading();

        if ($mode === 'log') {
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
                Log::warning('Lazy loading violation', [
                    'model' => $model::class,
                    'relation' => $relation,
                    'url' => Request::fullUrl(),
                ]);
            });
        }
    }

    public function boot(): void
    {
        Schema::defaultStringLength(191);

        Passport::$clientUuids = false;
        Passport::tokensExpireIn(CarbonInterval::days(self::PASSPORT_ACCESS_TOKEN_DAYS));
        Passport::personalAccessTokensExpireIn(CarbonInterval::days(self::PASSPORT_ACCESS_TOKEN_DAYS));
        Passport::refreshTokensExpireIn(CarbonInterval::days(self::PASSPORT_REFRESH_TOKEN_DAYS));

        Http::globalOptions([
            'connect_timeout' => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
        ]);

        $this->registerCommandSchedules();
        $this->registerQueueFailureLogging();
        $this->registerQueueBusyLogging();
        $this->registerQueueJobMemoReset();
        $this->registerWebHeaderComposer();
        $this->registerWebFooterComposer();
        $this->registerCartDetailsComposer();
        $this->registerCartSummaryComposers();
        $this->registerWishlistPanelComposer();
        $this->registerWishlistShopComposer();
        $this->registerProductFilterSidebarComposer();
        $this->registerProfileSidebarComposer();
        $this->registerSetupGuideAndPinComposers();
        $this->registerSettingsMenuComposers();

        Model::automaticallyEagerLoadRelationships();
        $this->registerLazyLoadingGuard();

        if (addon_published_status('Builder')) {
            Vite::createAssetPathsUsing(function ($path, $secure = null) {
                if (DOMAIN_POINTED_DIRECTORY !== 'public') {
                    $path = 'public/'.ltrim($path, '/');
                }

                return asset($path, $secure);
            });
        }

        if (! in_array(request()->ip(), ['127.0.0.1', '::1']) && config('app.force_https')) {
            \URL::forceScheme('https');
        }

        $this->shareDeliveryPartnerServiceStatusWithCourierConfigScreens();

        if (isApplicationInstalled()) {
            $this->applyRuntimeSettings();

            if (! App::runningInConsole()) {
                $this->applyHttpSettings();
            }
        }

        Collection::macro('paginate', function ($perPage, $total = null, $page = null, $pageName = 'page') {
            $page = $page ?: LengthAwarePaginator::resolveCurrentPage($pageName);

            return new LengthAwarePaginator(
                $this->forPage($page, $perPage),
                $total ?: $this->count(),
                $perPage,
                $page,
                [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                    'pageName' => $pageName,
                ]
            );
        });

        $this->registerWhereHasInMacro();
    }

    private function registerWhereHasInMacro(): void
    {
        Builder::macro('whereHasIn', function (string $relation, ?Closure $constraint = null): Builder {
            $belongsTo = $this->getModel()->{$relation}();

            if (! $belongsTo instanceof BelongsTo) {
                return $this->whereHas($relation, $constraint);
            }

            $relatedKeys = $belongsTo->getRelated()->newQuery()->select($belongsTo->getQualifiedOwnerKeyName());

            if ($constraint !== null) {
                $constraint($relatedKeys);
            }

            return $this->whereIn($belongsTo->getQualifiedForeignKeyName(), $relatedKeys);
        });
    }

    protected function applyTimezone(mixed $timezone): void
    {
        if (is_string($timezone) && $timezone !== '' && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            Config::set('app.timezone', $timezone);
            date_default_timezone_set($timezone);
        }
    }

    protected function applyRuntimeSettings(): void
    {
        $this->applyTimezone(timezone: getWebConfig(name: 'timezone'));

        $storageConnectionType = getWebConfig(name: 'storage_connection_type') ?? 'public';
        Config::set('filesystems.storage_default', $storageConnectionType);

        if ($storageConnectionType === 's3') {
            $this->app->afterResolving('filesystem', fn () => $this->applyS3Credential());

            if ($this->app->resolved('filesystem')) {
                $this->applyS3Credential();
            }
        }
    }

    protected function applyS3Credential(): void
    {
        $credential = getWebConfig(name: 'storage_connection_s3_credential');

        if (! empty($credential)) {
            Config::set('filesystems.disks.s3', $credential);
        }
    }

    protected function applyHttpSettings(): void
    {
        Paginator::useBootstrap();

        Config::set('addon_admin_routes', $this->getAddonAdminRoutes());
        Config::set('get_payment_publish_status', $this->getPaymentPublishStatus());
        Config::set('get_theme_routes', $this->getThemeRoutesArray());

        $multiCurrency = getWebConfig(name: 'currency_model') === 'multi_currency';
        Config::set('builder.capabilities.currency', [
            'mode' => $multiCurrency ? 'multi' : 'single',
            'switcher' => $multiCurrency,
        ]);

        Config::set('builder.capabilities.location.map', ! empty(getWebConfig(name: 'map_api_key')));
        Config::set('builder.capabilities.auth.forgotPassword.modes', [
            $this->app->make(BusinessSettingService::class)->getCustomerForgotPasswordMethod(),
        ]);

        $this->adminSidebarLayoutCount();
        $this->vendorSidebarLayoutCount();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer(self::WEB_CONFIG_VIEW_PATTERNS, WebConfigComposer::class);
        View::composer(self::PANEL_SETTINGS_VIEW_PATTERNS, PanelSettingsComposer::class);
        View::composer('admin-views.vendor.partials._module-count-list', BusinessModuleCountOrderComposer::class);
    }

    protected function registerWebHeaderComposer(): void
    {
        View::composer(
            ['layouts.front-end.partials._header', 'theme-views.layouts.partials._header'],
            WebHeaderComposer::class,
        );
    }

    protected function registerWebFooterComposer(): void
    {
        View::composer(
            ['layouts.front-end.partials._footer', 'theme-views.layouts.partials._footer'],
            WebFooterComposer::class,
        );
    }

    protected function registerCartDetailsComposer(): void
    {
        View::composer(['web-views.cart._cart-details', 'theme-views.cart.cart-details'], CartComposer::class);
    }

    protected function registerCartSummaryComposers(): void
    {
        View::composer(
            [
                'layouts.front-end.partials._cart',
                'theme-views.layouts.partials._cart',
                'theme-views.layouts.partials._app-bar',
                'theme-views.layouts.partials._app-bar-common',
            ],
            CartSummaryComposer::class.'@composeHeader',
        );

        View::composer(
            [
                'web-views.cart._cart-details',
                'theme-views.cart.cart-details',
                'web-views.partials._order-summary',
                'theme-views.partials._order-summery',
            ],
            CartSummaryComposer::class.'@composeOrderSummary',
        );
    }

    protected function registerWishlistPanelComposer(): void
    {
        View::composer(
            [
                'layouts.front-end.partials._header-profile',
                'layouts.front-end.partials._wishlist',
                'layouts.front-end.partials._module-wishlist',
                'theme-views.layouts.partials._wishlist',
                'theme-views.layouts.partials._app-bar',
                'theme-views.layouts.partials._app-bar-common',
                'wholesale::themes.default.layouts.partials._wishlist',
                'wholesale::themes.theme_aster.layouts.partials._wishlist',
                'wholesale::themes.theme_aster.layouts.partials._app-bar',
            ],
            WishlistPanelComposer::class,
        );
    }

    protected function registerWishlistShopComposer(): void
    {
        View::composer('theme-views.partials._wish-list-data', WishlistShopComposer::class);
    }

    protected function registerProductFilterSidebarComposer(): void
    {
        View::composer(
            ['web-views.products.partials._filter-product-categories', 'theme-views.product.partials._filter-product-categories'],
            ProductFilterSidebarComposer::class.'@composeCategories',
        );
        View::composer(
            ['web-views.products.partials._filter-category-children', 'theme-views.product.partials._filter-category-children'],
            ProductFilterSidebarComposer::class.'@composeCategoryChildren',
        );
        View::composer(
            ['web-views.products.partials._filter-product-brands', 'theme-views.product.partials._filter-product-brands'],
            ProductFilterSidebarComposer::class.'@composeBrands',
        );
        View::composer(
            ['web-views.products.partials._filter-product-authors', 'theme-views.product.partials._filter-product-authors'],
            ProductFilterSidebarComposer::class.'@composeAuthors',
        );
        View::composer(
            ['web-views.products.partials._filter-publishing-houses', 'theme-views.product.partials._filter-publishing-houses'],
            ProductFilterSidebarComposer::class.'@composePublishingHouses',
        );
        View::composer(
            [
                'web-views.products.partials._filter-option-items',
                'theme-views.product.partials._filter-brand-items',
                'theme-views.product.partials._filter-author-items',
                'theme-views.product.partials._filter-publishing-house-items',
            ],
            ProductFilterSidebarComposer::class.'@composeOptionItems',
        );
    }

    protected function registerProfileSidebarComposer(): void
    {
        View::composer(
            [
                'web-views.partials._profile-aside',
                'theme-views.partials._profile-aside',
                'layouts.front-end.partials._header-profile',
                'layouts.front-end.partials._header',
            ],
            ProfileSidebarComposer::class,
        );
    }

    protected function registerCommandSchedules(): void
    {
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);

            $schedule->command('storage:index')
                ->daily()
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            if (config('queue.scheduled_worker')) {
                $this->registerQueueWorkerSchedules(schedule: $schedule);
            }

            foreach ($this->monitoredQueuesByBusyThreshold() as $busyThreshold => $queues) {
                $monitorCommand = 'queue:monitor '.implode(',', $queues).' --max='.$busyThreshold;

                $schedule->call(fn () => Artisan::call($monitorCommand))
                    ->name($monitorCommand)
                    ->everyFiveMinutes()
                    ->withoutOverlapping(expiresAt: 5)
                    ->onOneServer();
            }

            $schedule->command('queue:prune-failed --hours=168')
                ->daily()
                ->withoutOverlapping(expiresAt: 30)
                ->onOneServer();

            $schedule->command('ledger:reconcile')
                ->dailyAt('02:30')
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('ledger:verify')
                ->dailyAt('02:45')
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('ledger:post-outbox')
                ->everyMinute()
                ->when(fn (): bool => $this->hasWorkOrUnknown(hasWork: fn (): bool => app(LedgerOutboxService::class)->hasDueEntries()))
                ->withoutOverlapping(expiresAt: 10)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('ledger:sync-journal-figures')
                ->everyFiveMinutes()
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('ledger:sync-journal-figures --missing')
                ->hourlyAt(40)
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('wallet:expire-bonuses')
                ->hourly()
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('appcache:prune')
                ->dailyAt('03:05')
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('appcache:warm')
                ->everyMinute()
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('appcache:warm', ['--group' => CacheGroup::REPORTS])
                ->cron(self::REPORT_CACHE_REFRESH_CRON)
                ->withoutOverlapping(expiresAt: 30)
                ->onOneServer()
                ->runInBackground();

            $nextPromotionChangeAt = fn (): CarbonInterface => min(array_filter([
                app(FlashDealService::class)->getNextScheduleChangeAt(),
                app(StockClearanceSetupService::class)->getNextScheduleChangeAt(),
                now()->endOfDay(),
            ]));

            $schedule->call(fn () => AppCache::forgetGroupWhenDue(group: CacheGroup::PROMOTIONS, nextChangeAt: $nextPromotionChangeAt))
                ->everyMinute()
                ->name('appcache:promotions-due')
                ->withoutOverlapping(expiresAt: 5);

            $schedule->command('products:refresh-portfolio-counts')
                ->everyMinute()
                ->when(fn (): bool => $this->hasWorkOrUnknown(hasWork: fn (): bool => app(ProductPortfolioCountService::class)->isRefreshDue()))
                ->withoutOverlapping(expiresAt: 10)
                ->onOneServer()
                ->runInBackground();

            $schedule->call(fn () => Artisan::call('products:refresh-clearance-prices'))
                ->name('products:refresh-clearance-prices')
                ->everyMinute()
                ->withoutOverlapping(expiresAt: 5)
                ->onOneServer();

            $schedule->command('products:reconcile-aggregates')
                ->dailyAt('03:15')
                ->withoutOverlapping(expiresAt: 90)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('products:rebuild-facet-counts')
                ->dailyAt('03:25')
                ->withoutOverlapping(expiresAt: 30)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('reports:rebuild-daily-summaries', ['--days' => self::DAILY_SUMMARY_RECONCILE_DAYS])
                ->dailyAt('03:20')
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('exports:prune')
                ->dailyAt('03:25')
                ->withoutOverlapping(expiresAt: 30)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('advanced-search:rebuild', ['--missing' => true])
                ->cron(self::ADVANCED_SEARCH_MISSING_CRON)
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('advanced-search:rebuild')
                ->dailyAt('03:40')
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('model:prune', ['--model' => [
                GuestUser::class,
                ProductRecentView::class,
                RecentSearch::class,
                CustomerSearch::class,
                DeliverymanNotification::class,
                ErrorLogs::class,
                PasswordReset::class,
                PhoneOrEmailVerification::class,
                DigitalProductOtpVerification::class,
                ErpWebhookDelivery::class,
                LedgerOutbox::class,
            ]])
                ->dailyAt('03:45')
                ->withoutOverlapping(expiresAt: 120)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('product-views:prune')
                ->daily()
                ->withoutOverlapping(expiresAt: 60)
                ->onOneServer()
                ->runInBackground();

            $schedule->command('passport:purge')
                ->dailyAt('04:00')
                ->withoutOverlapping(expiresAt: 30)
                ->onOneServer()
                ->runInBackground();

            $schedule->call(fn () => $this->app['session']->driver()->getHandler()->gc(config('session.lifetime') * 60))
                ->name('session:gc')
                ->dailyAt('04:15')
                ->withoutOverlapping(expiresAt: 30);

            if (config('app.debug') && class_exists(DebugbarClearCommand::class)) {
                $schedule->command('debugbar:clear')
                    ->daily()
                    ->withoutOverlapping(expiresAt: 30)
                    ->runInBackground();
            }
        });
    }

    protected function registerQueueWorkerSchedules(Schedule $schedule): void
    {
        foreach (self::SCHEDULED_DATABASE_WORKERS as $workerName) {
            $worker = config('queue.workers.'.$workerName);

            if (! is_array($worker)) {
                continue;
            }

            $schedule->command(sprintf(
                'queue:work %s --queue=%s --stop-when-empty --tries=%d --timeout=%d --max-time=%d',
                $worker['connection'],
                implode(',', $worker['queues']),
                $worker['tries'],
                $worker['timeout'],
                $worker['max_time'],
            ))
                ->everyMinute()
                ->when(fn (): bool => $this->hasWorkOrUnknown(hasWork: fn (): bool => app(QueueBacklogService::class)->hasJobs(connection: $worker['connection'], queues: $worker['queues'])))
                ->withoutOverlapping(expiresAt: $worker['mutex_minutes'])
                ->onOneServer()
                ->runInBackground();
        }

        $exportsWorker = config('queue.workers.exports');

        if (! is_array($exportsWorker)) {
            return;
        }

        $schedule->exec(sprintf(
            '%s -d memory_limit=%dM %s queue:work %s --queue=%s --stop-when-empty --tries=%d --timeout=%d --max-time=%d --memory=%d',
            escapeshellarg(PHP_BINARY),
            $exportsWorker['memory'],
            escapeshellarg(base_path('artisan')),
            $exportsWorker['connection'],
            implode(',', $exportsWorker['queues']),
            $exportsWorker['tries'],
            $exportsWorker['timeout'],
            $exportsWorker['max_time'],
            $exportsWorker['memory'],
        ))
            ->everyMinute()
            ->when(fn (): bool => $this->hasWorkOrUnknown(hasWork: fn (): bool => app(QueueBacklogService::class)->hasJobs(connection: $exportsWorker['connection'], queues: $exportsWorker['queues'])))
            ->withoutOverlapping(expiresAt: $exportsWorker['mutex_minutes'])
            ->onOneServer()
            ->runInBackground();
    }

    private function hasWorkOrUnknown(Closure $hasWork): bool
    {
        try {
            return (bool) $hasWork();
        } catch (Throwable) {
            return true;
        }
    }

    protected function monitoredQueuesByBusyThreshold(): array
    {
        return collect(config('queue.workers'))
            ->flatMap(fn (array $worker) => array_map(fn (string $queue): array => [
                'name' => $worker['connection'].':'.$queue,
                'busy_threshold' => (int) config('queue.busy_thresholds.'.$queue, config('queue.busy_threshold')),
            ], $worker['queues']))
            ->groupBy('busy_threshold')
            ->map(fn (Collection $queues): array => $queues->pluck('name')->all())
            ->all();
    }

    protected function registerQueueBusyLogging(): void
    {
        Event::listen(QueueBusy::class, function (QueueBusy $event): void {
            Log::critical('Queue is backing up', [
                'connection' => $event->connection,
                'queue' => $event->queue,
                'size' => $event->size,
            ]);
        });
    }

    protected function registerQueueFailureLogging(): void
    {
        Queue::failing(function (JobFailed $event): void {
            Log::error('Queued job failed', [
                'job' => $event->job->resolveName(),
                'connection' => $event->connectionName,
                'queue' => $event->job->getQueue(),
                'exception' => $event->exception::class,
            ]);
        });
    }

    protected function registerQueueJobMemoReset(): void
    {
        Queue::before(fn () => RequestMemo::flush());
    }

    protected function shareDeliveryPartnerServiceStatusWithCourierConfigScreens(): void
    {
        View::composer(['courier::admin.config.index', 'courier::vendor.config.index'], function ($view) {
            $view->with('deliveryPartnerServiceEnabled', deliveryPartnerServiceAvailable(businessModule: deliveryPartnerRequestBusinessModule()));
        });
    }

    protected function adminSidebarLayoutCount(): void
    {
        View::composer('layouts.admin.partials.v2.sidebar.areas._retail', RetailSidebarComposer::class);
        View::composer('layouts.admin.partials.v2.sidebar.areas._people', PeopleSidebarComposer::class);
        View::composer('layouts.admin.partials.v2._header', AdminHeaderComposer::class);
    }

    protected function vendorSidebarLayoutCount(): void
    {
        View::composer('layouts.vendor.partials.v2.sidebar.areas._retail', VendorRetailSidebarComposer::class);
        View::composer('layouts.vendor.partials.v2._header', VendorHeaderComposer::class);
    }

    protected function registerSettingsMenuComposers(): void
    {
        View::composer('layouts.admin.partials.v2.sidebar.areas._settings', SettingsSidebarComposer::class);
        View::composer('admin-views.system-setup.system-settings-inline-menu', SystemSettingsInlineMenuComposer::class);
    }

    protected function registerSetupGuideAndPinComposers(): void
    {
        View::composer([
            'layouts.admin.partials.v2._side-bar',
            'layouts.admin.partials.v2._rail',
            'layouts.admin.partials.v2._setup-popover',
        ], AdminSetupGuideComposer::class);
        View::composer('layouts.admin.partials.v2._body', AdminSidebarPinComposer::class);
        View::composer([
            'layouts.vendor.partials.v2._side-bar',
            'layouts.vendor.partials.v2._rail',
            'layouts.vendor.partials.v2._setup-popover',
        ], VendorSetupGuideComposer::class);
        View::composer('layouts.vendor.partials.v2._body', VendorSidebarPinComposer::class);
    }
}
