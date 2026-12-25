<?php

namespace Tests\Feature\Security;

use App\Events\PasswordResetEvent;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class HeadersAndSessionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROBE_URI = '/__security-headers-probe';

    private const SHOP_URL = 'https://shop.example.com';

    private const PLAIN_HTTP_SHOP_URL = 'http://shop.example.com';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Route::middleware('web')->get(self::PROBE_URI, fn () => 'ok');
        Route::middleware('web')->post(self::PROBE_URI, fn () => 'ok');
    }

    public function test_web_responses_carry_the_security_headers_but_no_hsts_over_http(): void
    {
        $response = $this->get(self::PLAIN_HTTP_SHOP_URL.self::PROBE_URI);

        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy')
            ->assertHeader('Content-Security-Policy-Report-Only', "frame-ancestors 'self'")
            ->assertHeaderMissing('Strict-Transport-Security')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_hsts_is_sent_over_https_only(): void
    {
        $this->withServerVariables(['HTTPS' => 'on'])
            ->get(self::SHOP_URL.self::PROBE_URI)
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_the_choose_shipping_address_routes_are_not_exempt_from_csrf_and_both_themes_send_the_token(): void
    {
        $verifier = new VerifyCsrfToken($this->app, $this->app['encrypter']);
        $isExempt = new ReflectionMethod($verifier, 'inExceptArray');

        foreach (['customer.choose-shipping-address', 'customer.choose-shipping-address-other'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $uri = '/'.$route->uri();
            $this->assertFalse($isExempt->invoke($verifier, Request::create($uri, 'POST')), $uri);

            $this->assertContains(VerifyCsrfToken::class, $this->app['router']->gatherRouteMiddleware($route), $uri);
        }

        $this->assertStringContainsString('X-CSRF-TOKEN', file_get_contents(public_path('assets/front-end/js/shipping.js')));
        $this->assertStringContainsString('X-CSRF-TOKEN', file_get_contents(base_path('resources/themes/theme_aster/public/assets/js/shipping-page.js')));
    }

    public function test_the_emailed_vendor_reset_link_uses_the_app_url_even_with_a_forged_host_header(): void
    {
        config(['app.url' => self::SHOP_URL]);
        Event::fake([PasswordResetEvent::class]);
        $this->withoutMiddleware([ActivationCheckMiddleware::class]);
        $seller = $this->sellerWithEmailReset();

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withSession(['default_recaptcha_id_vendor_forgot_password' => 'abc123'])
            ->withServerVariables(['HTTP_HOST' => 'attacker.example', 'SERVER_NAME' => 'attacker.example'])
            ->post(route('vendor.auth.forgot-password.index', absolute: false), ['identity' => $seller->phone, 'default_captcha_value' => 'abc123'])
            ->assertOk();

        Event::assertDispatched(PasswordResetEvent::class, function (PasswordResetEvent $event) {
            $this->assertStringStartsWith(self::SHOP_URL.route('vendor.auth.forgot-password.reset-password', absolute: false).'?token=', $event->data['passwordResetURL']);
            $this->assertStringNotContainsString('attacker.example', $event->data['passwordResetURL']);

            return true;
        });
    }

    public function test_a_custom_host_is_still_served(): void
    {
        config(['app.url' => self::SHOP_URL]);

        $this->get('https://vendor-storefront.example.net'.self::PROBE_URI)->assertOk();
        $this->get('http://203.0.113.10'.self::PROBE_URI)->assertOk();
    }

    public function test_cors_origins_come_from_an_env_list_and_default_to_any_without_credentials(): void
    {
        $this->assertSame(['*'], $this->corsConfigWith(origins: null)['allowed_origins']);
        $this->assertSame(
            ['https://a.example.com', 'https://b.example.com'],
            $this->corsConfigWith(origins: 'https://a.example.com, https://b.example.com')['allowed_origins'],
        );
        $this->assertFalse($this->corsConfigWith(origins: null)['supports_credentials']);
    }

    public function test_the_app_refuses_to_serve_while_the_app_key_matches_a_shipped_fingerprint(): void
    {
        config(['app.shipped_app_key_fingerprints' => [hash('sha256', (string) config('app.key'))]]);

        $this->get(self::PROBE_URI)
            ->assertStatus(500)
            ->assertSee('Setup required');
    }

    public function test_the_app_serves_normally_with_a_key_that_is_not_shipped(): void
    {
        config(['app.shipped_app_key_fingerprints' => [hash('sha256', 'another-key')]]);

        $this->get(self::PROBE_URI)->assertOk();
    }

    private function sellerWithEmailReset(): Seller
    {
        $settings = app(BusinessSettingService::class);
        $settings->updateOrInsert(params: ['type' => 'vendor_forgot_password_method'], data: ['value' => 'email']);
        $settings->updateOrInsert(params: ['type' => 'mail_config'], data: ['value' => json_encode(['status' => 1])]);
        $settings->updateOrInsert(params: ['type' => 'recaptcha'], data: ['value' => json_encode(['status' => 0])]);

        return Seller::query()->forceCreate([
            'f_name' => 'Host',
            'l_name' => 'Seller',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('Old@pass123'),
            'status' => 'approved',
        ]);
    }

    private function corsConfigWith(?string $origins): array
    {
        $origins === null ? putenv('CORS_ALLOWED_ORIGINS') : putenv('CORS_ALLOWED_ORIGINS='.$origins);
        $origins === null ? $this->forgetEnv('CORS_ALLOWED_ORIGINS') : $_ENV['CORS_ALLOWED_ORIGINS'] = $_SERVER['CORS_ALLOWED_ORIGINS'] = $origins;

        try {
            return require base_path('config/cors.php');
        } finally {
            putenv('CORS_ALLOWED_ORIGINS');
            $this->forgetEnv('CORS_ALLOWED_ORIGINS');
        }
    }

    private function forgetEnv(string $key): void
    {
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
