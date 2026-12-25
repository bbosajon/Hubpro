<?php

namespace Modules\Courier\CourierProviders;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Courier\app\DataTransferObjects\Responses\Location;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Support\CountryList;
use Modules\Courier\app\Support\PublicUrlGuard;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\CourierProviders\Contracts\ProvidesStores;

abstract class CourierProvider
{
    public const ENVIRONMENT_SANDBOX = 'sandbox';

    public const ENVIRONMENT_LIVE = 'live';

    public const CONNECTION_CHECK_FIELDS = 'fields';

    public const CONNECTION_CHECK_CREDENTIALS = 'credentials';

    public const CONNECTION_CHECK_STORE = 'store';

    public const CONNECTION_CHECK_LIVE = 'live';

    public const CONNECTION_STATE_PASSED = 'passed';

    public const CONNECTION_STATE_FAILED = 'failed';

    public const CONNECTION_STATE_WARNING = 'warning';

    public const CONNECTION_STATE_NOT_CHECKED = 'not_checked';

    public const CONNECTION_REASON_INVALID_CREDENTIALS = 'invalid_credentials';

    public const CONNECTION_REASON_STORE_NOT_FOUND = 'store_not_found';

    public const CONNECTION_REASON_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const CONNECTION_PROBE_LIVE = 'live';

    public const CONNECTION_PROBE_SIMULATED = 'simulated';

    public const CONNECTION_PROBE_NONE = 'none';

    private const COVERAGE_MULTINATIONAL = 'Multinational';

    private const CONNECTION_TEST_CONNECT_TIMEOUT_SECONDS = 3;

    private const CONNECTION_TEST_TIMEOUT_SECONDS = 10;

    protected bool $isConnectionTest = false;

    protected array $credentials = [];

    protected string $environment = self::ENVIRONMENT_SANDBOX;

    protected ?string $country = null;

    protected ?CourierOwner $owner = null;

    abstract public function getName(): string;

    public function getLabel(): string
    {
        $coverage = $this->coverage();

        return $coverage === '' ? $this->displayName() : $this->displayName().' ('.$coverage.')';
    }

    protected function displayName(): string
    {
        return ucfirst($this->getName());
    }

    public function coverage(): string
    {
        $countries = $this->supportedCountries();

        if ($countries === []) {
            return '';
        }

        return count($countries) === 1 || $this->hasSelectedCountry()
            ? (string) CountryList::nameFor($this->country())
            : self::COVERAGE_MULTINATIONAL;
    }

    public function supportedCountries(): array
    {
        return [];
    }

    public function setCountry(?string $country): void
    {
        if (in_array($country, $this->supportedCountries(), true)) {
            $this->country = $country;
        }
    }

    public function country(): string
    {
        return $this->country ?? (string) ($this->supportedCountries()[0] ?? '');
    }

    protected function hasSelectedCountry(): bool
    {
        return $this->country !== null;
    }

    public function legacyCountryCredential(): ?string
    {
        return null;
    }

    public function webhookSlug(): string
    {
        return $this->getName();
    }

    public function credentialFields(): array
    {
        return [];
    }

    public function credentialsComplete(array $credentials): bool
    {
        return true;
    }

    public function setCredentials(array $credentials): void
    {
        $this->credentials = $credentials;
    }

    public function environments(): array
    {
        return [self::ENVIRONMENT_SANDBOX, self::ENVIRONMENT_LIVE];
    }

    public function setEnvironment(?string $environment): void
    {
        if (in_array($environment, $this->environments(), true)) {
            $this->environment = $environment;
        }
    }

    public function environment(): string
    {
        return $this->environment;
    }

    public function setOwner(CourierOwner $owner): void
    {
        $this->owner = $owner;
    }

    public function owner(): CourierOwner
    {
        return $this->owner ??= CourierOwner::platform();
    }

    public function baseUrls(): array
    {
        return [];
    }

    public function locationLevels(): array
    {
        return ['city', 'zone', 'area'];
    }

    public function locationLabels(): array
    {
        return [];
    }

    public function deliveryTypes(): array
    {
        return [];
    }

    public function resolveDeliveryType(?string $selected): ?string
    {
        return $selected;
    }

    public function currency(): ?string
    {
        return null;
    }

    public function codAmountDecimals(): ?int
    {
        return null;
    }

    public function maximumWeight(): ?float
    {
        return null;
    }

    public function addressFields(): array
    {
        return [];
    }

