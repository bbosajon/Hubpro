<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class DatabaseRefreshMiddleware
{
    private const DEMO_MODE = 'demo';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.mode') !== self::DEMO_MODE) {
            return $next($request);
        }

        if (Cache::get('demo_database_refresh')) {
            if (! $request->expectsJson()) {
                abort(503, 'Service Unavailable');
            }

            return response()->json([
                'code' => 503,
                'message' => 'System database is being refreshed, please keep patience. System will be up in 2 minutes....',
            ], 503);
        }

        return $next($request);
    }
}
