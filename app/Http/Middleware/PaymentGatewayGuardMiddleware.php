<?php

namespace App\Http\Middleware;

use App\Services\PaymentGateway\AddonGatewayRequestGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

class PaymentGatewayGuardMiddleware
{
    public function __construct(private readonly AddonGatewayRequestGuard $requestGuard) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        return $route instanceof Route
            ? $this->requestGuard->handle(request: $request, route: $route, next: $next)
            : $next($request);
    }
}
