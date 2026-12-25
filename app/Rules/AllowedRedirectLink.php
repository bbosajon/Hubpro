<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AllowedRedirectLink implements ValidationRule
{
    public static function isAllowed(mixed $link): bool
    {
        if (blank($link)) {
            return true;
        }

        if (! is_string($link) || preg_match('/[\x00-\x20\\\\]/', $link)) {
            return false;
        }

        $parts = parse_url($link);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme === '') {
            return false;
        }

        if (in_array($scheme, ['http', 'https'], true)) {
            return isset($parts['host']) && in_array(strtolower($parts['host']), self::allowedHosts(), true);
        }

        return in_array($scheme, array_map('strtolower', config('app.payment_redirect_schemes', [])), true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isAllowed(link: $value)) {
            $fail(translate('The redirect link is not allowed'));
        }
    }

    private static function allowedHosts(): array
    {
        $configuredHosts = array_map('trim', (array) config('app.payment_redirect_hosts', []));
        $hosts = array_merge([(string) parse_url((string) config('app.url'), PHP_URL_HOST), request()->getHost()], $configuredHosts);

        return array_values(array_filter(array_map('strtolower', $hosts)));
    }
}
