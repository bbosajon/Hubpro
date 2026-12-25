<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Traits\ConnectionTestCheckTrait;
use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

class SocialProfileService
{
    use ConnectionTestCheckTrait;

    public const CHECK_KEY_FILE = 'key_file';

    public const CHECK_CREDENTIALS = 'credentials';

    private const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const CONNECTION_TEST_CODE = 'connection-test';

    private const ACCEPTED_CLIENT_ERRORS = ['invalid_grant', 'redirect_uri_mismatch'];

    private const APPLE_CLIENT_SECRET_LIFETIME = '+5 minutes';

    public const MEDIUM_GOOGLE = 'google';

    public const MEDIUM_FACEBOOK = 'facebook';

    public const MEDIUM_APPLE = 'apple';

    private const CONNECT_TIMEOUT = 2;

    private const REQUEST_TIMEOUT = 4;

    private const GOOGLE_TOKEN_INFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const GOOGLE_CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const GOOGLE_CERTS_CACHE_KEY = 'google_oauth_signing_keys';

    private const GOOGLE_CERTS_CACHE_SECONDS = 21600;

    private const GOOGLE_ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    private const FACEBOOK_GRAPH_URL = 'https://graph.facebook.com';

    private const APPLE_AUDIENCE = 'https://appleid.apple.com';

    /** @return array<int, string> */
    public static function mediums(): array
    {
        return [self::MEDIUM_GOOGLE, self::MEDIUM_FACEBOOK, self::MEDIUM_APPLE];
    }

    /** @return array{social_id: string, email: ?string, email_verified: bool, f_name: string, l_name: string}|null */
    public function fetchProfile(string $medium, string $token, ?string $uniqueId = null, array $appleConfig = [], array $socialConfig = []): ?array
    {
        $profile = match ($medium) {
            self::MEDIUM_GOOGLE => $this->googleProfile(token: $token, config: $socialConfig),
            self::MEDIUM_FACEBOOK => $this->facebookProfile(token: $token, config: $socialConfig),
            self::MEDIUM_APPLE => $this->appleProfile(uniqueId: (string) $uniqueId, config: $appleConfig),
            default => null,
        };

        return $profile === null ? null : $this->normalize(profile: $profile);
    }

    private function googleProfile(string $token, array $config): ?array
    {
        $clientIds = $this->configuredClientIds(config: $config, fallback: (string) config('services.google.client_id'));

        if ($clientIds === []) {
            return null;
        }

        return substr_count($token, '.') === 2
            ? $this->googleIdTokenProfile(token: $token, clientIds: $clientIds)
            : $this->googleAccessTokenProfile(token: $token, clientIds: $clientIds);
    }

    private function googleIdTokenProfile(string $token, array $clientIds): ?array
    {
        $claims = $this->decodeGoogleIdToken(token: $token);

        if ($claims === null || ! in_array($claims['iss'] ?? null, self::GOOGLE_ISSUERS, true)) {
            return null;
        }

        $audiences = array_filter(array_merge((array) ($claims['aud'] ?? []), (array) ($claims['azp'] ?? [])));

        if (array_intersect(array_map('strval', $audiences), $clientIds) === []) {
            return null;
        }

        return [
            'id' => $claims['sub'] ?? null,
            'email' => $claims['email'] ?? null,
            'email_verified' => $this->isTrue(value: $claims['email_verified'] ?? false),
            'name' => $claims['name'] ?? null,
        ];
    }

    private function decodeGoogleIdToken(string $token): ?array
    {
        try {
            return (array) JWT::decode($token, JWK::parseKeySet($this->googleSigningKeys(), 'RS256'));
        } catch (Throwable) {
            return null;
        }
    }

    private function googleSigningKeys(): array
    {
        $keys = Cache::get(self::GOOGLE_CERTS_CACHE_KEY);

        if (is_array($keys) && $keys !== []) {
            return $keys;
        }

        $response = $this->request()->get(self::GOOGLE_CERTS_URL);
        $keys = $response->successful() ? $response->json() : null;

        if (! is_array($keys) || empty($keys['keys'])) {
            return [];
        }

        Cache::put(self::GOOGLE_CERTS_CACHE_KEY, $keys, self::GOOGLE_CERTS_CACHE_SECONDS);

        return $keys;
    }

