<?php

namespace App\Traits;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;

trait PlaywrightStorageStateTrait
{
    private function runsInTestEnvironment(): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error("{$this->getName()} runs only in the local and testing environments.");

            return false;
        }

        if (! $this->isLocalDevelopmentHost(host: parse_url((string) config('app.url'), PHP_URL_HOST))) {
            $this->error("{$this->getName()} runs only when APP_URL is localhost, 127.0.0.1 or a .test host.");

            return false;
        }

        return true;
    }

    private function storageStateHost(): ?string
    {
        $host = parse_url((string) ($this->option('url') ?: config('app.playwright_base_url') ?: config('app.url')), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $this->error('Pass --url with the site the Playwright tests open.');

            return null;
        }

        if (! $this->isLocalDevelopmentHost(host: $host)) {
            $this->error('The session cookie is issued only for localhost, 127.0.0.1 or a .test host.');

            return null;
        }

        return $host;
    }

    private function isLocalDevelopmentHost(mixed $host): bool
    {
        if (! is_string($host) || $host === '') {
            return false;
        }

        $host = strtolower($host);

        return in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.test');
    }

    private function writeSessionStorageState(string $guard, int|string $userId, string $host): void
    {
        $encrypter = app(Encrypter::class);
        $session = Session::driver();
        $session->start();
        $session->put(Auth::guard($guard)->getName(), $userId);
        $session->save();

        $cookieName = (string) config('session.cookie');
        $cookieValue = $encrypter->encrypt(CookieValuePrefix::create($cookieName, $encrypter->getKey()).$session->getId(), false);

        $this->writePrivateJson(data: [
            'cookies' => [[
                'name' => $cookieName,
                'value' => $cookieValue,
                'domain' => $host,
                'path' => '/',
                'expires' => now()->addMinutes((int) config('session.lifetime'))->getTimestamp(),
                'httpOnly' => true,
                'secure' => (bool) config('session.secure'),
                'sameSite' => ucfirst((string) (config('session.same_site') ?? 'lax')),
            ]],
            'origins' => [],
        ]);
    }

    private function writePrivateJson(array $data): void
    {
        File::ensureDirectoryExists(dirname($this->outputPath()));
        File::put($this->outputPath(), '');
        File::chmod($this->outputPath(), 0600);
        File::put($this->outputPath(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function outputPath(): string
    {
        $output = (string) $this->option('output');

        return str_starts_with($output, '/') ? $output : base_path($output);
    }
}
