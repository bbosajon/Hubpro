<?php

namespace App\Services\New\Language;

use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

class LanguageChangeNotifyService
{
    public const TOPIC = 'language_changed';

    public const EVENT = 'language_changed';

    public function hasChanged(array $previousLanguages, array $currentLanguages): bool
    {
        return $this->getState(languages: $previousLanguages) !== $this->getState(languages: $currentLanguages);
    }

    public function getState(array $languages): array
    {
        $defaultLanguage = 'en';
        $activeLanguages = [];

        foreach ($languages as $language) {
            if (empty($language['code'])) {
                continue;
            }

            if (! empty($language['default'])) {
                $defaultLanguage = $language['code'];
            }

            if (! array_key_exists('status', $language) || (int) $language['status'] === 1) {
                $activeLanguages[] = $language['code'];
            }
        }

        return [
            'default_language' => $defaultLanguage,
            'active_languages' => $activeLanguages,
        ];
    }

    public function getContentLanguages(array $state, array $contentCodes): array
    {
        $codes = array_values(array_filter(
            $contentCodes,
            fn ($code) => is_string($code) && $code !== '' && in_array($code, $state['active_languages'], true),
        ));

        return array_values(array_unique([$state['default_language'], ...$codes]));
    }

    public function notifyChanged(array $languages): bool
    {
        if (! $this->hasPushCredentials()) {
            return false;
        }

        $state = $this->getState(languages: $languages);
        $contentLanguages = $this->getContentLanguages(state: $state, contentCodes: (array) getWebConfig('pnc_language'));
        $message = CloudMessage::withTarget('topic', self::TOPIC)
            ->withData([
                'event' => self::EVENT,
                'default_language' => $state['default_language'],
                'active_languages' => json_encode($state['active_languages']),
                'content_languages' => json_encode($contentLanguages),
            ])
            ->withWebPushConfig(['headers' => ['Urgency' => 'high']])
            ->withAndroidConfig(['priority' => 'high'])
            ->withApnsConfig([
                'headers' => ['apns-push-type' => 'background', 'apns-priority' => '5'],
                'payload' => ['aps' => ['content-available' => 1]],
            ]);

        try {
            app(Messaging::class)->send($message);
        } catch (Throwable $exception) {
            Log::warning('FCM language change message failed', ['default_language' => $state['default_language'], 'error' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    private function hasPushCredentials(): bool
    {
        $key = (array) getWebConfig('push_notification_key');

        return ! empty($key['project_id']) && ! empty($key['client_email']) && ! empty($key['private_key']);
    }
}
