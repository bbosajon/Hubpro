<?php

namespace App\Providers;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Throwable;

class SocialLoginServiceProvider extends ServiceProvider
{
    private const LOGIN_MEDIUMS = ['google', 'facebook'];

    private bool $failureLogged = false;

    public function register(): void
    {
        $this->app->afterResolving(SocialiteFactory::class, function (): void {
            $this->applyStoredSocialLoginConfig();
            $this->forceHttpsRedirects();
        });
    }

    private function applyStoredSocialLoginConfig(): void
    {
        if (! isApplicationInstalled()) {
            return;
        }

        try {
            $storedServices = $this->findStoredServices();
        } catch (Throwable $exception) {
            $this->logFailureOnce($exception);

            return;
        }

        foreach ($storedServices as $storedService) {
            $loginMedium = $storedService['login_medium'] ?? null;

            if (! in_array($loginMedium, self::LOGIN_MEDIUMS, true) || $storedService['status'] != true) {
                continue;
            }

            Config::set('services.'.$loginMedium, [
                'client_id' => $storedService['client_id'],
                'client_secret' => $storedService['client_secret'],
                'redirect' => url('customer/auth/login/'.$loginMedium.'/callback'),
                'allowed_audiences' => config('services.'.$loginMedium.'.allowed_audiences'),
            ]);
        }
    }

    protected function findStoredServices(): array
    {
        return getWebConfig(name: 'social_login') ?: [];
    }

    private function forceHttpsRedirects(): void
    {
        if (! config('app.force_https')) {
            return;
        }

        foreach (self::LOGIN_MEDIUMS as $loginMedium) {
            $redirect = Config::get('services.'.$loginMedium.'.redirect');

            if ($redirect) {
                Config::set('services.'.$loginMedium.'.redirect', str_replace('http://', 'https://', $redirect));
            }
        }
    }

    private function logFailureOnce(Throwable $exception): void
    {
        if ($this->failureLogged) {
            return;
        }

        $this->failureLogged = true;

        Log::warning('Stored social login settings could not be loaded; Socialite keeps its file configuration.', [
            'exception' => $exception::class,
        ]);
    }
}
