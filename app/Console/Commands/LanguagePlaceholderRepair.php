<?php

namespace App\Console\Commands;

use App\Services\New\Language\LanguageService;
use App\Services\New\Language\TranslationPlaceholderResolver;
use Illuminate\Console\Command;

class LanguagePlaceholderRepair extends Command
{
    protected $signature = 'lang:repair-placeholders
                            {--fix : Write the repaired files instead of only reporting}
                            {--locale= : Restrict to a single locale directory}
                            {--show : List every repaired value and every row sent back to pending}';

    protected $description = 'Restore :placeholder tokens that a translation renamed or dropped, and send unrepairable rows back to pending';

    private const MESSAGES_FILE = 'messages.php';

    private const NEW_MESSAGES_FILE = 'new-messages.php';

    public function handle(TranslationPlaceholderResolver $resolver): int
    {
        return withLanguageFileLock(function () use ($resolver): int {
            $directories = $this->localeDirectories();

            if ($directories === []) {
                $this->error('No language directories found under resources/lang.');

                return self::FAILURE;
            }

            $fix = (bool) $this->option('fix');
            $totals = ['broken' => 0, 'repaired' => 0, 'pending' => 0];

            foreach ($directories as $locale => $directory) {
                $summary = $this->repairLocale(resolver: $resolver, locale: $locale, directory: $directory, fix: $fix);

                if ($summary === null) {
                    continue;
                }

                foreach ($totals as $counter => $total) {
                    $totals[$counter] = $total + $summary[$counter];
                }
            }

            $this->newLine();
            $this->info(sprintf(
                $fix
                    ? 'Repaired %2$d of %1$d broken value(s); %3$d sent back to pending with the English text.'
                    : 'Found %1$d broken value(s): %2$d repairable, %3$d to send back to pending. Re-run with --fix to apply.',
                $totals['broken'],
                $totals['repaired'],
                $totals['pending'],
            ));

            return self::SUCCESS;
        });
    }

    /** @return array{broken: int, repaired: int, pending: int}|null */
    private function repairLocale(TranslationPlaceholderResolver $resolver, string $locale, string $directory, bool $fix): ?array
    {
        $messagesPath = $directory.'/'.self::MESSAGES_FILE;
        $newMessagesPath = $directory.'/'.self::NEW_MESSAGES_FILE;
        $messages = readLanguageMessagesFile(path: $messagesPath);
        $newMessages = readLanguageMessagesFile(path: $newMessagesPath);

        if ($messages === null || $newMessages === null) {
            $this->warn("$locale: a language file could not be read, skipped.");

            return null;
        }

        $resetsInPlace = in_array($locale, [LanguageService::SOURCE_LANGUAGE_CODE, LanguageService::BASE_LANGUAGE_DIRECTORY], true);
        $summary = ['broken' => 0, 'repaired' => 0, 'pending' => 0];
        $messagesChanged = false;
        $newMessagesChanged = false;

        foreach ($messages as $key => $value) {
            $outcome = $this->repairEntry(resolver: $resolver, key: (string) $key, value: $value, dictionary: $messages);

            if ($outcome === null) {
                continue;
            }

            $summary['broken']++;
            $messagesChanged = true;

            if ($outcome['value'] !== null) {
                $summary['repaired']++;
                $messages[$key] = $outcome['value'];
                $this->showRepair(locale: $locale, file: self::MESSAGES_FILE, key: (string) $key, before: (string) $value, after: $outcome['value']);

                continue;
            }

            $summary['pending']++;
            $this->showPending(locale: $locale, file: self::MESSAGES_FILE, key: (string) $key, value: (string) $value, reason: (string) $outcome['reason']);

            if ($resetsInPlace) {
                $messages[$key] = (string) $key;

                continue;
            }

            unset($messages[$key]);
            if (! array_key_exists($key, $newMessages)) {
                $newMessages[$key] = (string) $key;
                $newMessagesChanged = true;
            }
        }

        foreach ($newMessages as $key => $value) {
            $outcome = $this->repairEntry(resolver: $resolver, key: (string) $key, value: $value, dictionary: $messages);

            if ($outcome === null) {
                continue;
            }

            $summary['broken']++;
            $newMessagesChanged = true;
            $repairedValue = $outcome['value'] ?? (string) $key;
            $summary[$outcome['value'] !== null ? 'repaired' : 'pending']++;
            $newMessages[$key] = $repairedValue;
            $this->showRepair(locale: $locale, file: self::NEW_MESSAGES_FILE, key: (string) $key, before: (string) $value, after: $repairedValue);
        }

        $this->line(sprintf(
            '%-8s broken %-5d repaired %-5d pending %-5d %s',
            $locale,
            $summary['broken'],
            $summary['repaired'],
            $summary['pending'],
            $fix && ($messagesChanged || $newMessagesChanged) ? '-> written' : '',
        ));

        if ($fix && $messagesChanged) {
            writeLanguageMessagesFile(path: $messagesPath, messages: $messages);
        }

        if ($fix && $newMessagesChanged) {
            writeLanguageMessagesFile(path: $newMessagesPath, messages: $newMessages);
        }

        return $summary;
    }

    /** @return array{value: ?string, reason: ?string}|null */
    private function repairEntry(TranslationPlaceholderResolver $resolver, string $key, mixed $value, array $dictionary): ?array
    {
        if (! is_string($value) || hasMatchingTranslationPlaceholders(key: $key, value: $value)) {
            return null;
        }

        $outcome = $resolver->repair(key: $key, value: $value, dictionary: $dictionary);

        return ['value' => $outcome['value'], 'reason' => $outcome['reason']];
    }

    private function showRepair(string $locale, string $file, string $key, string $before, string $after): void
    {
        if ($this->option('show')) {
            $this->line("  [repaired] $locale/$file  $key\n      - $before\n      + $after");
        }
    }

    private function showPending(string $locale, string $file, string $key, string $value, string $reason): void
    {
        if ($this->option('show')) {
            $this->line("  [pending:$reason] $locale/$file  $key\n      - $value");
        }
    }

    /** @return array<string, string> */
    private function localeDirectories(): array
    {
        $only = $this->option('locale');
        $directories = [];

        foreach (glob(base_path('resources/lang/*'), GLOB_ONLYDIR) ?: [] as $directory) {
            $locale = basename($directory);

            if ($only && $locale !== $only) {
                continue;
            }

            $directories[$locale] = $directory;
        }

        return $directories;
    }
}
