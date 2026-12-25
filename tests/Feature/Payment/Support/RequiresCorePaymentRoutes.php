<?php

namespace Tests\Feature\Payment\Support;

use Illuminate\Routing\Route;

trait RequiresCorePaymentRoutes
{
    protected function requireCorePaymentRoutes(string ...$uris): void
    {
        $coreUris = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with((string) $route->getControllerClass(), 'App\\Http\\Controllers\\Payment_Methods\\'))
            ->map(fn (Route $route): string => $route->uri());

        foreach ($uris as $uri) {
            if (! $coreUris->contains($uri)) {
                $this->markTestSkipped("Requires the core payment route {$uri}; the published Gateways addon replaces routes/payment/routes.php on this install.");
            }
        }
    }
}