    public function addressMode(): string
    {
        return 'catalog';
    }

    public function requiredFields(): array
    {
        $destination = match ($this->addressMode()) {
            'postal' => ['country_code', 'postal_code', 'city_name'],
            'geo' => ['latitude', 'longitude'],
            'branch' => ['source_branch', 'destination_branch'],
            default => array_map(
                static fn (string $level): string => $level.'_id',
                $this->locationLevels(),
            ),
        };

        return array_merge(['recipient_name', 'recipient_phone', 'recipient_address', 'weight', 'cod_amount'], $destination);
    }

    public function optionalFields(): array
    {
        $pickup = $this instanceof ProvidesStores ? ['store_id'] : [];

        $destination = match ($this->addressMode()) {
            'postal' => ['state_province'],
            'branch' => ['source_branch_id', 'destination_branch_id'],
            default => [],
        };

        $service = $this->deliveryTypes() === [] ? [] : ['delivery_type'];

        return array_merge($pickup, $destination, $service, ['quantity', 'item_description', 'note', 'order_value']);
    }

    public function webhookAcknowledgement(): array
    {
        return ['status' => 200, 'headers' => [], 'body' => ''];
    }

    public function isWebhookHandshake(Request $request): bool
    {
        return false;
    }

    protected function webhookSecretMatches(mixed $configured, mixed $provided): bool
    {
        if (! is_string($configured) || ! is_string($provided) || trim($configured) === '' || $provided === '') {
            return false;
        }

        return hash_equals($configured, $provided);
    }

    protected function storeLocations(array $rows, string $idKey, string $nameKey, string $addressKey): array
    {
        $stores = [];

        foreach ($rows as $row) {
            $name = Location::normalizeName((string) ($row[$nameKey] ?? ''));

            if ($this->isProbeStoreName($name)) {
                continue;
            }

            $stores[] = new Location(
                id: (string) $row[$idKey],
                name: $this->storeLabel($name, $row[$addressKey] ?? null),
                level: 'store',
                raw: $row,
            );
        }

        return $stores;
    }

