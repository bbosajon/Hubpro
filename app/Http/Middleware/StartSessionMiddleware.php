<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

class StartSessionMiddleware extends StartSession
{
    private const NON_PAGE_ROUTE_NAMES = [
        'g-recaptcha-session-store',
        'contact.captcha',
        'recaptcha',
    ];

    private const PAGE_FETCH_DESTINATIONS = [
        'document',
        'iframe',
        'frame',
    ];

    public function __construct(SessionManager $manager, ?callable $cacheFactoryResolver = null)
    {
        parent::__construct($manager, $cacheFactoryResolver ?? fn (): CacheFactory => app(CacheFactory::class));
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        if (! $this->isPageNavigation(request: $request)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }

    private function isPageNavigation(Request $request): bool
    {
        $route = $request->route();

        if ($route instanceof Route && in_array($route->getName(), self::NON_PAGE_ROUTE_NAMES, true)) {
            return false;
        }

        $fetchDestination = $request->headers->get('Sec-Fetch-Dest');

        return $fetchDestination === null || in_array($fetchDestination, self::PAGE_FETCH_DESTINATIONS, true);
    }
}
