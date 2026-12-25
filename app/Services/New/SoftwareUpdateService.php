<?php

namespace App\Services\New;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use phpseclib4\Crypt\RSA;
use ZipArchive;

class SoftwareUpdateService
{
    private const PACKAGE_DISK = 'local';

    private const PACKAGE_DIRECTORY = 'uploads';

    private const PACKAGE_FILE_NAME = 'update.zip';

    private const VERSION_FILE = 'Library/Constant.php';

    private const ENVIRONMENT_FILE = '.env';

    private const VERSION_PATTERN = "/const\s+SOFTWARE_VERSION\s*=\s*['\"]?([\d\.]+)['\"]?/";

    private const ROUTE_SERVICE_PROVIDER = 'app/Providers/RouteServiceProvider.php';

    private const ROUTE_SERVICE_PROVIDER_LIVE = 'app/Providers/RouteServiceProvider.txt';

    private const COMPLETION_TOKEN_FILE = 'software-update-completion.json';

    private const COMPLETION_TOKEN_LENGTH = 64;

    private const PASSPORT_KEY_LENGTH = 4096;

    private const COMPLETION_TOKEN_LIFETIME_MINUTES = 60;

    private const SHIPPED_PASSPORT_PUBLIC_KEY_SHA256 = '23aabdd8927c802a933084e3188927eeda3604121280b3c7ae7c5985d0102a66';

    private const SHIPPED_OAUTH_CLIENT_SECRET_HASH = '$2y$10$nyTCjOeqCaESapdz7eOYyOnAvDHjgMmbar2MHjpu1Dw09mkik50a2';

    private const VERSION_FORMAT = '/^\d+(\.\d+)*$/';

    public function storePackage(UploadedFile $package): string
    {
        Storage::disk(self::PACKAGE_DISK)->putFileAs(self::PACKAGE_DIRECTORY, $package, self::PACKAGE_FILE_NAME);

        return $this->packagePath();
    }

    public function isNewerPackage(?string $installedVersion): bool
    {
        $packageVersion = $this->getPackageVersion();

        return $packageVersion !== null && version_compare($packageVersion, (string) $installedVersion, '>');
    }

    public function isInstalledPackage(?string $installedVersion): bool
    {
        $packageVersion = $this->getPackageVersion();

        return $packageVersion !== null && version_compare($packageVersion, (string) $installedVersion, '==');
    }

    public function isUpdateUnfinished(mixed $installedVersion): bool
    {
        return defined('SOFTWARE_VERSION')
            && is_string($installedVersion)
            && preg_match(self::VERSION_FORMAT, $installedVersion) === 1
            && version_compare($installedVersion, SOFTWARE_VERSION, '<');
    }