    private function googleAccessTokenProfile(string $token, array $clientIds): ?array
    {
        $tokenInfo = $this->request()->get(self::GOOGLE_TOKEN_INFO_URL, ['access_token' => $token]);

        if (! $tokenInfo->successful()) {
            return null;
        }

        $audiences = array_filter([(string) $tokenInfo->json('aud'), (string) $tokenInfo->json('azp')]);

        if (array_intersect($audiences, $clientIds) === []) {
            return null;
        }

        $response = $this->request()->get('https://www.googleapis.com/oauth2/v1/userinfo', ['access_token' => $token]);

        if (! $response->successful()) {
            return null;
        }

        $tokenSubject = (string) ($tokenInfo->json('sub') ?? $tokenInfo->json('user_id'));

        if ($tokenSubject !== '' && $tokenSubject !== (string) $response->json('id')) {
            return null;
        }

        return $response->json() + [
            'email_verified' => $this->isTrue(value: $tokenInfo->json('email_verified') ?? $response->json('verified_email')),
        ];
    }

    private function facebookProfile(string $token, array $config): ?array
    {
        $appId = trim((string) ($config['client_id'] ?? ''));
        $appSecret = trim((string) ($config['client_secret'] ?? ''));

        if ($appId === '' || $appSecret === '') {
            return null;
        }

        $debug = $this->request()->get(self::FACEBOOK_GRAPH_URL.'/debug_token', [
            'input_token' => $token,
            'access_token' => $appId.'|'.$appSecret,
        ]);

        if (! $debug->successful()
            || ! $this->isTrue(value: $debug->json('data.is_valid'))
            || (string) $debug->json('data.app_id') !== $appId) {
            return null;
        }

        $response = $this->request()->get(self::FACEBOOK_GRAPH_URL.'/me', [
            'access_token' => $token,
            'fields' => 'id,name,email',
        ]);

        if (! $response->successful()) {
            return null;
        }

        $debugUserId = (string) $debug->json('data.user_id');

        if ($debugUserId !== '' && $debugUserId !== (string) $response->json('id')) {
            return null;
        }

        return $response->json() + ['email_verified' => ! empty($response->json('email'))];
    }

