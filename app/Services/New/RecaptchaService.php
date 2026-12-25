<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Enums\SessionKey;
use App\Traits\ConnectionTestCheckTrait;
use Gregwar\Captcha\CaptchaBuilder;
use Gregwar\Captcha\PhraseBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class RecaptchaService
{
    use ConnectionTestCheckTrait;

    public function __construct(
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public const REASON_TOKEN_MISSING = 'token_missing';

    public const REASON_VERIFICATION_FAILED = 'verification_failed';

    public const REASON_SCORE_TOO_LOW = 'score_too_low';

    public const REASON_ACTION_MISMATCH = 'action_mismatch';

    public const REASON_GATEWAY_UNAVAILABLE = 'gateway_unavailable';

    public const REASON_CAPTCHA_MISMATCH = 'captcha_mismatch';

    public const REASON_CREDENTIALS_REJECTED = 'credentials_rejected';

    public const IMAGE_FALLBACK_REASONS = [
        self::REASON_TOKEN_MISSING,
        self::REASON_VERIFICATION_FAILED,
        self::REASON_GATEWAY_UNAVAILABLE,
        self::REASON_CREDENTIALS_REJECTED,
    ];

    public const CHALLENGE_FIREBASE = 'firebase';

    public const CHALLENGE_RECAPTCHA = 'recaptcha';

    public const CHALLENGE_IMAGE = 'image';

    public const CONTACT_SESSION_KEY = 'default_captcha_value_contact';

    public const CUSTOMER_AUTH_SESSION_KEY = 'default_recaptcha_id_customer_auth';

    public const VENDOR_FORGOT_PASSWORD_SESSION_KEY = 'default_recaptcha_id_vendor_forgot_password';

    public const ADMIN_SMS_SESSION_KEY = 'adminSMSRecaptchaSessionKey';

    public const CAPTCHA_SESSION_KEYS = [
        SessionKey::ADMIN_RECAPTCHA_KEY,
        SessionKey::EMPLOYEE_RECAPTCHA_KEY,
        SessionKey::VENDOR_RECAPTCHA_KEY,
        self::CONTACT_SESSION_KEY,
        self::CUSTOMER_AUTH_SESSION_KEY,
        self::VENDOR_FORGOT_PASSWORD_SESSION_KEY,
        self::ADMIN_SMS_SESSION_KEY,
    ];

    public const CHECK_SECRET_KEY = 'secret_key';

    public const CHECK_SITE_KEY = 'site_key';

    public const CHECK_KEY_PAIR = 'key_pair';

    public const CHECK_DOMAIN = 'domain';

    public const BROWSER_PROBE_PASSED = 'passed';

    public const BROWSER_PROBE_FAILED = 'failed';

    private const VERIFY_ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

    private const CONNECTION_TEST_TOKEN = 'connection-test';

    private const REJECTED_SECRET_ERROR_CODES = ['invalid-input-secret', 'missing-input-secret'];

    private const UNCHECKED_TOKEN_ERROR_CODES = ['browser-error', 'timeout-or-duplicate'];

    private const REJECTED_CREDENTIALS_SETTING = 'recaptcha_rejected_credentials';

    private const REJECTED_CREDENTIAL_CHECKS = [self::CHECK_SITE_KEY, self::CHECK_SECRET_KEY, self::CHECK_KEY_PAIR];

    private const MINIMUM_SCORE = 0.5;

    private const CAPTCHA_IMAGE_WIDTH = 100;

    private const CAPTCHA_IMAGE_HEIGHT = 40;

    private const CAPTCHA_MAX_ANGLE = 25;

    private const CAPTCHA_BACKGROUND_RGB = [220, 210, 230];

    /** @return array{verified: bool, reason: ?string} */
    public function verifyToken(string $secretKey, ?string $token, ?string $action = null, ?string $remoteIp = null): array
    {
        if (empty($token)) {
            return ['verified' => false, 'reason' => self::REASON_TOKEN_MISSING];
        }

        try {
            $result = Http::asForm()->post(self::VERIFY_ENDPOINT, [
                'secret' => $secretKey,
                'response' => $token,
                'remoteip' => $remoteIp,
            ])->json();
        } catch (ConnectionException) {
            return ['verified' => false, 'reason' => self::REASON_GATEWAY_UNAVAILABLE];
        }

        if (array_intersect(self::REJECTED_SECRET_ERROR_CODES, (array) ($result['error-codes'] ?? [])) !== []) {
            return ['verified' => false, 'reason' => self::REASON_CREDENTIALS_REJECTED];
        }

        if (! ($result['success'] ?? false)) {
            return ['verified' => false, 'reason' => self::REASON_VERIFICATION_FAILED];
        }

        if (isset($result['score']) && $result['score'] < self::MINIMUM_SCORE) {
            return ['verified' => false, 'reason' => self::REASON_SCORE_TOO_LOW];
        }

        if ($action !== null && isset($result['action']) && $result['action'] !== $action) {
            return ['verified' => false, 'reason' => self::REASON_ACTION_MISMATCH];
        }

        return ['verified' => true, 'reason' => null];
    }

    public function usableSettings(?array $settings): ?array
    {
        if (($settings['status'] ?? null) != 1) {
            return $settings;
        }

        if (! $this->isCredentialsRejected(siteKey: (string) ($settings['site_key'] ?? ''), secretKey: (string) ($settings['secret_key'] ?? ''))) {
            return $settings;
        }

        return [...$settings, 'status' => 0];
    }

    public function isCredentialsRejected(string $siteKey, string $secretKey): bool
    {
        $rejectedFingerprint = $this->rejectedFingerprint();

        return $rejectedFingerprint !== null
            && hash_equals($rejectedFingerprint, $this->credentialsFingerprint(siteKey: $siteKey, secretKey: $secretKey));
    }

    public function markCredentialsRejected(string $siteKey, string $secretKey): void
    {
        $fingerprint = $this->credentialsFingerprint(siteKey: $siteKey, secretKey: $secretKey);

        if ($this->rejectedFingerprint() !== $fingerprint) {
            $this->storeRejectedFingerprint(fingerprint: $fingerprint);
        }
    }

    public function clearCredentialsRejection(): void
    {
        if ($this->rejectedFingerprint() !== null) {
            $this->storeRejectedFingerprint(fingerprint: null);
        }
    }

    /** @param  array{connected: bool, reason: ?string, checks: array<string, string>}  $result */
    public function recordConnectionResult(string $siteKey, string $secretKey, array $result): bool
    {
        if ($result['connected']) {
            $this->clearCredentialsRejection();

            return false;
        }

        if ($result['reason'] === ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE) {
            return false;
        }

        $isRejected = collect(self::REJECTED_CREDENTIAL_CHECKS)
            ->contains(fn (string $check): bool => ($result['checks'][$check] ?? null) === ConnectionTestOutcome::STATE_FAILED);

        if ($isRejected) {
            $this->markCredentialsRejected(siteKey: $siteKey, secretKey: $secretKey);
        }

        return $isRejected;
    }

    private function rejectedFingerprint(): ?string
    {
        $setting = $this->businessSettingService->getValueByType(type: self::REJECTED_CREDENTIALS_SETTING);
        $fingerprint = is_array($setting) ? ($setting['fingerprint'] ?? null) : null;

        return is_string($fingerprint) && $fingerprint !== '' ? $fingerprint : null;
    }

    private function storeRejectedFingerprint(?string $fingerprint): void
    {
        $this->businessSettingService->updateOrInsert(
            params: ['type' => self::REJECTED_CREDENTIALS_SETTING],
            data: ['value' => json_encode(['fingerprint' => $fingerprint])],
        );
    }

    private function credentialsFingerprint(string $siteKey, string $secretKey): string
    {
        return hash('sha256', $siteKey.'|'.$secretKey);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testSecretKey(string $secretKey): array
    {
        try {
            $response = Http::connectTimeout(ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS)
                ->timeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS)
                ->asForm()
                ->post(self::VERIFY_ENDPOINT, [
                    'secret' => $secretKey,
                    'response' => self::CONNECTION_TEST_TOKEN,
                ]);
        } catch (ConnectionException) {
            return $this->secretKeyTestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, state: ConnectionTestOutcome::STATE_NOT_CHECKED);
        }

        $errorCodes = (array) ($response->json('error-codes') ?? []);

        if (! $response->successful() || ! is_array($response->json())) {
            return $this->secretKeyTestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, state: ConnectionTestOutcome::STATE_NOT_CHECKED);
        }

        if (array_intersect(self::REJECTED_SECRET_ERROR_CODES, $errorCodes) !== []) {
            return $this->secretKeyTestResult(reason: ConnectionTestOutcome::REASON_INVALID_CREDENTIALS, state: ConnectionTestOutcome::STATE_FAILED);
        }

        return $this->secretKeyTestResult(reason: null, state: ConnectionTestOutcome::STATE_PASSED);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testKeyPair(string $secretKey, string $siteKeyProbeStatus, ?string $token, string $expectedHostname): array
    {
        $checkOrder = [self::CHECK_SITE_KEY, self::CHECK_SECRET_KEY, self::CHECK_KEY_PAIR, self::CHECK_DOMAIN];

        if ($siteKeyProbeStatus !== self::BROWSER_PROBE_PASSED || blank($token)) {
            return $this->siteKeyRejectedResult(secretKey: $secretKey);
        }

        try {
            $response = $this->connectionTestClient()->asForm()->post(self::VERIFY_ENDPOINT, [
                'secret' => $secretKey,
                'response' => $token,
            ]);
        } catch (ConnectionException) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_SECRET_KEY);
        }

        $errorCodes = (array) ($response->json('error-codes') ?? []);

        if (! $response->successful() || ! is_array($response->json())) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_SECRET_KEY);
        }

        if (array_intersect(self::REJECTED_SECRET_ERROR_CODES, $errorCodes) !== []) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_INVALID_CREDENTIALS, failedCheck: self::CHECK_SECRET_KEY);
        }

        if (! $response->json('success') && array_intersect(self::UNCHECKED_TOKEN_ERROR_CODES, $errorCodes) !== []) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_KEY_PAIR);
        }

        if (! $response->json('success')) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_KEY_PAIR_MISMATCH, failedCheck: self::CHECK_KEY_PAIR);
        }

        $result = $this->orderedConnectionTestResult(checkOrder: $checkOrder);

        if (strcasecmp((string) $response->json('hostname'), $expectedHostname) !== 0) {
            $result['checks'][self::CHECK_DOMAIN] = ConnectionTestOutcome::STATE_WARNING;
        }

        return $result;
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function siteKeyRejectedResult(string $secretKey): array
    {
        $secretResult = $this->testSecretKey(secretKey: $secretKey);

        return [
            'connected' => false,
            'reason' => ConnectionTestOutcome::REASON_SITE_KEY_REJECTED,
            'checks' => [
                self::CHECK_SITE_KEY => ConnectionTestOutcome::STATE_FAILED,
                self::CHECK_SECRET_KEY => $secretResult['checks'][self::CHECK_SECRET_KEY],
                self::CHECK_KEY_PAIR => ConnectionTestOutcome::STATE_NOT_CHECKED,
                self::CHECK_DOMAIN => ConnectionTestOutcome::STATE_NOT_CHECKED,
            ],
        ];
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function secretKeyTestResult(?string $reason, string $state): array
    {
        return [
            'connected' => $reason === null,
            'reason' => $reason,
            'checks' => [self::CHECK_SECRET_KEY => $state],
        ];
    }

    /** @return array{verified: bool, reason: ?string, challenge: string} */
    public function verifyChallenge(
        ?array $recaptchaSettings,
        bool $isFirebaseTokenAccepted,
        ?string $token,
        ?string $typedCaptcha,
        ?string $expectedCaptcha,
        ?string $action = null,
        ?string $remoteIp = null,
        bool $isImageFallbackOffered = false,
    ): array {
        $secretKey = (string) ($recaptchaSettings['secret_key'] ?? '');

        if ($isFirebaseTokenAccepted) {
            return [
                'verified' => ! empty($token),
                'reason' => empty($token) ? self::REASON_TOKEN_MISSING : null,
                'challenge' => self::CHALLENGE_FIREBASE,
            ];
        }

        if (($recaptchaSettings['status'] ?? null) == 1 && ! $isImageFallbackOffered) {
            return [
                ...$this->verifyToken(
                    secretKey: $secretKey,
                    token: $token,
                    action: $action,
                    remoteIp: $remoteIp,
                ),
                'challenge' => self::CHALLENGE_RECAPTCHA,
            ];
        }

        $isCaptchaMatched = $this->isCaptchaPhraseMatched(expectedCaptcha: $expectedCaptcha, typedCaptcha: $typedCaptcha);

        return [
            'verified' => $isCaptchaMatched,
            'reason' => $isCaptchaMatched ? null : self::REASON_CAPTCHA_MISMATCH,
            'challenge' => self::CHALLENGE_IMAGE,
        ];
    }

    private function isCaptchaPhraseMatched(?string $expectedCaptcha, ?string $typedCaptcha): bool
    {
        $expectedPhrase = strtolower((string) $expectedCaptcha);

        return $expectedPhrase !== '' && hash_equals($expectedPhrase, strtolower((string) $typedCaptcha));
    }

    public function generateCaptchaImage(int $phraseLength): CaptchaBuilder
    {
        $phraseBuilder = new PhraseBuilder;
        $builder = new CaptchaBuilder($phraseBuilder->build($phraseLength), $phraseBuilder);
        $builder->setBackgroundColor(...self::CAPTCHA_BACKGROUND_RGB);
        $builder->setMaxAngle(self::CAPTCHA_MAX_ANGLE);
        $builder->setMaxBehindLines(0);
        $builder->setMaxFrontLines(0);
        $builder->build(self::CAPTCHA_IMAGE_WIDTH, self::CAPTCHA_IMAGE_HEIGHT);

        return $builder;
    }
}
