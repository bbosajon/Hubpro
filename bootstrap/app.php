<?php

use App\Enums\AuthErrorCode;
use App\Http\Controllers\Payment_Methods\SslCommerzPaymentController;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\APIGuestMiddleware;
use App\Http\Middleware\APILocalizationMiddleware;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CanonicalHostMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Middleware\CurrencySessionMiddleware;
use App\Http\Middleware\CustomerMiddleware;
use App\Http\Middleware\DatabaseRefreshMiddleware;
use App\Http\Middleware\DeliveryManAuth;
use App\Http\Middleware\DeliveryPartnerConfigMiddleware;
use App\Http\Middleware\DeliveryPartnerServiceMiddleware;
use App\Http\Middleware\DetectMobile;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\ErpTokenAuthMiddleware;
use App\Http\Middleware\GuestMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdempotencyKeyMiddleware;
use App\Http\Middleware\InstallationMiddleware;
use App\Http\Middleware\Localization;
use App\Http\Middleware\LogUserBrowsingNavigationMiddleware;
use App\Http\Middleware\MaintenanceModeMiddleware;
use App\Http\Middleware\ModulePermissionMiddleware;
use App\Http\Middleware\PaymentGatewayGuardMiddleware;
use App\Http\Middleware\PreventFlashedResponseCachingMiddleware;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\SellerApiAuthMiddleware;
use App\Http\Middleware\SellerMiddleware;
use App\Http\Middleware\ShippedAppKeyGuardMiddleware;
use App\Http\Middleware\StartSessionMiddleware;
use App\Http\Middleware\StorefrontCacheCopyMiddleware;
use App\Http\Middleware\V6\DeliveryManApiAuthMiddleware;
use App\Http\Middleware\V6\VendorApiAuthMiddleware;
use App\Http\Middleware\VendorDeliveryPartnerConfigMiddleware;
use App\Http\Middleware\VendorDeliveryPartnerSetupMiddleware;
use App\Http\Middleware\VendorPosEnabledMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Support\DomainPointedDirectory;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\CheckForMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

if (defined('DOMAIN_POINTED_DIRECTORY') && ! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
    DomainPointedDirectory::recordWebDirectory(basePath: dirname(__DIR__), directory: DOMAIN_POINTED_DIRECTORY);
}

if (! defined('DOMAIN_POINTED_DIRECTORY')) {
    define('DOMAIN_POINTED_DIRECTORY', (static function (): string {
        $runtimeDirectory = $_SERVER['DOMAIN_POINTED_DIRECTORY'] ?? $_ENV['DOMAIN_POINTED_DIRECTORY'] ?? getenv('DOMAIN_POINTED_DIRECTORY');

        return DomainPointedDirectory::getConsoleDirectory(
            basePath: dirname(__DIR__),
            runtimeValue: is_string($runtimeDirectory) ? $runtimeDirectory : null,
        );
    })());
}

(static function (string $basePath): void {
    $packageManifestPath = $basePath.'/bootstrap/cache/packages.php';
    $installedPackagesPath = $basePath.'/vendor/composer/installed.php';

    if (! is_file($packageManifestPath) || ! is_file($installedPackagesPath)) {
        return;
    }

    $packageManifest = require $packageManifestPath;
    $installedPackages = (require $installedPackagesPath)['versions'] ?? [];

    if (! is_array($packageManifest) || array_diff_key($packageManifest, $installedPackages) === []) {
        return;
    }

    foreach (glob($basePath.'/bootstrap/cache/*.php') ?: [] as $staleCacheFile) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($staleCacheFile, true);
        }

        @unlink($staleCacheFile);
    }

    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
})(dirname(__DIR__));

