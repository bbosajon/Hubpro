<?php

namespace App\Http\Middleware;

use App\Services\Cache\AppCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StorefrontCacheCopyMiddleware
{
    private const PANEL_PATHS = ['admin', 'admin/*', 'vendor', 'vendor/*'];

    public function handle(Request $request, Closure $next): Response
    {
        AppCache::keepCatalogCopiesAcrossWrites(isKept: ! $request->is(...self::PANEL_PATHS));

        try {
            return $next($request);
        } finally {
            AppCache::keepCatalogCopiesAcrossWrites(isKept: false);
        }
    }
}
