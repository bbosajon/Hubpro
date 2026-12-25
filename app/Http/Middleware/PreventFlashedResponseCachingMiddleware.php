<?php

namespace App\Http\Middleware;

use Closure;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PreventFlashedResponseCachingMiddleware
{
    private const FLASHED_SESSION_KEYS = [ToastMagic::SESSION_KEY, 'errors'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->isRenderingFlashedMessages($request, $response)) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        return $response;
    }

    private function isRenderingFlashedMessages(Request $request, Response $response): bool
    {
        if (! $request->hasSession() || $response->isRedirection()) {
            return false;
        }

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse || $response instanceof JsonResponse) {
            return false;
        }

        return $request->session()->hasAny(self::FLASHED_SESSION_KEYS);
    }
}
