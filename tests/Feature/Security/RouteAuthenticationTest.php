<?php

namespace Tests\Feature\Security;

use Illuminate\Routing\Route;
use Tests\TestCase;

class RouteAuthenticationTest extends TestCase
{
    private const GUARDED_AREAS = [
        'admin panel' => [
            'uri' => '#^admin(/|$)#',
            'middleware' => ['admin'],
            'public' => [],
        ],
        'vendor panel' => [
            'uri' => '#^vendor(/|-panel/)#',
            'middleware' => ['seller', 'vendor'],
            'public' => ['#^vendor/auth/#'],
        ],
        'vendor API' => [
            'uri' => '#^api/v6/(.+/)?seller(/|$)#',
            'middleware' => ['v6_seller_auth', 'seller_api_auth'],
            'public' => ['#^api/v6/seller/auth/(?!logout$)#'],
        ],
        'delivery man API' => [
            'uri' => '#^api/v6/(.+/)?delivery-man(/|$)#',
            'middleware' => ['v6_delivery_man_auth'],
            'public' => ['#^api/v6/delivery-man/auth/(?!logout$)#'],
        ],
        'ERP API' => [
            'uri' => '#^api/v6/erp/#',
            'middleware' => ['erp_token'],
            'public' => [],
        ],
    ];

    private const ADMIN_URI = '#^admin(/|$)#';

    private const ADMIN_PERMISSION_PREFIX = 'module:';

    private const EXTERNAL_ADDON_ACTION = '#^\\\\?Modules\\\\Gateways\\\\#';

    private const ADMIN_PAGES_SHARED_BY_EVERY_EMPLOYEE = [
        '#^admin/dashboard$#',
        '#^admin/logout$#',
        '#^admin/profile/update/\{id\}$#',
        '#^admin/business-module/switch/\{module\}$#',
        '#^admin/v2/sidebar-pins#',
        '#^admin/component(-snippets)?$#',
        '#^admin/(v2/)?advanced-search#',
        '#^admin/retail/products/(search|search-all-product|multiple-product-details)$#',
        '#^admin/wholesale/shipping-method/wholesale$#',
    ];

    private const UNAUTHENTICATED_AUTH_ENDPOINT = '#^api/v6/(seller/|delivery-man/)?auth/(?!logout$)#';

    private const AUTH_THROTTLE_PREFIX = 'throttle:v6-auth-';

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH'];

    public function test_every_panel_and_partner_api_route_requires_its_guard(): void
    {
        $unguarded = [];

        foreach ($this->app['router']->getRoutes() as $route) {
            $area = $this->guardedArea($route);

            if ($area === null || $this->isProtectedBySignedUrl($route) || ! $this->isMissingGuard(route: $route, requiredMiddleware: self::GUARDED_AREAS[$area]['middleware'])) {
                continue;
            }

            $unguarded[] = $area.': '.implode('|', $route->methods()).' '.$route->uri();
        }

        $this->assertSame([], $unguarded, "These routes are reachable without the area's authentication middleware:\n".implode("\n", $unguarded));
    }

    public function test_every_admin_route_requires_an_employee_permission(): void
    {
        $unpermitted = [];

        foreach ($this->app['router']->getRoutes() as $route) {
            if (! preg_match(self::ADMIN_URI, $route->uri()) || $this->isSharedAdminPage($route) || preg_match(self::EXTERNAL_ADDON_ACTION, $route->getActionName())) {
                continue;
            }

            $permissions = array_filter($this->middlewareNames($route), static fn (string $middleware): bool => str_starts_with($middleware, self::ADMIN_PERMISSION_PREFIX));

            if ($permissions === []) {
                $unpermitted[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $unpermitted, "Any signed-in employee can reach these admin routes, whatever their role:\n".implode("\n", $unpermitted));
    }

    public function test_every_unauthenticated_v6_auth_write_is_rate_limited(): void
    {
        $unthrottled = [];

        foreach ($this->app['router']->getRoutes() as $route) {
            if (! preg_match(self::UNAUTHENTICATED_AUTH_ENDPOINT, $route->uri()) || array_intersect(self::WRITE_METHODS, $route->methods()) === []) {
                continue;
            }

            $throttles = array_filter($this->middlewareNames($route), static fn (string $middleware): bool => str_starts_with($middleware, self::AUTH_THROTTLE_PREFIX));

            if ($throttles === []) {
                $unthrottled[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $unthrottled, "These login, OTP and password endpoints have no v6-auth rate limiter:\n".implode("\n", $unthrottled));
    }

    public function test_every_route_exempt_from_a_guard_by_a_signed_url_carries_the_signed_middleware(): void
    {
        $signed = [];

        foreach ($this->app['router']->getRoutes() as $route) {
            if ($this->guardedArea($route) !== null && $this->isProtectedBySignedUrl($route)) {
                $signed[] = $route;
            }
        }

        $this->assertNotEmpty($signed);

        foreach ($signed as $route) {
            $this->assertContains('signed', $this->middlewareNames($route), $route->uri());
        }
    }

    private function isProtectedBySignedUrl(Route $route): bool
    {
        return in_array('signed', array_map(static fn (string $middleware): string => strtok($middleware, ':'), $this->middlewareNames($route)), true);
    }

    private function guardedArea(Route $route): ?string
    {
        foreach (self::GUARDED_AREAS as $area => $rule) {
            if (! preg_match($rule['uri'], $route->uri())) {
                continue;
            }

            foreach ($rule['public'] as $publicPattern) {
                if (preg_match($publicPattern, $route->uri())) {
                    return null;
                }
            }

            return $area;
        }

        return null;
    }

    private function isSharedAdminPage(Route $route): bool
    {
        foreach (self::ADMIN_PAGES_SHARED_BY_EVERY_EMPLOYEE as $pattern) {
            if (preg_match($pattern, $route->uri())) {
                return true;
            }
        }

        return false;
    }

    private function isMissingGuard(Route $route, array $requiredMiddleware): bool
    {
        foreach ($this->middlewareNames($route) as $middleware) {
            if (in_array($middleware, $requiredMiddleware, true) || in_array(strtok($middleware, ':'), $requiredMiddleware, true)) {
                return false;
            }
        }

        return true;
    }

    private function middlewareNames(Route $route): array
    {
        return array_values(array_filter($route->middleware(), 'is_string'));
    }
}
