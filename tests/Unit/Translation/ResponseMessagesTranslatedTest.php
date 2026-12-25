<?php

namespace Tests\Unit\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResponseMessagesTranslatedTest extends TestCase
{
    public static function languageFiles(): array
    {
        $root = dirname(__DIR__, 3).'/resources/lang';

        return collect(glob($root.'/*/messages.php'))
            ->mapWithKeys(fn (string $path): array => [basename(dirname($path)) => [basename(dirname($path))]])
            ->all();
    }

    #[DataProvider('languageFiles')]
    public function test_every_response_message_has_an_entry_in_the_language_file(string $locale): void
    {
        $entries = $this->normalizedEntries(locale: $locale);

        $missing = array_values(array_filter(
            $this->responseMessages(),
            fn (string $message): bool => ! array_key_exists($message, $entries),
        ));

        $this->assertSame([], $missing, "resources/lang/{$locale}/messages.php has no entry for these config/response.php messages");
    }

    #[DataProvider('languageFiles')]
    public function test_every_response_message_translation_keeps_its_placeholders(string $locale): void
    {
        $entries = $this->normalizedEntries(locale: $locale);
        $broken = [];

        foreach ($this->responseMessages() as $message) {
            if (! array_key_exists($message, $entries)) {
                continue;
            }

            $lost = missingTranslationPlaceholders(key: $message, value: $entries[$message]);

            if ($lost !== []) {
                $broken[$message] = $lost;
            }
        }

        $this->assertSame([], $broken, "resources/lang/{$locale}/messages.php drops placeholders from these config/response.php messages");
    }

    private function responseMessages(): array
    {
        return collect(config('response'))
            ->pluck('message')
            ->filter(fn ($message): bool => is_string($message) && $message !== '')
            ->map(fn (string $message): string => normalizeTranslationKey(key: $message))
            ->unique()
            ->values()
            ->all();
    }

    private function normalizedEntries(string $locale): array
    {
        $entries = [];

        foreach (include base_path("resources/lang/{$locale}/messages.php") as $key => $value) {
            $entries[normalizeTranslationKey(key: (string) $key)] = (string) $value;
        }

        return $entries;
    }
}
