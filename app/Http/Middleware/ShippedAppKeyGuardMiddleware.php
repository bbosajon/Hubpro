<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ShippedAppKeyGuardMiddleware
{
    public const SHIPPED_KEY_FINGERPRINTS = [
        '3c31a00b8939d8414babfdd1189a5fd229c14cf0ef270ac1949ca56ae57a0fa6',
        'c04921b0eda63e4a532c09270e78c5f9067128ff89d29789ad7f5f916111ba87',
    ];

    private const INSTALLER_PATHS = ['step*', 'database_installation', 'import_sql', 'force-import-sql', 'system_settings', 'purchase_code'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->usesShippedKey() && ! $request->is(self::INSTALLER_PATHS)) {
            return response()->view('errors.shipped-app-key', [], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $next($request);
    }

    private function usesShippedKey(): bool
    {
        $configuredFingerprints = config('app.shipped_app_key_fingerprints');

        if ($configuredFingerprints === null && app()->environment('local', 'testing')) {
            return false;
        }

        $fingerprint = hash('sha256', (string) config('app.key'));

        foreach ($configuredFingerprints ?? self::SHIPPED_KEY_FINGERPRINTS as $shipped) {
            if (hash_equals((string) $shipped, $fingerprint)) {
                return true;
            }
        }

        return false;
    }
}
