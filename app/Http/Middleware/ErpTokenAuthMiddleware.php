<?php

namespace App\Http\Middleware;

use App\Enums\AuthErrorCode;
use App\Services\New\ErpApiTokenService;
use App\Traits\ApiResponseTrait;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ErpTokenAuthMiddleware
{
    use ApiResponseTrait;

    public function __construct(private readonly ErpApiTokenService $erpApiTokenService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $authHeader = (string) $request->header('Authorization', '');
        $apiKey = $request->header('X-API-KEY')
            ?? (str_starts_with($authHeader, 'Bearer ') ? substr($authHeader, 7) : null);
        $apiSecret = $request->header('X-API-SECRET');

        if (! $apiKey || ! $apiSecret) {
            return $this->unauthenticated(configKey: 'response.erp_credentials_not_provided', errorCode: AuthErrorCode::UNAUTHENTICATED);
        }

        $token = $this->erpApiTokenService->findActiveByApiKey(apiKey: $apiKey);
        $storedSecret = $token?->decryptedSecret();

        if (! $token || ! $storedSecret || ! hash_equals($storedSecret, $apiSecret)) {
            return $this->unauthenticated(configKey: 'response.erp_credentials_invalid', errorCode: AuthErrorCode::INVALID_CREDENTIALS);
        }

        $this->erpApiTokenService->recordUsage(token: $token);
        $request->attributes->set('erp_token', $token);

        return $next($request);
    }

    private function unauthenticated(string $configKey, string $errorCode): Response
    {
        return $this->authError(
            config: config($configKey),
            errorCode: $errorCode,
        )->header('WWW-Authenticate', 'Bearer');
    }
}
