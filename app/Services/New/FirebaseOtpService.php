<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Traits\ConnectionTestCheckTrait;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class FirebaseOtpService
{
    use ConnectionTestCheckTrait;

    public const CHECK_API_KEY = 'api_key';

    private const PROJECT_CONFIG_ENDPOINT = 'https://identitytoolkit.googleapis.com/v1/projects';

    private const SESSION_CACHE_PREFIX = 'v6:firebase-otp-session:';

    private const CONNECT_TIMEOUT = 2;

    private const REQUEST_TIMEOUT = 4;

    private const VERIFY_ENDPOINT = 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithPhoneNumber';

    private const SEND_CODE_ENDPOINT = 'https://identitytoolkit.googleapis.com/v1/accounts:sendVerificationCode';

    public const CONNECTION_FAILED = 'connection_failed';

    /**
     * @return array{sent: bool, session_info: ?string, error: ?string}
     */
    public function sendPhoneOtp(string $apiKey, string $phoneNumber, ?string $recaptchaToken = null): array
    {
        if ($apiKey === '') {
            return ['sent' => false, 'session_info' => null, 'error' => 'missing_api_key'];
        }

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::REQUEST_TIMEOUT)
                ->post(self::SEND_CODE_ENDPOINT.'?key='.$apiKey, [
                    'phoneNumber' => $phoneNumber,
                    'recaptchaToken' => $recaptchaToken,
                ]);
        } catch (ConnectionException) {
            return ['sent' => false, 'session_info' => null, 'error' => self::CONNECTION_FAILED];
        }

        $body = $response->json();

        return [
            'sent' => $response->successful(),
            'session_info' => trim($body['sessionInfo'] ?? ''),
            'error' => $body['error']['message'] ?? null,
        ];
    }

    public function rememberSession(string $identity, string $sessionInfo, int $ttlSeconds): void
    {
        Cache::put(self::SESSION_CACHE_PREFIX.sha1($identity), $sessionInfo, $ttlSeconds);
    }

    public function rememberedSession(string $identity): ?string
    {
        return Cache::get(self::SESSION_CACHE_PREFIX.sha1($identity));
    }

    public function forgetSession(string $identity): void
    {
        Cache::forget(self::SESSION_CACHE_PREFIX.sha1($identity));
    }

    /**
     * @return array{verified: bool, phone_number: ?string, error: ?string}
     */
    public function verifyPhoneOtp(string $apiKey, string $sessionInfo, string $phoneNumber, string $code): array
    {
        if ($apiKey === '') {
            return ['verified' => false, 'phone_number' => null, 'error' => 'missing_api_key'];
        }

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::REQUEST_TIMEOUT)
                ->post(self::VERIFY_ENDPOINT.'?key='.$apiKey, [
                    'sessionInfo' => $sessionInfo,
                    'phoneNumber' => $phoneNumber,
                    'code' => $code,
                ]);
        } catch (ConnectionException) {
            return ['verified' => false, 'phone_number' => null, 'error' => self::CONNECTION_FAILED];
        }

        $body = $response->json();

        return [
            'verified' => $response->successful() && ! isset($body['error']),
            'phone_number' => $body['phoneNumber'] ?? null,
            'error' => $body['error']['message'] ?? null,
        ];
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testWebApiKey(string $apiKey): array
    {
        try {
            $response = $this->connectionTestClient()->get(self::PROJECT_CONFIG_ENDPOINT, ['key' => $apiKey]);
        } catch (ConnectionException) {
            return $this->webApiKeyTestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE);
        }

        if ($response->successful() && filled($response->json('projectId'))) {
            return $this->webApiKeyTestResult(reason: null);
        }

        $errorText = strtolower((string) $response->json('error.message').' '.implode(' ', array_column((array) $response->json('error.details', []), 'reason')));

        return $this->webApiKeyTestResult(reason: match (true) {
            str_contains($errorText, 'referer') || str_contains($errorText, 'referrer') => ConnectionTestOutcome::REASON_KEY_RESTRICTED,
            str_contains($errorText, 'service_disabled') || str_contains($errorText, 'has not been used') => ConnectionTestOutcome::REASON_API_DISABLED,
            default => $this->httpFailureReason(response: $response),
        });
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function webApiKeyTestResult(?string $reason): array
    {
        return $this->orderedConnectionTestResult(checkOrder: [self::CHECK_API_KEY], reason: $reason, failedCheck: self::CHECK_API_KEY);
    }
}
