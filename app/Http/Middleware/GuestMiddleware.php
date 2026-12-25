<?php

namespace App\Http\Middleware;

use App\Services\New\GuestUserService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GuestMiddleware
{
    public function __construct(private readonly GuestUserService $guestUserService) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->hasBusinessSettings() || Auth::guard('customer')->check() || session('guest_id')) {
            return $next($request);
        }

        $guestUser = $this->guestUserService->create(data: ['ip_address' => $request->ip()]);

        session()->put('guest_id', $guestUser?->id);

        return $next($request);
    }

    private function hasBusinessSettings(): bool
    {
        return isApplicationInstalled();
    }
}
