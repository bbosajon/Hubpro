<?php

namespace App\Traits;

use App\Enums\SessionKey;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait CustomerAuthRedirectTrait
{
    private const NON_PAGE_RETURN_PATHS = [
        'g-recaptcha-session-store*',
        'customer/auth',
        'customer/auth/*',
        'storage/*',
        'public/*',
        'assets/*',
        'vendor/auth/*',
        'admin/*',
    ];

    private const ASSET_EXTENSION_PATTERN = '/\.(png|jpe?g|gif|svg|webp|ico|bmp|css|js|map|json|xml|txt|woff2?|ttf|eot|pdf)$/i';

    protected function keepCustomerAuthReturnUrl(mixed $requestedUrl = null): void
    {
        if ($this->isCustomerAuthReturnPage(url: $requestedUrl)) {
            session()->put(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL, $requestedUrl);

            return;
        }

        if ($this->isCustomerAuthReturnPage(url: session(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL))) {
            return;
        }

        session()->forget(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL);

        $historyPages = array_values(array_filter(
            session(SessionKey::RECENT_USER_ROUTES_HISTORY, []),
            fn ($url): bool => $this->isCustomerAuthReturnPage(url: $url),
        ));

        if ($historyPages === []) {
            return;
        }

        session()->put(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL, end($historyPages));
    }

    protected function getCustomerAuthReturnUrl(): string
    {
        $storedUrl = session(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL);

        return $this->isCustomerAuthReturnPage(url: $storedUrl) ? $storedUrl : route('home');
    }

    protected function getCustomerLogoutReturnUrl(Request $request): string
    {
        $historyUrls = session(SessionKey::RECENT_USER_ROUTES_HISTORY, []);

        return storefrontHomeUrl(
            $request->headers->get('referer'),
            session(SessionKey::CUSTOMER_LOGIN_REDIRECT_URL),
            $historyUrls === [] ? null : end($historyUrls),
        );
    }

    private function isCustomerAuthReturnPage(mixed $url): bool
    {
        if (! $this->isSameHostUrl(url: $url)) {
            return false;
        }

        $path = storefrontUrlPath(url: $url);

        if ($path === null) {
            return false;
        }

        return ! Str::is(self::NON_PAGE_RETURN_PATHS, $path)
            && preg_match(self::ASSET_EXTENSION_PATTERN, $path) !== 1;
    }

    private function isSameHostUrl(mixed $url): bool
    {
        if (! is_string($url) || $url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && strtolower($parts['host']) === strtolower(request()->getHost());
    }
}