    public function applyPackage(): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($this->packagePath()) !== true) {
            return false;
        }

        $isExtracted = $zip->extractTo(base_path());
        $zip->close();

        self::discardCompiledPhpCache();

        return $isExtracted;
    }

    public function issueCompletionToken(): string
    {
        $token = Str::random(self::COMPLETION_TOKEN_LENGTH);

        Storage::disk(self::PACKAGE_DISK)->put(self::COMPLETION_TOKEN_FILE, json_encode([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::COMPLETION_TOKEN_LIFETIME_MINUTES)->timestamp,
        ]));

        return $token;
    }

    public function consumeCompletionToken(string $token): bool
    {
        $disk = Storage::disk(self::PACKAGE_DISK);

        if (! $disk->exists(self::COMPLETION_TOKEN_FILE)) {
            return false;
        }

        $completion = json_decode((string) $disk->get(self::COMPLETION_TOKEN_FILE), true);
        $disk->delete(self::COMPLETION_TOKEN_FILE);

        return is_array($completion)
            && (int) ($completion['expires_at'] ?? 0) >= now()->timestamp
            && hash_equals((string) ($completion['token_hash'] ?? ''), hash('sha256', $token));
    }

    public function completeUpdate(array $moduleMigrationPaths = []): void
    {
        Artisan::call('migrate', $this->migrateOptions(moduleMigrationPaths: $moduleMigrationPaths));

        $this->restoreRouteServiceProvider();
        $this->linkPublicDirectories();
        rescue(callback: fn (): bool => $this->createMissingPassportKeys(), rescue: false);
        rescue(callback: fn (): bool => $this->replaceShippedOauthClients(), rescue: false);
    }

    public function refreshApplicationCaches(): void
    {
        Artisan::call('optimize:clear');
        Artisan::call('queue:restart');
        self::discardCompiledPhpCache();

        defer(function (): void {
            rescue(callback: fn (): int => Artisan::call('advanced-search:rebuild', ['--missing' => true]), rescue: 1);
            rescue(callback: fn (): int => Artisan::call('advanced-search:rebuild', ['--pages' => true]), rescue: 1);
        });
    }

    public function replaceShippedOauthClients(): bool
    {
        foreach (DB::table('oauth_clients')->where('revoked', 0)->get(['id', 'secret']) as $client) {
            if (is_string($client->secret) && hash_equals(self::SHIPPED_OAUTH_CLIENT_SECRET_HASH, $client->secret)) {
                DB::table('oauth_clients')->where('id', $client->id)->update(['revoked' => 1]);
            }
        }

        $hasPersonalClient = DB::table('oauth_clients')
            ->where('revoked', 0)
            ->where('grant_types', 'like', '%personal_access%')
            ->exists();

        if (! $hasPersonalClient) {
            app(ClientRepository::class)->createPersonalAccessGrantClient(
                name: config('app.name').' Personal Access Client',
                provider: config('auth.guards.api.provider'),
            );
        }

        return true;
    }

    public function createMissingPassportKeys(): bool
    {
        if ($this->hasPassportKeys() && ! $this->usesShippedPassportKey()) {
            return true;
        }

        return $this->regeneratePassportKeys();
    }

    public function regeneratePassportKeys(): bool
    {
        if ($this->environmentHoldsShippedPassportKey()) {
            Log::warning('PASSPORT_PUBLIC_KEY in the environment holds the publicly shipped key; regenerating the key files does not replace it. Remove or replace PASSPORT_PUBLIC_KEY and PASSPORT_PRIVATE_KEY.');
        }

        $key = RSA::createKey(self::PASSPORT_KEY_LENGTH);
        $publicKeyPath = Passport::keyPath('oauth-public.key');
        $privateKeyPath = Passport::keyPath('oauth-private.key');

        if (file_put_contents($publicKeyPath, (string) $key->getPublicKey()) === false || file_put_contents($privateKeyPath, (string) $key) === false) {
            return false;
        }

        if (! windows_os()) {
            chmod($publicKeyPath, 0660);
            chmod($privateKeyPath, 0600);
        }

        return $this->hasPassportKeys();
    }

    private function environmentHoldsShippedPassportKey(): bool
    {
        $publicKey = (string) config('passport.public_key');

        return filled($publicKey) && hash_equals(self::SHIPPED_PASSPORT_PUBLIC_KEY_SHA256, hash('sha256', trim($publicKey)));
    }

    public function usesShippedPassportKey(): bool
    {
        $publicKey = filled(config('passport.public_key'))
            ? (string) config('passport.public_key')
            : $this->readPublicKeyFile();

        return hash_equals(self::SHIPPED_PASSPORT_PUBLIC_KEY_SHA256, hash('sha256', trim($publicKey)));
    }

    public static function discardCompiledPhpCache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    public function getPackageVersion(): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($this->packagePath()) !== true) {
            return null;
        }

        $version = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->getNameIndex($index);

            if (! strpos($entry, self::VERSION_FILE) || strpos($entry, self::ENVIRONMENT_FILE)) {
                continue;
            }

            if (preg_match(self::VERSION_PATTERN, $zip->getFromIndex($index), $matches) && ($version === null || version_compare($matches[1], $version, '>'))) {
                $version = $matches[1];
            }
        }
        $zip->close();

        return $version;
    }

    private function readPublicKeyFile(): string
    {
        $path = Passport::keyPath('oauth-public.key');

        return file_exists($path) ? (string) file_get_contents($path) : '';
    }

    private function hasPassportKeys(): bool
    {
        if (filled(config('passport.private_key')) && filled(config('passport.public_key'))) {
            return true;
        }

        return file_exists(Passport::keyPath('oauth-private.key')) && file_exists(Passport::keyPath('oauth-public.key'));
    }

    private function migrateOptions(array $moduleMigrationPaths): array
    {
        if ($moduleMigrationPaths === []) {
            return ['--force' => true];
        }

        return [
            '--force' => true,
            '--realpath' => true,
            '--path' => array_values(array_unique([...app('migrator')->paths(), database_path('migrations'), ...$moduleMigrationPaths])),
        ];
    }

    private function restoreRouteServiceProvider(): void
    {
        if (file_exists(base_path(self::ROUTE_SERVICE_PROVIDER_LIVE))) {
            copy(base_path(self::ROUTE_SERVICE_PROVIDER_LIVE), base_path(self::ROUTE_SERVICE_PROVIDER));
        }
    }

    private function linkPublicDirectories(): void
    {
        if (DOMAIN_POINTED_DIRECTORY != 'public') {
            return;
        }

        if (! file_exists(public_path('themes'))) {
            @symlink('../resources/themes', public_path('themes'));
        }

        Artisan::call('storage:link');
    }

    private function packagePath(): string
    {
        return base_path('storage/app/'.self::PACKAGE_DIRECTORY.'/'.self::PACKAGE_FILE_NAME);
    }
}
