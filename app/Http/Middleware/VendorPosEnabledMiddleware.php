<?php

namespace App\Http\Middleware;

use App\Services\New\VendorService;
use App\Traits\ApiResponseTrait;
use Closure;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VendorPosEnabledMiddleware
{
    use ApiResponseTrait;

    private const DEFAULT_API_RESPONSE_KEY = 'pos_access_denied';

    public function __construct(private readonly VendorService $vendorService) {}

    public function handle(Request $request, Closure $next, ?string $apiResponseKey = null): Response
    {
        $apiSeller = $request->attributes->get('seller');
        $vendorId = (int) ($apiSeller?->id ?? auth('seller')->id());

        if ($this->vendorService->isPosEnabled(vendorId: $vendorId)) {
            return $next($request);
        }

        if ($apiSeller !== null) {
            return $this->responseFormatter(config: config('response.'.($apiResponseKey ?? self::DEFAULT_API_RESPONSE_KEY)));
        }

        $message = translate('Access denied!!');

        if ($request->isMethod('GET') && ! $request->ajax() && ! $request->expectsJson()) {
            ToastMagic::warning($message);

            return redirect()->route('vendor.retail.dashboard.index');
        }

        ToastMagic::error($message);

        return response()->json(['status' => 'error', 'message' => $message]);
    }
}