    private function isProbeStoreName(string $name): bool
    {
        foreach (['{{', '}}', '${', '$(', '`', '|', '<', '>'] as $marker) {
            if (str_contains($name, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function storeLabel(string $name, ?string $address): string
    {
        $parts = array_filter(
            [$name, Location::normalizeName((string) $address)],
            static fn (string $part): bool => $part !== '',
        );

        return $parts === [] ? 'Store' : implode(' — ', $parts);
    }

    protected function baseUrl(): string
    {
        $urls = $this->baseUrls();

        if (isset($urls[$this->environment])) {
            return $urls[$this->environment];
        }

        return $urls[self::ENVIRONMENT_SANDBOX] ?? (string) (reset($urls) ?: '');
    }

    protected function defaultHeaders(): array
    {
        return [];
    }

    protected function usesCustomHost(): bool
    {
        return false;
    }

    protected function http(): PendingRequest
    {
        $request = $this->timedRequest()
            ->baseUrl($this->baseUrl())
            ->retry($this->isConnectionTest ? 0 : (int) config('courier.http.retries', 0), 200)
            ->withHeaders($this->defaultHeaders())
            ->acceptJson();

        return $this->usesCustomHost() ? $request->withOptions($this->pinnedHostOptions()) : $request;
    }

    protected function pinnedHostOptions(): array
    {
        $url = $this->baseUrl();
        $target = PublicUrlGuard::pinTarget(url: $url);

        if ($target === null) {
            throw new CourierException('The configured base URL is not a public https address.');
        }

        $address = str_contains($target['address'], ':') ? '['.$target['address'].']' : $target['address'];
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);

        return [
            'allow_redirects' => false,
            'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$port}:{$address}"]],
        ];
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>, probe: string} */
    public function testConnection(): array
    {
        if ($this->isSimulatingConnection()) {
            return $this->unprobedConnectionResult(probe: self::CONNECTION_PROBE_SIMULATED);
        }

        if (! $this->hasConnectionProbe()) {
            return $this->unprobedConnectionResult(probe: self::CONNECTION_PROBE_NONE);
        }

        $this->isConnectionTest = true;

        try {
            $isStoreListed = $this->probeConnection();
        } catch (ConnectionException) {
            return $this->probedConnectionResult(reason: self::CONNECTION_REASON_PROVIDER_UNAVAILABLE, isStoreListed: null);
        } catch (RequestException $exception) {
            return $this->probedConnectionResult(reason: $this->connectionFailureReason(response: $exception->response), isStoreListed: null);
        } catch (CourierException $exception) {
            return $this->probedConnectionResult(reason: $this->connectionFailureReasonForStatus(status: (int) $exception->getCode()), isStoreListed: null);
        } finally {
            $this->isConnectionTest = false;
        }

        return $this->probedConnectionResult(
            reason: $isStoreListed === false ? self::CONNECTION_REASON_STORE_NOT_FOUND : null,
            isStoreListed: $isStoreListed,
        );
    }

    protected function hasConnectionProbe(): bool
    {
        return false;
    }

    protected function probeConnection(): ?bool
    {
        return null;
    }

    protected function isSimulatingConnection(): bool
    {
        return false;
    }

    protected function isConfiguredStoreListed(string $credentialKey): ?bool
    {
        $stores = $this instanceof ProvidesStores ? $this->getStores() : [];
        $storeId = trim((string) ($this->credentials[$credentialKey] ?? ''));

        if ($storeId === '') {
            return null;
        }

        return in_array($storeId, array_map(static fn (Location $store): string => $store->id, $stores), true);
    }

    protected function connectionFailureReason(Response $response): string
    {
        return $this->connectionFailureReasonForStatus(status: $response->status());
    }

    private function connectionFailureReasonForStatus(int $status): string
    {
        return $status >= 500 || $status === 429
            ? self::CONNECTION_REASON_PROVIDER_UNAVAILABLE
            : self::CONNECTION_REASON_INVALID_CREDENTIALS;
    }

    protected function timedRequest(): PendingRequest
    {
        return $this->isConnectionTest
            ? Http::connectTimeout(self::CONNECTION_TEST_CONNECT_TIMEOUT_SECONDS)->timeout(self::CONNECTION_TEST_TIMEOUT_SECONDS)
            : Http::timeout((int) config('courier.http.timeout', 30));
    }

    protected function cachedToken(string $key): ?string
    {
        return $this->isConnectionTest ? null : Cache::get($key);
    }

    protected function cacheToken(string $key, string $token, mixed $ttl): void
    {
        if (! $this->isConnectionTest) {
            Cache::put($key, $token, $ttl);
        }
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>, probe: string} */
    private function unprobedConnectionResult(string $probe): array
    {
        return [
            'connected' => true,
            'reason' => null,
            'checks' => [
                self::CONNECTION_CHECK_FIELDS => self::CONNECTION_STATE_PASSED,
                self::CONNECTION_CHECK_LIVE => self::CONNECTION_STATE_WARNING,
            ],
            'probe' => $probe,
        ];
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>, probe: string} */
    private function probedConnectionResult(?string $reason, ?bool $isStoreListed): array
    {
        $isCredentialFailure = $reason !== null && $reason !== self::CONNECTION_REASON_STORE_NOT_FOUND;

        return [
            'connected' => $reason === null,
            'reason' => $reason,
            'checks' => [
                self::CONNECTION_CHECK_CREDENTIALS => $isCredentialFailure ? self::CONNECTION_STATE_FAILED : self::CONNECTION_STATE_PASSED,
                self::CONNECTION_CHECK_STORE => match (true) {
                    $isCredentialFailure, $isStoreListed === null => self::CONNECTION_STATE_NOT_CHECKED,
                    $isStoreListed => self::CONNECTION_STATE_PASSED,
                    default => self::CONNECTION_STATE_FAILED,
                },
            ],
            'probe' => self::CONNECTION_PROBE_LIVE,
        ];
    }

    protected function failFromResponse(Response $response): never
    {
        if ($this->usesCustomHost()) {
            Log::warning('Courier request to a custom host failed', ['provider' => $this->getName(), 'status' => $response->status()]);

            throw new CourierException('Courier request failed.', $response->status());
        }

        $reasons = [];
        $details = $response->json('validation_errors') ?? $response->json('errors');

        if (! empty($details)) {
            array_walk_recursive($details, static function ($value) use (&$reasons) {
                if (is_string($value) && $value !== '') {
                    $reasons[] = $value;
                }
            });
        }

        $message = $reasons !== []
            ? implode('; ', array_unique($reasons))
            : (string) $response->json('message', $response->body());

        throw new CourierException($message !== '' ? $message : 'Courier request failed.', $response->status());
    }
}
