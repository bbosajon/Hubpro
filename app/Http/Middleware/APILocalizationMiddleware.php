<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

class APILocalizationMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        App::setLocale(resolveActiveLanguage(code: (string) $request->header('lang', '')));

        return $next($request);
    }
}
