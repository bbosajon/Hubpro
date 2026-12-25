<?php

namespace App\Http\Middleware;

use App\Utils\Helpers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CurrencySessionMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (isApplicationInstalled()) {
            Helpers::currency_load();
        }

        return $next($request);
    }
}
