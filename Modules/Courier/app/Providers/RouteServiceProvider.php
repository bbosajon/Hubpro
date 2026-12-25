<?php

namespace Modules\Courier\app\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const LIMITER_WEBHOOK = 'courier-webhook';

    private const DEFAULT_WEBHOOK_REQUESTS_PER_MINUTE = 120;

    protected string $moduleNamespace = 'Modules\Courier\app\Http\Controllers';

    public function boot(): void
    {
        RateLimiter::for(self::LIMITER_WEBHOOK, function (Request $request): Limit {
            $perMinute = (int) config('courier.webhook.requests_per_minute', self::DEFAULT_WEBHOOK_REQUESTS_PER_MINUTE);

            return Limit::perMinute(max(1, $perMinute))->by($request->ip().'|'.$request->route('provider'));
        });

        parent::boot();
    }

    public function map(): void
    {
        $this->mapWebhookRoutes();

        $registerHostRoutes = function (): void {
            $this->mapSellerApiRoutes();
            $this->mapAdminRoutes();
            $this->mapVendorRoutes();
        };

        $hostDomain = config('app.host_domain');

        $hostDomain
            ? Route::domain($hostDomain)->group($registerHostRoutes)
            : $registerHostRoutes();
    }

    protected function mapSellerApiRoutes(): void
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/seller_api.php'));

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/rest_api/v6/seller.php'));

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/rest_api/v6/wholesale_seller.php'));
    }

    protected function mapWebhookRoutes(): void
    {
        Route::middleware('api')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/webhook.php'));
    }

    protected function mapAdminRoutes(): void
    {
        Route::middleware('web')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/admin.php'));
    }

    protected function mapVendorRoutes(): void
    {
        Route::middleware('web')
            ->namespace($this->moduleNamespace)
            ->group(module_path('Courier', '/routes/vendor.php'));
    }
}
