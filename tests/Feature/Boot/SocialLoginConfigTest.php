<?php

namespace Tests\Feature\Boot;

use App\Providers\SocialLoginServiceProvider;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Tests\TestCase;

class SocialLoginConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::forget(key: 'web-config:value:social_login');
        RequestMemo::remember(key: 'web-config:value:social_login', resolver: fn (): array => []);
    }

    private function stored(string $medium, int $status = 1): array
    {
        return [
            'login_medium' => $medium,
            'client_id' => $medium.'-id',
            'client_secret' => $medium.'-secret',
            'status' => $status,
        ];
    }

    private function registerProvider(array $stored): void
    {
        $provider = new class($this->app, $stored) extends SocialLoginServiceProvider
        {
            public function __construct($app, private array $stored)
            {
                parent::__construct($app);
            }

            protected function findStoredServices(): array
            {
                return $this->stored;
            }
        };

        $provider->register();
        $this->app->forgetInstance(SocialiteFactory::class);
    }

    public function test_active_google_and_facebook_are_configured_when_socialite_resolves(): void
    {
        config(['services.google' => [], 'services.facebook' => []]);
        $this->registerProvider([$this->stored('google'), $this->stored('facebook')]);

        $this->assertSame([], config('services.google'));

        $this->app->make(SocialiteFactory::class);

        $this->assertSame('google-id', config('services.google.client_id'));
        $this->assertSame('google-secret', config('services.google.client_secret'));
        $this->assertSame(url('customer/auth/login/google/callback'), config('services.google.redirect'));
        $this->assertSame('facebook-secret', config('services.facebook.client_secret'));
        $this->assertSame(url('customer/auth/login/facebook/callback'), config('services.facebook.redirect'));
    }

    public function test_inactive_and_unknown_mediums_are_ignored(): void
    {
        config(['services.google' => ['client_id' => 'file-id'], 'services.facebook' => ['client_id' => 'file-id']]);
        $this->registerProvider([$this->stored('google', 0), $this->stored('twitter')]);

        $this->app->make(SocialiteFactory::class);

        $this->assertSame('file-id', config('services.google.client_id'));
        $this->assertNull(config('services.twitter.client_id'));
    }

    public function test_redirects_are_rewritten_to_https_when_forced(): void
    {
        config(['app.force_https' => true]);
        $this->registerProvider([$this->stored('google'), $this->stored('facebook')]);

        $this->app->make(SocialiteFactory::class);

        $this->assertStringStartsWith('https://', config('services.google.redirect'));
        $this->assertStringStartsWith('https://', config('services.facebook.redirect'));
    }

    public function test_redirects_stay_http_when_https_is_not_forced(): void
    {
        config(['app.force_https' => false, 'app.url' => 'http://shop.example.test']);
        URL::forceScheme('http');
        $this->registerProvider([$this->stored('google')]);

        $this->app->make(SocialiteFactory::class);

        $this->assertStringStartsWith('http://', config('services.google.redirect'));
    }

    public function test_the_bound_socialite_manager_receives_the_stored_values(): void
    {
        $this->registerProvider([$this->stored('google')]);

        $driver = $this->app->make(SocialiteFactory::class)->driver('google')->stateless();

        $this->assertStringContainsString('client_id=google-id', $driver->redirect()->getTargetUrl());
    }
}
