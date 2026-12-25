<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class UnauthenticatedAccessTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PANEL_URIS = '#^(admin|vendor)/(?!auth/)#';

    private const PROTECTED_API_URIS = '#^api/v6/((.+/)?seller/(?!auth/(?!logout$))|(.+/)?delivery-man/(?!auth/(?!logout$))|erp/|(wholesale/|auction/)?customer/)#';

    private const ROUTE_PARAMETER = '#\{[^}]+\}#';

    private const PLACEHOLDER_ID = '1';

    private const PANEL_REFUSALS = [301, 302, 303, 307, 401, 403, 404, 409, 419];

    private const API_REFUSALS = [401, 403, 404, 422];

    private const PUBLIC_CUSTOMER_API_URIS = [
        'api/v6/customer/delivery-restrictions/countries',
        'api/v6/customer/delivery-restrictions/zip-codes',
        'api/v6/customer/shipping-methods',
        'api/v6/customer/shipping-methods/{id}',
        'api/v6/customer/offline-payment-methods',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_panel_pages_refuse_a_visitor_who_is_not_signed_in(): void
    {
        $served = [];

        foreach ($this->getRoutesMatching(self::PANEL_URIS) as $route) {
            $status = $this->get($this->placeholderUri($route))->getStatusCode();

            if (! in_array($status, self::PANEL_REFUSALS, true)) {
                $served[] = $status.' GET '.$route->uri();
            }
        }

        $this->assertSame([], $served, "These panel pages answered a visitor with no session:\n".implode("\n", $served));
    }

    public function test_protected_api_endpoints_refuse_a_caller_without_a_token(): void
    {
        $served = [];

        foreach ($this->getRoutesMatching(self::PROTECTED_API_URIS) as $route) {
            if (in_array($route->uri(), self::PUBLIC_CUSTOMER_API_URIS, true)) {
                continue;
            }

            $status = $this->getJson($this->placeholderUri($route))->getStatusCode();

            if (! in_array($status, self::API_REFUSALS, true)) {
                $served[] = $status.' GET '.$route->uri();
            }
        }

        $this->assertSame([], $served, "These API endpoints answered a caller with no token and no guest id:\n".implode("\n", $served));
    }

    private function getRoutesMatching(string $pattern): array
    {
        return array_values(array_filter(
            $this->app['router']->getRoutes()->getRoutes(),
            static fn (Route $route): bool => in_array('GET', $route->methods(), true) && preg_match($pattern, $route->uri()) === 1,
        ));
    }

    private function placeholderUri(Route $route): string
    {
        return '/'.preg_replace(self::ROUTE_PARAMETER, self::PLACEHOLDER_ID, $route->uri());
    }
}
