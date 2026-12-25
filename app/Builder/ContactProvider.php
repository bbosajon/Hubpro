<?php

namespace App\Builder;

use App\Services\New\ContactService;
use App\Services\New\RecaptchaService;
use Modules\Builder\app\Contracts\ContactProvider as ContactProviderContract;

class ContactProvider implements ContactProviderContract
{
    private const UNCOLLECTED_MOBILE_NUMBER = '';

    public function __construct(
        private readonly ContactService $contactService,
        private readonly RecaptchaService $recaptchaService,
    ) {}

    public function submit(array $payload): array
    {
        $recaptchaError = $this->verifyRecaptcha(
            $payload['recaptchaToken'] ?? null,
            $payload['ip'] ?? null,
        );
        if ($recaptchaError) {
            return ['success' => false, 'errors' => [$recaptchaError]];
        }

        try {
            $this->contactService->create(data: [
                'name' => (string) ($payload['name'] ?? ''),
                'email' => (string) ($payload['email'] ?? ''),
                'mobile_number' => self::UNCOLLECTED_MOBILE_NUMBER,
                'subject' => (string) ($payload['subject'] ?? ''),
                'message' => (string) ($payload['message'] ?? ''),
            ]);
        } catch (\Throwable) {
            return ['success' => false, 'errors' => [[
                'code' => 'persist',
                'message' => translate('Could not send your message') ?: 'Could not send your message.',
            ]]];
        }

        return ['success' => true];
    }

    public function recaptchaSiteKey(): ?string
    {
        $settings = getWebConfig(name: 'recaptcha');
        if (! \is_array($settings) || (int) ($settings['status'] ?? 0) !== 1) {
            return null;
        }
        $key = (string) ($settings['site_key'] ?? '');

        return $key !== '' ? $key : null;
    }

    private function verifyRecaptcha(?string $token, ?string $ip): ?array
    {
        $settings = getWebConfig(name: 'recaptcha');
        if (! \is_array($settings) || (int) ($settings['status'] ?? 0) !== 1) {
            return null;
        }

        $verification = $this->recaptchaService->verifyChallenge(
            recaptchaSettings: $settings,
            isFirebaseTokenAccepted: false,
            token: $token,
            typedCaptcha: null,
            expectedCaptcha: null,
            remoteIp: $ip,
        );

        if ($verification['verified']) {
            return null;
        }

        return ['code' => 'recaptcha', 'message' => translate('ReCAPTCHA failed') ?: 'ReCAPTCHA failed.'];
    }
}
