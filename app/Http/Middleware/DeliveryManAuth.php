<?php

namespace App\Http\Middleware;

use App\Services\New\Auth\DeliverymanAuthService;
use Closure;
use Illuminate\Http\Request;

class DeliveryManAuth
{
    public function __construct(private readonly DeliverymanAuthService $deliverymanAuthService) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $token = explode(' ', $request->header('authorization'));
        if (count($token) > 1 && strlen($token[1]) > 30) {
            $deliveryMan = $this->deliverymanAuthService->findByAccessToken(token: $token[1]);
            if (isset($deliveryMan)) {
                $request['delivery_man'] = $deliveryMan;

                return $next($request);
            }
        }

        return response()->json([
            'auth-001' => translate('Your existing session token does not authorize you anymore'),
        ], 401);
    }
}