return Application::configure(basePath: dirname(__DIR__))
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->use([
            CompressResponseMiddleware::class,
            CollapseResponseWhitespaceMiddleware::class,
            SecurityHeadersMiddleware::class,
            ShippedAppKeyGuardMiddleware::class,
            TrustProxies::class,
            CanonicalHostMiddleware::class,
            CheckForMaintenanceMode::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            DatabaseRefreshMiddleware::class,
            HandleCors::class,
            InvokeDeferredCallbacks::class,
        ]);
        $middleware->trimStrings(except: [fn (Request $request): bool => $request->is(SslCommerzPaymentController::CALLBACK_PATHS)]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request): bool => $request->is(SslCommerzPaymentController::CALLBACK_PATHS)]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: APILocalizationMiddleware::class);

        $middleware->group('web', [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSessionMiddleware::class,
            CurrencySessionMiddleware::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
            Localization::class,
            DetectMobile::class,
            HandleInertiaRequests::class,
            PreventFlashedResponseCachingMiddleware::class,
            StorefrontCacheCopyMiddleware::class,
            PaymentGatewayGuardMiddleware::class,
        ]);
        $middleware->group('api', [
            'throttle:3000,1',
            SubstituteBindings::class,
            CurrencySessionMiddleware::class,
        ]);
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.basic' => AuthenticateWithBasicAuth::class,
            'bindings' => SubstituteBindings::class,
            'cache.headers' => SetCacheHeaders::class,
            'can' => Authorize::class,
            'guest' => RedirectIfAuthenticated::class,
            'password.confirm' => RequirePassword::class,
            'signed' => ValidateSignature::class,
            'throttle' => ThrottleRequests::class,
            'verified' => EnsureEmailIsVerified::class,
            'admin' => AdminMiddleware::class,
            'seller' => SellerMiddleware::class,
            'vendor' => SellerMiddleware::class,
            'customer' => CustomerMiddleware::class,
            'module' => ModulePermissionMiddleware::class,
            'installation-check' => InstallationMiddleware::class,
            'actch' => ActivationCheckMiddleware::class,
            'api_lang' => APILocalizationMiddleware::class,
            'maintenance_mode' => MaintenanceModeMiddleware::class,
            'delivery_man_auth' => DeliveryManAuth::class,
            'v6_delivery_man_auth' => DeliveryManApiAuthMiddleware::class,
            'seller_api_auth' => SellerApiAuthMiddleware::class,
            'v6_seller_auth' => VendorApiAuthMiddleware::class,
            'erp_token' => ErpTokenAuthMiddleware::class,
            'guestCheck' => GuestMiddleware::class,
            'apiGuestCheck' => APIGuestMiddleware::class,
            'logUserBrowsingNavigation' => LogUserBrowsingNavigationMiddleware::class,
            'detectMobile' => DetectMobile::class,
            'delivery_partner_service' => DeliveryPartnerServiceMiddleware::class,
            'vendor_delivery_partner_setup' => VendorDeliveryPartnerSetupMiddleware::class,
            'delivery_partner_config' => DeliveryPartnerConfigMiddleware::class,
            'vendor_delivery_partner_config' => VendorDeliveryPartnerConfigMiddleware::class,
            'vendor_pos_enabled' => VendorPosEnabledMiddleware::class,
            'idempotency' => IdempotencyKeyMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/v6/*')) {
                return null;
            }

            $envelope = config('response.unauthorized_401');
            $message = translate('Your session has expired. Please log in again');

            return response()->json([
                'identical_code' => $envelope['identical_code'],
                'message' => $message,
                'content' => null,
                'errors' => [
                    ['error_code' => AuthErrorCode::UNAUTHENTICATED, 'message' => $message],
                ],
            ], $envelope['http_response_code'], ['WWW-Authenticate' => 'Bearer']);
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->is('api/v6/*')) {
                return null;
            }

            $envelope = config('response.not_found_404');
            $message = translate('We could not find what you were looking for');

            return response()->json([
                'identical_code' => $envelope['identical_code'],
                'message' => $message,
                'content' => null,
                'errors' => [
                    ['error_code' => $envelope['identical_code'], 'message' => $message],
                ],
            ], $envelope['http_response_code']);
        });

        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! $request->is('api/v6/*')) {
                return null;
            }

            $envelope = config('response.too_many_requests_429');
            $retryAfter = (int) ($exception->getHeaders()['Retry-After'] ?? 0);
            $message = translate('Too many attempts. Please try again later');

            return response()->json([
                'identical_code' => $envelope['identical_code'],
                'message' => $message,
                'content' => ['retry_after' => $retryAfter],
                'errors' => [
                    ['error_code' => AuthErrorCode::TOO_MANY_REQUESTS, 'message' => $message],
                ],
            ], $envelope['http_response_code'], $exception->getHeaders());
        });
    })
    ->create();
