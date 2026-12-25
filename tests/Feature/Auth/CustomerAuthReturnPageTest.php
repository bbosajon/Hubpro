<?php

namespace Tests\Feature\Auth;

use App\Enums\SessionKey;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerAuthReturnPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DEFAULT_THEME = 'default';

    private const CAPTCHA_PATH = '/g-recaptcha-session-store?source=customer_auth';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_login_page_never_offers_the_captcha_image_as_the_return_url(): void
    {
        config(['app.theme' => self::DEFAULT_THEME]);
        $this->bootDefaultThemeViews();

        $captchaUrl = url(self::CAPTCHA_PATH);

        $response = $this->withSession([
            SessionKey::CUSTOMER_LOGIN_REDIRECT_URL => $captchaUrl,
            '_previous' => ['url' => $captchaUrl],
        ])->get(route('customer.auth.login'));

        $this->assertSame(route('home'), $response->viewData('keepCustomerLoginRedirectUrl'));
        $response->assertDontSee($captchaUrl, false);
    }

    public function test_the_login_form_never_falls_back_to_the_previous_request_url(): void
    {
        $loginForm = file_get_contents(resource_path('themes/default/web-views/customer-views/auth/login.blade.php'));

        $this->assertStringContainsString('name="keep_customer_login_redirect_url"', $loginForm);
        $this->assertStringNotContainsString('url()->previous()', $loginForm);
    }

    public function test_the_login_page_falls_back_to_the_last_browsed_page_instead_of_the_captcha_image(): void
    {
        config(['app.theme' => self::DEFAULT_THEME]);
        $this->bootDefaultThemeViews();

        $response = $this->withSession([
            SessionKey::CUSTOMER_LOGIN_REDIRECT_URL => url(self::CAPTCHA_PATH),
            SessionKey::RECENT_USER_ROUTES_HISTORY => [route('products'), url(self::CAPTCHA_PATH)],
        ])->get(route('customer.auth.login'));

        $this->assertSame(route('products'), $response->viewData('keepCustomerLoginRedirectUrl'));
        $this->assertSame(route('products'), session(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL));
    }

    #[DataProvider('offSiteReturnUrls')]
    public function test_an_off_site_return_url_falls_back_to_the_home_page(string $returnUrl): void
    {
        config(['app.theme' => self::DEFAULT_THEME]);
        $this->bootDefaultThemeViews();

        $response = $this->withSession([SessionKey::CUSTOMER_LOGIN_REDIRECT_URL => $returnUrl])
            ->get(route('customer.auth.login'));

        $this->assertSame(route('home'), $response->viewData('keepCustomerLoginRedirectUrl'));
        $this->assertNull(session(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL));
    }

    public static function offSiteReturnUrls(): array
    {
        return [
            'external host' => ['https://evil.com/products'],
            'scheme relative' => ['//evil.com'],
            'backslash after slash' => ['/\\evil.com'],
            'backslash scheme' => ['https:\\\\evil.com/x'],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:text/html,hello'],
            'tab before second slash' => ["/\t/evil.com"],
        ];
    }

    public function test_a_same_site_return_url_is_kept(): void
    {
        config(['app.theme' => self::DEFAULT_THEME]);
        $this->bootDefaultThemeViews();

        $this->withSession([SessionKey::CUSTOMER_LOGIN_REDIRECT_URL => route('products')])
            ->get(route('customer.auth.login'))
            ->assertViewHas('keepCustomerLoginRedirectUrl', route('products'));

        $this->withSession([SessionKey::CUSTOMER_LOGIN_REDIRECT_URL => '/products'])
            ->get(route('customer.auth.login'))
            ->assertViewHas('keepCustomerLoginRedirectUrl', '/products');
    }

    public function test_a_made_up_reset_link_returns_to_the_recover_password_page_not_the_captcha_image(): void
    {
        $this->from(url(self::CAPTCHA_PATH))
            ->get(route('customer.auth.reset-password', ['token' => 'made-up-token']))
            ->assertRedirect(route('customer.auth.recover-password'));

        $this->assertContains(translate('Invalid credentials'), $this->toastMessages());
    }

    public function test_a_reset_posted_with_a_wrong_token_answers_invalid_credentials(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->whereNotNull('email')->orderBy('id')->first(), 'customer');

        $this->from(url(self::CAPTCHA_PATH))
            ->post(route('customer.auth.password-recovery'), [
                'identity' => base64_encode((string) $customer['email']),
                'reset_token' => '123456',
                'password' => 'Secret#12345',
                'confirm_password' => 'Secret#12345',
            ])
            ->assertRedirect(route('customer.auth.recover-password'));

        $this->assertContains(translate('Invalid credentials'), $this->toastMessages());
        $this->assertNotContains(translate('Invalid data'), $this->toastMessages());
    }

    private function toastMessages(): array
    {
        return collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all();
    }

    private function bootDefaultThemeViews(): void
    {
        $viewRoot = storage_path('framework/testing/auth-return-page');
        File::ensureDirectoryExists($viewRoot.'/web-views/customer-views/auth');
        File::put($viewRoot.'/web-views/customer-views/auth/login.blade.php', '{{ $keepCustomerLoginRedirectUrl }}');

        $this->app['view']->getFinder()->prependLocation($viewRoot);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($viewRoot));
    }
}
