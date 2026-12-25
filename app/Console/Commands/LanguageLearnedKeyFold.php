<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class LanguageLearnedKeyFold extends Command
{
    protected $signature = 'lang:fold-learned {--locale= : Restrict to a single locale}';

    protected $description = 'Fold the keys translate() buffered into each locale new-messages.php and the base file';

    private int $abortedLocales = 0;

    public function handle(): int
    {
        $this->abortedLocales = 0;
        $onlyLocale = $this->option('locale');
        $foldedKeys = withLanguageFileLock(fn (): int => $this->foldBuffers(onlyLocale: $onlyLocale ?: null));

        $this->info("Folded {$foldedKeys} learned key(s).");

        return $this->abortedLocales > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function foldBuffers(?string $onlyLocale): int
    {
        $directory = getTranslationBufferDirectory();
        $locales = [];

        foreach (glob($directory.'/*.{log,processing}', GLOB_BRACE) ?: [] as $path) {
            $locales[pathinfo($path, PATHINFO_FILENAME)] = true;
        }

        $foldedKeys = 0;

        foreach (array_keys($locales) as $locale) {
            if ($onlyLocale !== null && $locale !== $onlyLocale) {
                continue;
            }

            $foldedKeys += $this->foldLocale(locale: $locale, directory: $directory);
        }

        return $foldedKeys;
    }

    private function foldLocale(string $locale, string $directory): int
    {
        $logPath = $directory.'/'.$locale.'.log';
        $processingPath = $directory.'/'.$locale.'.processing';
        $foldedKeys = 0;

        if (is_file($processingPath)) {
            $folded = $this->foldProcessingFile(locale: $locale, processingPath: $processingPath);

            if ($folded === null) {
                return 0;
            }

            $foldedKeys += $folded;
        }

        if (is_file($logPath) && rename($logPath, $processingPath)) {
            $foldedKeys += $this->foldProcessingFile(locale: $locale, processingPath: $processingPath) ?? 0;
        }

        return $foldedKeys;
    }

    private function foldProcessingFile(string $locale, string $processingPath): ?int
    {
        $keys = $this->readBufferedKeys(locale: $locale, processingPath: $processingPath);
        $foldedKeys = $this->unionIntoLanguageFiles(locale: $locale, keys: $keys);

        if ($foldedKeys === null) {
            $this->abortedLocales++;
            $this->error("Skipped locale {$locale}: a language file exists but could not be read; the buffer is kept for the next run.");

            return null;
        }

        unlink($processingPath);

        return $foldedKeys;
    }

    private function readBufferedKeys(string $locale, string $processingPath): array
    {
        $keys = [];

        foreach (file($processingPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$lineLocale, $key] = array_pad(explode("\t", $line, 2), 2, '');

            if ($lineLocale !== $locale || ! isPersistableTranslationKey($key)) {
                continue;
            }

            $keys[normalizeTranslationKey($key)] = true;
        }

        return array_keys($keys);
    }

    private function unionIntoLanguageFiles(string $locale, array $keys): ?int
    {
        $languageDirectory = base_path('resources/lang/'.$locale);
        $messagesPath = $languageDirectory.'/messages.php';
        $newMessagesPath = $languageDirectory.'/new-messages.php';
        $baseMessagesPath = getBaseLanguageMessagesPath();

        $baseMessages = readLanguageMessagesFile(path: $baseMessagesPath);
        $translatedMessages = readLanguageMessagesFile(path: $messagesPath);
        $newMessages = readLanguageMessagesFile(path: $newMessagesPath);

        if ($baseMessages === null || $translatedMessages === null || $newMessages === null) {
            return null;
        }

        $addedToBase = 0;
        $addedToNew = 0;

        foreach ($keys as $key) {
            $baseText = $baseMessages[$key] ?? null;

            if ($baseText === null) {
                $baseText = preg_match('/^\p{Ll}{1,2}\p{Lu}/u', $key) ? $key : ucfirst($key);
                $baseMessages[$key] = $baseText;
                $addedToBase++;
            }

            if (is_file($messagesPath) && ! array_key_exists($key, $translatedMessages) && ! array_key_exists($key, $newMessages)) {
                $newMessages[$key] = (string) $baseText;
                $addedToNew++;
            }
        }

        if ($addedToBase > 0 && ! writeLanguageMessagesFile(path: $baseMessagesPath, messages: $baseMessages)) {
            return null;
        }

        if ($addedToNew > 0 && ! writeLanguageMessagesFile(path: $newMessagesPath, messages: $newMessages)) {
            return null;
        }

        return $addedToNew;
    }
}