    private function appleProfile(string $uniqueId, array $config): ?array
    {
        if (($config['service_file'] ?? '') === '' || ($config['team_id'] ?? '') === '') {
            return null;
        }

        $privateKey = $this->getApplePrivateKey(fileName: (string) $config['service_file']);

        if ($privateKey === null) {
            return null;
        }

        $clientSecret = JWT::encode([
            'iss' => $config['team_id'],
            'iat' => strtotime('now'),
            'exp' => strtotime('+60 days'),
            'aud' => self::APPLE_AUDIENCE,
            'sub' => $config['client_id'] ?? '',
        ], $privateKey, 'ES256', $config['key_id'] ?? '');

        $response = $this->request()->asForm()->post(self::APPLE_AUDIENCE.'/auth/token', [
            'grant_type' => 'authorization_code',
            'code' => $uniqueId,
            'redirect_uri' => $config['redirect_url'] ?? '',
            'client_id' => $config['client_id'] ?? '',
            'client_secret' => $clientSecret,
        ]);

        if (! $response->successful() || ! isset($response['id_token'])) {
            return null;
        }

        $claims = json_decode(base64_decode(explode('.', $response['id_token'])[1] ?? ''), true);

        return is_array($claims) ? $claims + ['id' => $claims['sub'] ?? null] : null;
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testGoogleCredentials(string $clientId, string $clientSecret, string $redirectUri): array
    {
        return $this->oauthCodeProbeResult(request: fn (): Response => $this->connectionTestClient()->asForm()->post(self::GOOGLE_TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => self::CONNECTION_TEST_CODE,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
        ]), checkOrder: [self::CHECK_CREDENTIALS]);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testFacebookCredentials(string $appId, string $appSecret): array
    {
        try {
            $response = $this->connectionTestClient()->get(self::FACEBOOK_GRAPH_URL.'/oauth/access_token', [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'grant_type' => 'client_credentials',
            ]);
        } catch (ConnectionException) {
            return $this->orderedConnectionTestResult(checkOrder: [self::CHECK_CREDENTIALS], reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_CREDENTIALS);
        }

        $reason = $response->successful() && filled($response->json('access_token')) ? null : $this->httpFailureReason(response: $response);

        return $this->orderedConnectionTestResult(checkOrder: [self::CHECK_CREDENTIALS], reason: $reason, failedCheck: self::CHECK_CREDENTIALS);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testAppleCredentials(string $serviceId, string $teamId, string $keyId, ?string $privateKey, string $redirectUri): array
    {
        $checkOrder = [self::CHECK_KEY_FILE, self::CHECK_CREDENTIALS];

        if (blank($privateKey)) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_KEY_FILE_MISSING, failedCheck: self::CHECK_KEY_FILE);
        }

        try {
            $clientSecret = JWT::encode([
                'iss' => $teamId,
                'iat' => time(),
                'exp' => strtotime(self::APPLE_CLIENT_SECRET_LIFETIME),
                'aud' => self::APPLE_AUDIENCE,
                'sub' => $serviceId,
            ], (string) $privateKey, 'ES256', $keyId);
        } catch (DomainException|InvalidArgumentException|UnexpectedValueException) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_INVALID_FORMAT, failedCheck: self::CHECK_KEY_FILE);
        }

        return $this->oauthCodeProbeResult(request: fn (): Response => $this->connectionTestClient()->asForm()->post(self::APPLE_AUDIENCE.'/auth/token', [
            'grant_type' => 'authorization_code',
            'code' => self::CONNECTION_TEST_CODE,
            'redirect_uri' => $redirectUri,
            'client_id' => $serviceId,
            'client_secret' => $clientSecret,
        ]), checkOrder: $checkOrder);
    }

    /**
     * @param  array<int, string>  $checkOrder
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    private function oauthCodeProbeResult(callable $request, array $checkOrder): array
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_CREDENTIALS);
        }

        $reason = match (true) {
            in_array($response->json('error'), self::ACCEPTED_CLIENT_ERRORS, true) => null,
            $response->json('error') === 'invalid_client' => ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
            $response->serverError() => ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE,
            default => ConnectionTestOutcome::REASON_UNKNOWN,
        };

        return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: $reason, failedCheck: self::CHECK_CREDENTIALS);
    }

    public function getApplePrivateKey(string $fileName): ?string
    {
        $disk = Storage::disk(BusinessSettingService::PRIVATE_FILE_DISK);
        $keyPath = BusinessSettingService::APPLE_LOGIN_KEY_DIRECTORY.basename($fileName);

        return $disk->exists($keyPath) ? $disk->get($keyPath) : null;
    }

    private function normalize(array $profile): ?array
    {
        $socialId = $profile['id'] ?? $profile['sub'] ?? null;

        if ($socialId === null) {
            return null;
        }

        $name = trim((string) ($profile['name'] ?? strstr((string) ($profile['email'] ?? ''), '@', true)));
        $parts = array_values(array_filter(explode(' ', $name)));

        return [
            'social_id' => (string) $socialId,
            'email' => $profile['email'] ?? null,
            'email_verified' => $this->isTrue(value: $profile['email_verified'] ?? false),
            'f_name' => count($parts) > 1 ? implode(' ', array_slice($parts, 0, -1)) : ($parts[0] ?? ''),
            'l_name' => count($parts) > 1 ? end($parts) : '',
        ];
    }

    /** @return array<int, string> */
    private function configuredClientIds(array $config, string $fallback): array
    {
        $allowedAudiences = explode(',', (string) config('services.google.allowed_audiences'));
        $ids = array_map('trim', array_merge([(string) ($config['client_id'] ?? ''), $fallback], $allowedAudiences));

        return array_values(array_filter(array_unique($ids)));
    }

    public function isEmailVerified(string $medium, array $rawProfile): bool
    {
        return match ($medium) {
            self::MEDIUM_FACEBOOK => true,
            self::MEDIUM_GOOGLE, self::MEDIUM_APPLE => $this->isTrue(value: $rawProfile['email_verified'] ?? $rawProfile['verified_email'] ?? false),
            default => false,
        };
    }

    private function isTrue(mixed $value): bool
    {
        return $value === true || $value === 'true' || $value === 1 || $value === '1';
    }

    private function request(): PendingRequest
    {
        return Http::connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::REQUEST_TIMEOUT);
    }
}
