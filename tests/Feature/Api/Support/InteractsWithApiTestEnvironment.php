<?php

namespace Tests\Feature\Api\Support;

use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\DeliverymanAuthService;
use App\Services\New\Auth\VendorAuthService;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\After;

trait InteractsWithApiTestEnvironment
{
    /**
     * @var array<string, string>
     */
    private array $languageFiles = [];

    /**
     * @var array<string, array{server: mixed, env: mixed}>|null
     */
    private ?array $environmentBeforeApiTest = null;

    public function createApplication()
    {
        RequestMemo::flush();
        $this->useApiTestEnvironment();

        $app = require TestDatabase::basePath().'/bootstrap/app.php';

        $this->tolerateModuleFileRedeclarations($app);

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    private function useApiTestEnvironment(): void
    {
        $overrides = [
            ...TestDatabase::testDatabaseEnvironment(),
            'APP_URL' => $this->apiTestBaseUrl(),
            'APP_DEBUG' => getenv('SNAPSHOT_DEBUG') === '1' ? 'true' : 'false',
            'MAIL_MAILER' => 'array',
        ];

        $this->rememberEnvironmentBeforeApiTest(keys: array_keys($overrides));

        foreach ($overrides as $key => $value) {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function rememberEnvironmentBeforeApiTest(array $keys): void
    {
        if ($this->environmentBeforeApiTest !== null) {
            return;
        }

        $this->environmentBeforeApiTest = [];

        foreach ($keys as $key) {
            $this->environmentBeforeApiTest[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
            ];
        }
    }

    #[After]
    protected function restoreEnvironmentBeforeApiTest(): void
    {
        foreach ($this->environmentBeforeApiTest ?? [] as $key => $previous) {
            if ($previous['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previous['server'];
            }

            if ($previous['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previous['env'];
            }
        }

        $this->environmentBeforeApiTest = null;
    }

    private function apiTestBaseUrl(): string
    {
        $hostDomain = TestDatabase::env('APP_HOST_DOMAIN');

        return 'http://'.($hostDomain !== null && $hostDomain !== '' ? $hostDomain : 'localhost');
    }

    private function tolerateModuleFileRedeclarations(Application $app): void
    {
        $laravelHandler = null;

        $ignoreRedeclarations = function () use (&$laravelHandler) {
            $laravelHandler = set_error_handler(function (int $level, string $message, string $file = '', int $line = 0) use (&$laravelHandler): bool {
                if ($level === E_WARNING && str_contains($message, 'already defined')) {
                    return true;
                }

                return $laravelHandler !== null && call_user_func($laravelHandler, $level, $message, $file, $line) !== false;
            }, E_ALL);
        };

        foreach ([RegisterProviders::class, BootProviders::class] as $bootstrapper) {
            $app->beforeBootstrapping($bootstrapper, $ignoreRedeclarations);
            $app->afterBootstrapping($bootstrapper, fn () => restore_error_handler());
        }
    }

    protected function skipWhenApiDatabaseUnavailable(): void
    {
        $reason = TestDatabase::unavailableReason();

        if ($reason !== null) {
            $this->markTestSkipped($reason);
        }
    }

    /**
     * @return array<string, int>
     */
    protected function guestParams(): array
    {
        return ['guest_id' => $this->guestId()];
    }

    protected function guestId(): int
    {
        return ApiTestData::guestId();
    }

    /**
     * @return array<string, string>
     */
    protected function actingAsCustomer(User $customer): array
    {
        Passport::actingAs($customer, [], 'api');

        return ['Authorization' => 'Bearer snapshot-harness-token'];
    }

    /**
     * @return array<string, string>
     */
    protected function sellerHeaders(Seller $seller): array
    {
        return ['Authorization' => 'Bearer '.app(VendorAuthService::class)->issueAccessToken(account: $seller)];
    }

    /**
     * @return array<string, string>
     */
    protected function deliveryManHeaders(DeliveryMan $deliveryMan): array
    {
        return ['Authorization' => 'Bearer '.app(DeliverymanAuthService::class)->issueAccessToken(account: $deliveryMan)];
    }

    protected function requireFixture(mixed $fixture, string $description): mixed
    {
        if ($fixture === null) {
            $this->markTestSkipped('Test database has no '.$description.'.');
        }

        return $fixture;
    }

    protected function rememberLanguageFiles(): void
    {
        $this->languageFiles = [];

        foreach ([...(glob(base_path('resources/lang/*/{new-messages,lang,messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    protected function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }

        $this->languageFiles = [];
    }
}
