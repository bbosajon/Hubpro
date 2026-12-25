<?php

namespace App\Http\Middleware;

use App\Services\New\Auth\VendorAuthService;
use Closure;
use Illuminate\Http\Request;

class SellerApiAuthMiddleware
{
    public function __construct(private readonly VendorAuthService $vendorAuthService) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $token = explode(' ', $request->header('authorization'));
        if (count($token) > 1 && strlen($token[1]) > 30) {
            $seller = $this->vendorAuthService->findByAccessToken(token: $token[1]);
            if (isset($seller) && $this->vendorAuthService->accountStatusReason(account: $seller) === null) {
                $request['seller'] = $seller;

                return $next($request);
            }
        }

        return response()->json([
            'auth-001' => translate('Your existing session token does not authorize you anymore'),
        ], 401);
    }
}
