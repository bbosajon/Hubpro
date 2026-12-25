<?php

namespace App\Traits;

use App\Enums\SessionKey;
use App\Services\New\RecaptchaService;
use Gregwar\Captcha\CaptchaBuilder;
use Illuminate\Http\Request;

trait CaptchaSessionTrait
{
    /** @return array{status: bool, message: string, fallback: bool, reason: ?string, challenge: string} */
    private function verifyCaptchaChallenge(Request $request, string $sessionKey, ?string $action, bool $acceptsFirebaseToken = false): array
    {
        $firebaseOtpVerification = getWebConfig(name: 'firebase_otp_verification') ?? [];

        $recaptchaSettings = getWebConfig(name: 'recaptcha');

        $verification = app(RecaptchaService::class)->verifyChallenge(
            recaptchaSettings: $recaptchaSettings,
            isFirebaseTokenAccepted: $acceptsFirebaseToken && ! empty($firebaseOtpVerification['status']),
            token: $this->captchaInput(value: $request['g-recaptcha-response']),
            typedCaptcha: $this->captchaInput(value: $request['default_captcha_value']),
            expectedCaptcha: $this->captchaInput(value: session($sessionKey)),
            action: $action,
            remoteIp: $request->ip(),
            isImageFallbackOffered: (bool) session(SessionKey::DEFAULT_CAPTCHA_REQUIRED),
        );

        $isFallbackOffered = ! $verification['verified']
            && $verification['challenge'] === RecaptchaService::CHALLENGE_RECAPTCHA
            && in_array($verification['reason'], RecaptchaService::IMAGE_FALLBACK_REASONS, true);

        if ($verification['reason'] === RecaptchaService::REASON_CREDENTIALS_REJECTED) {
            app(RecaptchaService::class)->markCredentialsRejected(
                siteKey: (string) ($recaptchaSettings['site_key'] ?? ''),
                secretKey: (string) ($recaptchaSettings['secret_key'] ?? ''),
            );
        }

        if ($isFallbackOffered) {
            session()->put(SessionKey::DEFAULT_CAPTCHA_REQUIRED, true);
        }

        if ($verification['verified'] && $verification['challenge'] !== RecaptchaService::CHALLENGE_FIREBASE) {
            session()->forget($sessionKey);
        }

        return [
            'status' => $verification['verified'],
            'message' => $isFallbackOffered
                ? translate('ReCAPTCHA is not available right now. Please type the captcha shown')
                : $this->captchaChallengeMessage(verification: $verification),
            'fallback' => $isFallbackOffered,
            'reason' => $verification['reason'],
            'challenge' => $verification['challenge'],
        ];
    }

    private function issueCaptchaImage(string $sessionKey, int $phraseLength): CaptchaBuilder
    {
        $captchaBuilder = app(RecaptchaService::class)->generateCaptchaImage(phraseLength: $phraseLength);

        session()->put($sessionKey, $captchaBuilder->getPhrase());

        return $captchaBuilder;
    }

    /** @param  array{verified: bool, reason: ?string, challenge: string}  $verification */
    private function captchaChallengeMessage(array $verification): string
    {
        if ($verification['verified']) {
            return translate('ReCAPTCHA verification successful');
        }

        return $verification['challenge'] === RecaptchaService::CHALLENGE_RECAPTCHA
            ? translate('ReCAPTCHA verification failed')
            : translate('ReCAPTCHA failed');
    }

    private function captchaInput(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
